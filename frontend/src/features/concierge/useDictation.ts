import { useCallback, useEffect, useRef, useState } from 'react'
import axios from 'axios'
import { api } from '../../lib/api/client'

const maxBytes = 1024 * 1024
const maxSeconds = 30
const formats = ['audio/webm;codecs=opus', 'audio/mp4', 'audio/ogg;codecs=opus']
type Phase = 'idle' | 'permission' | 'recording' | 'transcribing'
type Operation = { request: AbortController; stream?: MediaStream; recorder?: MediaRecorder; timer?: number; deadline?: number }

export function useDictation(open: boolean, isOwner: () => boolean, onText: (text: string) => void) {
  const [phase, setPhase] = useState<Phase>('idle')
  const [seconds, setSeconds] = useState(0)
  const [error, setError] = useState('')
  const active = useRef<Operation | null>(null)

  const release = useCallback(() => {
    const operation = active.current
    active.current = null
    if (!operation) return
    operation.request.abort()
    window.clearInterval(operation.timer)
    window.clearTimeout(operation.deadline)
    if (operation.recorder) {
      operation.recorder.onstop = null
      operation.recorder.ondataavailable = null
      operation.recorder.onerror = null
      if (operation.recorder.state !== 'inactive') operation.recorder.stop()
    }
    operation.stream?.getTracks().forEach(track => track.stop())
  }, [])

  const cancel = useCallback(() => {
    release()
    setPhase('idle')
    setError('')
  }, [release])
  useEffect(() => release, [open, release])

  function stop() {
    const operation = active.current
    if (operation?.recorder?.state !== 'recording') return
    window.clearInterval(operation.timer)
    window.clearTimeout(operation.deadline)
    operation.recorder.stop()
    operation.stream?.getTracks().forEach(track => track.stop())
    setPhase('transcribing')
  }

  async function start() {
    if (!open || active.current || !isOwner()) return
    setError('')
    if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
      setError('Voice dictation is unavailable in this browser. You can type your request.')
      return
    }
    const operation: Operation = { request: new AbortController() }
    const signal = operation.request.signal
    const current = () => active.current === operation && !signal.aborted && isOwner()
    active.current = operation
    setPhase('permission')
    setSeconds(0)
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true })
      if (!current()) {
        stream.getTracks().forEach(track => track.stop())
        return
      }
      operation.stream = stream
      const mimeType = formats.find(format => MediaRecorder.isTypeSupported(format))
      const recorder = new MediaRecorder(stream, { ...(mimeType ? { mimeType } : {}), audioBitsPerSecond: 64_000 })
      operation.recorder = recorder
      const chunks: Blob[] = []
      let bytes = 0
      recorder.ondataavailable = event => {
        if (!current() || !event.data.size) return
        bytes += event.data.size
        if (bytes > maxBytes) {
          cancel()
          setError('The recording is too large. Try a shorter request.')
        } else chunks.push(event.data)
      }
      recorder.onerror = () => {
        if (!current()) return
        cancel()
        setError('Recording stopped unexpectedly. Try the microphone again.')
      }
      recorder.onstop = async () => {
        stream.getTracks().forEach(track => track.stop())
        if (!current()) return
        window.clearInterval(operation.timer)
        window.clearTimeout(operation.deadline)
        setPhase('transcribing')
        try {
          const type = recorder.mimeType || chunks[0]?.type || ''
          const extension = type.includes('mp4') ? 'm4a' : type.includes('ogg') ? 'ogg' : type.includes('webm') ? 'webm' : ''
          if (!bytes || !extension) {
            setError('No supported audio was recorded. Try again or type your request.')
            return
          }
          const form = new FormData()
          form.append('audio', new Blob(chunks, { type }), 'dictation.' + extension)
          const hasCsrfCookie = /(?:^|;\s*)XSRF-TOKEN=[^;]+/.test(document.cookie)
          const refreshCsrf = () => api.get('/sanctum/csrf-cookie', { signal, timeout: 8_000 })
          const upload = () => api.post<{ data: { text: string } }>('/api/v1/me/movie-concierge/transcribe', form, {
            headers: { 'Content-Type': 'multipart/form-data' }, signal, timeout: 23_000,
          })
          if (!hasCsrfCookie) await refreshCsrf()
          if (!current()) return
          let response
          try {
            response = await upload()
          } catch (problem) {
            if (!hasCsrfCookie || !current() || !axios.isAxiosError(problem) || problem.response?.status !== 419) throw problem
            await refreshCsrf()
            if (!current()) return
            response = await upload()
          }
          if (current()) {
            const text = response.data.data?.text
            if (typeof text === 'string' && text.trim()) onText(text.trim().slice(0, 400))
            else setError('No speech was recognized. Try speaking a little closer to the microphone.')
          }
        } catch (problem) {
          if (!current()) return
          const status = axios.isAxiosError(problem) ? problem.response?.status : undefined
          setError(status === 429 ? 'Voice dictation is busy. Wait a moment or type your request.'
            : status === 422 ? 'The recording could not be transcribed. Try a short, clear request.'
              : 'Voice transcription is unavailable. You can still type your request.')
        } finally {
          if (current()) {
            release()
            setPhase('idle')
          }
        }
      }
      recorder.start(250)
      setPhase('recording')
      const began = performance.now()
      operation.timer = window.setInterval(() => setSeconds(Math.min(maxSeconds, Math.floor((performance.now() - began) / 1000))), 250)
      operation.deadline = window.setTimeout(stop, maxSeconds * 1000)
    } catch (problem) {
      if (!current()) return
      cancel()
      setError(problem instanceof DOMException && ['NotAllowedError', 'SecurityError'].includes(problem.name)
        ? 'Microphone permission was denied. You can still type your request.'
        : 'The microphone could not start. Check that a microphone is available.')
    }
  }

  return { phase, seconds, error, start, stop, cancel }
}

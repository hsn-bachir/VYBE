// @vitest-environment happy-dom

import { act } from 'react'
import { createRoot, type Root } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '../../lib/api/client'
import { useDictation } from './useDictation'

vi.mock('../../lib/api/client', () => ({
  api: { get: vi.fn(), post: vi.fn() },
}))

class Recording {
  static isTypeSupported = () => true
  state = 'inactive'
  mimeType = 'audio/webm'
  onstop: (() => Promise<void>) | null = null
  ondataavailable: ((event: { data: Blob }) => void) | null = null

  start() {
    this.state = 'recording'
  }

  stop() {
    this.state = 'inactive'
    this.ondataavailable?.({ data: new Blob(['fixture audio']) })
    void this.onstop?.()
  }
}

describe('Concierge dictation request', () => {
  let root: Root
  let host: HTMLDivElement
  const onText = vi.fn()

  function Harness() {
    const dictation = useDictation(true, () => true, onText)
    return <>
      <button id="record" onClick={() => void dictation.start()}>Record</button>
      <button id="stop" onClick={dictation.stop}>Stop</button>
    </>
  }

  beforeEach(async () => {
    vi.resetAllMocks()
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true)
    vi.stubGlobal('isSecureContext', true)
    vi.stubGlobal('MediaRecorder', Recording)
    vi.stubGlobal('navigator', {
      mediaDevices: { getUserMedia: async () => ({ getTracks: () => [{ stop: vi.fn() }] }) },
    })
    vi.mocked(api.get).mockResolvedValue({})
    vi.mocked(api.post).mockResolvedValue({ data: { data: { text: 'Find a film' } } })
    host = document.createElement('div')
    root = createRoot(host)
    await act(async () => root.render(<Harness />))
  })

  afterEach(async () => {
    await act(async () => root.unmount())
    document.cookie = 'XSRF-TOKEN=; Max-Age=0; Path=/'
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it.each([
    { scenario: 'a current cookie', cookie: true, stale: false, calls: ['post'] },
    { scenario: 'no cookie', cookie: false, stale: false, calls: ['get', 'post'] },
    { scenario: 'a stale cookie', cookie: true, stale: true, calls: ['post', 'get', 'post'] },
  ])('uploads with $scenario', async ({ cookie, stale, calls }) => {
    if (cookie) document.cookie = 'XSRF-TOKEN=fixture; Path=/'
    const requests: string[] = []
    vi.mocked(api.get).mockImplementation(async () => {
      requests.push('get')
      return {}
    })
    let rejectNextUpload = stale
    vi.mocked(api.post).mockImplementation(async () => {
      requests.push('post')
      if (rejectNextUpload) {
        rejectNextUpload = false
        throw { isAxiosError: true, response: { status: 419 } }
      }
      return { data: { data: { text: 'Find a film' } } }
    })

    await act(async () => host.querySelector<HTMLButtonElement>('#record')?.click())
    await act(async () => host.querySelector<HTMLButtonElement>('#stop')?.click())

    expect(requests).toEqual(calls)
    expect(onText).toHaveBeenCalledOnce()
    expect(onText).toHaveBeenCalledWith('Find a film')
  })
})

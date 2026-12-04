import { useEffect, useImperativeHandle, useLayoutEffect, useRef, useState, type FormEvent, type ReactNode, type RefObject } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import axios from 'axios'
import { Link } from 'react-router-dom'
import { Button } from '../../components/ui/Button'
import { api, errorDetails } from '../../lib/api/client'
import { authKey } from '../auth/hooks/useAuth'
import type { User } from '../auth/types/auth.types'
import { MovieImage } from '../movies/components/MovieImage'
import { releaseYear } from '../movies/api/images'
import { detailOptions } from '../movies/hooks/useMovies'
import type { MovieSummary } from '../movies/types/movie.types'
import type { LocationSelection } from '../places/location'
import { useConciergeSession } from './session'
import { useDictation } from './useDictation'
import symbol from '../../assets/symbol.svg'

type Reference = Pick<MovieSummary, 'tmdb_id' | 'title'>
interface Answer {
  data: { message: string; movies: MovieSummary[]; notes: string[]; reference_movie?: Reference }
  meta: { interpreter: 'ai' | 'basic' | 'recommendations' }
}
type Turn = { prompt: string; reply: Answer }
const suggestions = ['Recommend a comedy under 90 minutes', 'Find movies similar to Interstellar', 'Suggest a movie I haven’t watched yet']

const icons: Record<string, ReactNode> = {
  new: <><path d="M8 5H5v14h14v-7M14 5h5m-2.5-2.5v5" /></>,
  close: <path d="m6 6 12 12M6 18 18 6" />,
  info: <><circle cx="12" cy="12" r="9" /><path d="M12 11v5m0-8h.01" /></>,
  mic: <><rect x="9" y="3" width="6" height="12" rx="3" /><path d="M5 11v1a7 7 0 0 0 14 0v-1m-7 8v3m-3 0h6" /></>,
  send: <><path d="m3 4 18 8-18 8 4-8-4-8Zm4 8h14" /></>,
  stop: <rect x="6" y="6" width="12" height="12" rx="2" />,
}

function Icon({ name }: { name: keyof typeof icons }) {
  return <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round">{icons[name]}</svg>
}

export default function Conversation({ owner, selection, open, onClose, cancelVoice, movieId }: {
  owner: number; selection: LocationSelection | null; open: boolean; onClose: () => void; cancelVoice: RefObject<(() => void) | null>; movieId: string
}) {
  const client = useQueryClient()
  const { pickSurprise } = useConciergeSession()
  const recentMovie = useQuery({ ...detailOptions(movieId), enabled: false }).data?.data
  const [reference, setReference] = useState<Reference | null>(null)
  const [ignoredMovie, setIgnoredMovie] = useState('')
  const [turns, setTurns] = useState<Turn[]>([])
  const [draft, setDraft] = useState('')
  const [submitted, setSubmitted] = useState('')
  const [pending, setPending] = useState(false)
  const [error, setError] = useState('')
  const [infoOpen, setInfoOpen] = useState(false)
  const active = useRef<AbortController | null>(null)
  const input = useRef<HTMLTextAreaElement>(null)
  const thread = useRef<HTMLDivElement>(null)
  const nearBottom = useRef(true)
  const isOwner = () => client.getQueryData<User | null>(authKey)?.id === owner
  const dictation = useDictation(open, isOwner, text => {
    setDraft(current => [current.trimEnd(), text].filter(Boolean).join(' ').slice(0, 400))
    input.current?.focus({ preventScroll: true })
  })
  const cancelDictation = dictation.cancel
  useImperativeHandle(cancelVoice, () => cancelDictation, [cancelDictation])
  const pageId = movieId && movieId !== ignoredMovie ? Number(movieId) : null
  const currentMovie = reference?.tmdb_id ?? pageId
  const referenceTitle = reference?.title ?? (pageId === recentMovie?.tmdb_id ? recentMovie.title : 'Current movie')
  const readyToSend = Boolean(draft.trim()) && draft.trim().length <= 400 && !pending && dictation.phase === 'idle'
  useEffect(() => () => active.current?.abort(), [])
  useEffect(() => {
    if (open && window.matchMedia('(pointer: fine)').matches) input.current?.focus({ preventScroll: true })
  }, [open])
  useLayoutEffect(() => {
    if (open && thread.current && nearBottom.current) thread.current.scrollTop = thread.current.scrollHeight
  }, [open, pending, turns, error])
  useLayoutEffect(() => {
    if (!open || !input.current) return
    const field = input.current
    field.style.height = 'auto'
    field.style.height = field.scrollHeight + field.offsetHeight - field.clientHeight + 'px'
  }, [draft, open])

  function reset() {
    active.current?.abort()
    active.current = null
    dictation.cancel()
    setTurns([])
    setDraft('')
    setSubmitted('')
    setPending(false)
    setError('')
    setReference(null)
    setIgnoredMovie('')
    nearBottom.current = true
    input.current?.focus({ preventScroll: true })
  }

  async function ask(text: string, surprise = false) {
    const prompt = text.trim()
    if (!prompt || prompt.length > 400 || active.current || dictation.phase !== 'idle' || !isOwner()) return
    surprise ||= /^surprise me[.!]?$/i.test(prompt)
    const request = new AbortController()
    active.current = request
    nearBottom.current = true
    setDraft('')
    setSubmitted(prompt)
    setPending(true)
    setError('')
    const current = () => active.current === request && !request.signal.aborted && isOwner()
    try {
      let answer: Answer
      if (surprise) {
        const pick = await pickSurprise()
        answer = {
          data: { message: pick?.explanation ?? 'There are no eligible recommendations right now.', movies: pick ? [pick.movie] : [], notes: [] },
          meta: { interpreter: 'recommendations' },
        }
      } else {
        await api.get('/sanctum/csrf-cookie', { signal: request.signal })
        if (!current()) return
        const { data } = await api.post<Answer>('/api/v1/me/movie-concierge', {
          prompt, context: turns.filter(turn => turn.reply.meta.interpreter !== 'recommendations').slice(-3).map(turn => turn.prompt),
          ...(currentMovie === null ? {} : { context_movie_id: currentMovie }),
          ...(selection?.city ? { city_id: selection.city.id } : selection?.device ? { device_location: selection.device } : {}),
        }, { signal: request.signal, timeout: 38_000 })
        answer = data
      }
      if (current()) {
        if (answer.data.reference_movie) setReference(answer.data.reference_movie)
        setTurns(history => [...history.slice(-5), { prompt, reply: answer }])
        setSubmitted('')
      }
    } catch (problem) {
      if (current()) {
        if (axios.isAxiosError(problem) && problem.response?.status === 401) {
          reset()
          void client.invalidateQueries({ queryKey: authKey })
        } else setError(surprise ? 'Your recommendation picks are unavailable. Try again shortly.' : errorDetails(problem).message)
      }
    } finally {
      if (active.current === request) {
        active.current = null
        setPending(false)
      }
    }
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (readyToSend) void ask(draft)
  }

  return <div className="concierge-chat">
    <header className="concierge-heading">
      <img src={symbol} alt="" /><h2>VYBE Concierge</h2>
      <button type="button" className="concierge-icon" title="Privacy information" aria-label="Privacy information" aria-expanded={infoOpen}
        aria-controls="concierge-privacy" onClick={() => setInfoOpen(value => !value)}><Icon name="info" /></button>
      <button type="button" className="concierge-icon" title="New conversation" aria-label="New conversation"
        disabled={!turns.length && !submitted && !draft && dictation.phase === 'idle'} onClick={reset}><Icon name="new" /></button>
      <button type="button" className="concierge-icon" title="Minimize Concierge" aria-label="Close VYBE Concierge" onClick={onClose}><Icon name="close" /></button>
    </header>
    <p id="concierge-privacy" className="concierge-info" hidden={!infoOpen}>The configured AI provider processes your prompts. Groq transcribes recordings when you stop recording. VYBE keeps audio only for the duration of that request.</p>
    {currentMovie !== null && <div className="concierge-context">
      <span>{reference && reference.tmdb_id !== pageId ? 'Conversation context' : 'Watching context'} · <strong>{referenceTitle}</strong></span>
      {reference && pageId !== null && reference.tmdb_id !== pageId && <button type="button" disabled={pending} onClick={() => setReference(null)}>Use current movie</button>}
      <button type="button" className="concierge-icon" title="Clear movie context" aria-label="Clear movie context" disabled={pending} onClick={() => { setReference(null); setIgnoredMovie(movieId) }}><Icon name="close" /></button>
    </div>}
    {selection && <p className="concierge-city">Weather location · {selection.city?.name ?? 'Approximate device location'}</p>}
    <div ref={thread} className="concierge-thread" role="log" aria-label="Conversation" tabIndex={0}
      onScroll={event => { const list = event.currentTarget; nearBottom.current = list.scrollHeight - list.clientHeight - list.scrollTop < 64 }}>
      {turns.length === 0 && !submitted && <section className="concierge-examples" aria-labelledby="concierge-examples">
        <div className="concierge-welcome"><img src={symbol} alt="" /><h3 id="concierge-examples">What are you in the mood for?</h3></div>
        <ul>
          <li><button type="button" onClick={() => void ask('Surprise Me', true)}><span aria-hidden="true">✦</span> Surprise Me</button></li>
          {[...(currentMovie ? ['Find something similar'] : []), ...(selection ? ['What should I watch based on the current weather?'] : []),
            ...suggestions.filter(prompt => !currentMovie || !prompt.startsWith('Find movies similar'))].slice(0, 4).map(prompt =>
            <li key={prompt}><button type="button" onClick={() => void ask(prompt)}>{prompt}</button></li>)}
        </ul>
      </section>}
      {turns.map((turn, index) => <article className="concierge-turn" key={index}>
        <p className="concierge-user" dir="auto"><span className="sr-only">You: </span>{turn.prompt}</p>
        <div className="concierge-reply">
          <p className="concierge-speaker">{turn.reply.meta.interpreter === 'basic' ? 'Concierge · Basic mode' : 'Concierge'}</p>
          <p>{turn.reply.data.message}</p>
          {turn.reply.data.notes.map(note => <p className="text-muted" key={note}>{note}</p>)}
          {turn.reply.data.movies.length > 0 && <ul className="concierge-movies">{turn.reply.data.movies.map(movie =>
            <li key={movie.tmdb_id}><Link to={'/movies/' + movie.tmdb_id} onClick={onClose}>
              <MovieImage path={movie.poster_path} title={movie.title} />
              <span>{movie.title}<small>{[releaseYear(movie.release_date), movie.tmdb_rating === null ? null : '★ '+movie.tmdb_rating.toFixed(1)].filter(Boolean).join(' · ')}</small></span>
            </Link></li>)}</ul>}
        </div>
      </article>)}
      {submitted && <p className="concierge-user" dir="auto"><span className="sr-only">You: </span>{submitted}</p>}
      {pending && <p className="concierge-status" role="status"><span className="concierge-thinking" aria-hidden="true" />Finding movie matches…</p>}
      {error && <div className="concierge-error" role="alert"><p>{error}</p><Button type="button" className="compact ghost" onClick={() => void ask(submitted, submitted === 'Surprise Me')}>Retry</Button></div>}
    </div>
    <form className="concierge-compose" onSubmit={submit}>
      {dictation.phase !== 'idle' && <div className="concierge-recording">
        <span role="status">{dictation.phase === 'permission' ? 'Waiting for microphone…' : dictation.phase === 'transcribing' ? 'Transcribing…'
          : <><span className="recording-dot" aria-hidden="true" />Recording <span aria-hidden="true">0:{String(dictation.seconds).padStart(2, '0')}</span></>}</span>
        <button type="button" onClick={dictation.cancel}>{dictation.phase === 'transcribing' ? 'Cancel transcription' : 'Cancel recording'}</button>
      </div>}
      {dictation.error && <p className="concierge-voice-error" role="alert">{dictation.error}</p>}
      <div className="concierge-compose-row">
        <label className="sr-only" htmlFor="concierge-prompt">Your movie request</label>
        <textarea id="concierge-prompt" ref={input} dir="auto" rows={1} value={draft} onChange={event => setDraft(event.target.value)}
          onKeyDown={event => {
            if (event.key !== 'Enter' || event.shiftKey || event.nativeEvent.isComposing || event.nativeEvent.keyCode === 229) return
            event.preventDefault()
            if (readyToSend) void ask(draft)
          }} maxLength={400} placeholder="Ask me anything about movies…" />
        <button type="button" className={'concierge-icon voice-control ' + (dictation.phase === 'recording' ? 'is-recording' : '')}
          aria-label={dictation.phase === 'recording' ? 'Stop and transcribe' : 'Start voice dictation'}
          title={dictation.phase === 'recording' ? 'Stop and transcribe' : 'Start voice dictation'}
          disabled={pending || ['permission', 'transcribing'].includes(dictation.phase)}
          onClick={dictation.phase === 'recording' ? dictation.stop : () => void dictation.start()}><Icon name={dictation.phase === 'recording' ? 'stop' : 'mic'} /></button>
        <button type="submit" className="concierge-icon concierge-send" disabled={!readyToSend} title="Send message" aria-label="Send message"><Icon name="send" /></button>
      </div>
    </form>
  </div>
}

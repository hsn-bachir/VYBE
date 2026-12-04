import { useEffect, useRef, useState, type FormEvent } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import axios from 'axios'
import { useLocation } from 'react-router-dom'
import { Button } from '../../components/ui/Button'
import { api, errorDetails } from '../../lib/api/client'
import { authKey, useAuth } from '../auth/hooks/useAuth'
import type { User } from '../auth/types/auth.types'
import { MovieGrid } from '../movies/components/MovieGrid'
import type { MovieSummary } from '../movies/types/movie.types'
import './concierge.css'

interface Answer {
  data: { message: string; movies: MovieSummary[]; notes: string[] }
  meta: { interpreter: 'ai' | 'basic' }
}
type Turn = { prompt: string; reply: Answer }
const suggestions = ['Recommend a comedy under 90 minutes', 'Find movies similar to Interstellar', 'Show me movies directed by Christopher Nolan', 'Suggest a movie I haven’t watched yet']

export default function ConciergePage() {
  const owner = useAuth().data?.id
  const city = useLocation().state?.conciergeCity as { owner: number; id: number; name: string } | undefined
  return owner ? <Conversation key={owner} owner={owner} city={city?.owner === owner ? city : undefined} /> : null
}

function Conversation({ owner, city }: { owner: number; city?: { id: number; name: string } }) {
  const client = useQueryClient()
  const [turns, setTurns] = useState<Turn[]>([])
  const [draft, setDraft] = useState('')
  const [submitted, setSubmitted] = useState('')
  const [pending, setPending] = useState(false)
  const [error, setError] = useState('')
  const active = useRef<AbortController | null>(null)
  const input = useRef<HTMLTextAreaElement>(null)
  useEffect(() => () => active.current?.abort(), [])

  function reset() {
    active.current?.abort()
    active.current = null
    setTurns([])
    setDraft('')
    setSubmitted('')
    setPending(false)
    setError('')
    input.current?.focus()
  }

  async function ask(text: string) {
    const prompt = text.trim()
    if (!prompt || prompt.length > 400 || active.current || client.getQueryData<User | null>(authKey)?.id !== owner) return
    const request = new AbortController()
    active.current = request
    setDraft('')
    setSubmitted(prompt)
    setPending(true)
    setError('')
    const current = () => active.current === request && !request.signal.aborted && client.getQueryData<User | null>(authKey)?.id === owner
    try {
      await api.get('/sanctum/csrf-cookie', { signal: request.signal })
      if (!current()) return
      const { data } = await api.post<Answer>('/api/v1/me/movie-concierge', {
        prompt, context: turns.slice(-3).map(turn => turn.prompt), ...(city ? { city_id: city.id } : {}),
      }, { signal: request.signal, timeout: 38_000 })
      if (current()) {
        setTurns(history => [...history.slice(-5), { prompt, reply: data }])
        setSubmitted('')
      }
    } catch (problem) {
      if (current()) {
        if (axios.isAxiosError(problem) && problem.response?.status === 401) {
          reset()
          void client.invalidateQueries({ queryKey: authKey })
        } else setError(errorDetails(problem).message)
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
    void ask(draft)
  }

  return <div className="concierge-page">
    <header className="concierge-heading">
      <div><h1>AI Concierge<span className="accent-period">.</span></h1>
        <p>Describe what you want to watch, then narrow the results with a follow-up.</p></div>
      <Button type="button" className="ghost" disabled={!turns.length && !submitted && !draft} onClick={reset}>New conversation</Button>
    </header>
    {city && <p className="text-muted">Weather context for {city.name} is available.</p>}
    {turns.length === 0 && !submitted && <section className="concierge-examples" aria-labelledby="concierge-examples">
      <h2 id="concierge-examples">Try asking</h2>
      <ul>{[...(city ? ['What should I watch based on the current weather?'] : []), ...suggestions].map(prompt =>
        <li key={prompt}><Button type="button" className="ghost" onClick={() => void ask(prompt)}>{prompt}</Button></li>)}</ul>
    </section>}
    <div className="concierge-thread" aria-label="Conversation">
      {turns.map((turn, index) => <article className="concierge-turn" key={index}>
        <p className="concierge-user"><strong>You</strong> {turn.prompt}</p>
        <div className="concierge-reply">
          <p className="concierge-speaker">{turn.reply.meta.interpreter === 'basic' ? 'Concierge · Basic mode' : 'Concierge'}</p>
          <p>{turn.reply.data.message}</p>
          {turn.reply.data.notes.map(note => <p className="text-muted" key={note}>{note}</p>)}
          {turn.reply.data.movies.length > 0 && <MovieGrid movies={turn.reply.data.movies} />}
        </div>
      </article>)}
      {submitted && <p className="concierge-user"><strong>You</strong> {submitted}</p>}
      {pending && <p className="concierge-status" role="status">Finding verified movie matches…</p>}
      {error && <div className="concierge-error" role="alert"><p>{error}</p><Button type="button" className="ghost" onClick={() => void ask(submitted)}>Retry</Button></div>}
    </div>
    <form className="concierge-compose" onSubmit={submit}>
      <label htmlFor="concierge-prompt">What would you like to watch?</label>
      <div className="concierge-compose-row">
        <textarea id="concierge-prompt" ref={input} rows={2} value={draft} onChange={event => setDraft(event.target.value)} maxLength={400} placeholder="Something funny I can finish in 90 minutes…" required />
        <Button type="submit" disabled={!draft.trim() || pending}>Find movies</Button>
      </div>
      <p>When AI is configured, your prompts are sent to the provider. Keep personal details out of the conversation.</p>
    </form>
  </div>
}

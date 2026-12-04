import { useRef, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Button } from '../../../components/ui/Button'
import { MovieCard } from '../../movies/components/MovieCard'
import { MovieNightRequestCancelled, movieNightError } from '../api/errors'
import { movieNightApi, type GroupMatchResult } from '../api/movieNightApi'
import { guardedRequest, nightKeys } from '../hooks/cache'

interface Props {
  owner: number
  id: number
  busy: boolean
  shortlisted: number[]
  add?: (tmdbId: number) => Promise<boolean>
}

export function GroupMovieMatch({ owner, id, busy, shortlisted, add }: Props) {
  const client = useQueryClient()
  const [result, setResult] = useState<GroupMatchResult | null>(null)
  const [added, setAdded] = useState<number[]>([])
  const [status, setStatus] = useState<'matching' | 'consent' | null>(null)
  const [error, setError] = useState('')
  const inFlight = useRef(false)
  const consentKey = [...nightKeys.event(owner, id), 'match-consent']
  const consent = useQuery({
    queryKey: consentKey,
    queryFn: ({ signal }) => guardedRequest(client, owner, id, context => movieNightApi.matchConsent(id, context), signal, 'read'),
    retry: false,
    gcTime: 0,
  })
  const run = async (kind: 'matching' | 'consent') => {
    if (inFlight.current) return
    inFlight.current = true
    setStatus(kind)
    setError('')
    setResult(null)
    try {
      if (kind === 'matching') {
        const response = await guardedRequest(client, owner, id, context => movieNightApi.match(id, context), undefined, 'read')
        setAdded([])
        setResult(response)
      } else if (consent.data) {
        const enabled = !consent.data.enabled
        const response = await guardedRequest(client, owner, id, context => movieNightApi.setMatchConsent(id, enabled, context))
        client.setQueryData(consentKey, response)
      }
    } catch (failure) {
      if (!(failure instanceof MovieNightRequestCancelled)) setError(movieNightError(failure).message)
    } finally {
      inFlight.current = false
      setStatus(null)
    }
  }
  const movies = result?.data.filter(movie => !shortlisted.includes(movie.tmdb_id) && !added.includes(movie.tmdb_id)) ?? []

  return <section className="night-match" aria-labelledby="night-match">
    <div className="night-toolbar">
      <div><h2 id="night-match">Find Our Match</h2><p>Discover movies that match your group’s interests.</p></div>
      <Button disabled={!!status || busy} onClick={() => void run('matching')}>
        {status === 'matching' ? 'Finding movies…' : result ? 'Refresh suggestions' : 'Generate suggestions'}
      </Button>
    </div>
    <div className="night-match-consent">
      <p>Sharing is optional. Your recent ratings can help match this night when at least three people share a genre interest. Only the group’s movie picks are shown.</p>
      {consent.data && <Button aria-pressed={consent.data.enabled} disabled={!!status || busy} onClick={() => void run('consent')}>
        {consent.data.enabled ? 'Stop sharing ratings' : 'Share ratings for this night'}
      </Button>}
      {consent.isError && <Button onClick={() => void consent.refetch()}>Retry sharing settings</Button>}
    </div>
    {status === 'matching' && <p role="status">Finding suggestions for this movie night…</p>}
    {error && <p role="alert" className="form-error">{error}</p>}
    {result && <p role="status">{movies.length ? result.meta.explanation : 'No more suggestions are available for this shortlist.'}</p>}
    {movies.length > 0 && <ul className="movie-grid night-candidate-grid" aria-label="Group movie suggestions">
      {movies.map(movie => <MovieCard key={movie.tmdb_id} movie={movie}>
        {add && <Button disabled={busy || !!status} onClick={async () => {
          if (await add(movie.tmdb_id)) setAdded(current => [...current, movie.tmdb_id])
        }}>Add to shortlist<span className="sr-only"> {movie.title}</span></Button>}
      </MovieCard>)}
    </ul>}
  </section>
}

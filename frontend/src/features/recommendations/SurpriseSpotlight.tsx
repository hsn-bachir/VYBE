import { useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Button } from '../../components/ui/Button'
import { Dialog } from '../../components/ui/Dialog'
import { useConciergeSession } from '../concierge/session'
import { MovieImage } from '../movies/components/MovieImage'
import { MovieRating } from '../movies/components/MovieRating'
import { releaseYear } from '../movies/api/images'
import type { SurprisePick } from './surprise'

export function SurpriseSpotlight() {
  const { pickSurprise } = useConciergeSession()
  const [pick, setPick] = useState<SurprisePick | null>(null)
  const [pending, setPending] = useState(false)
  const [feedback, setFeedback] = useState('')
  const current = useRef<object | null>(null)

  async function choose() {
    if (current.current) return
    const operation = {}
    current.current = operation
    setPending(true)
    setFeedback('')
    try {
      const result = await pickSurprise()
      if (current.current !== operation) return
      if (result) setPick(result)
      else setFeedback('There are no eligible picks right now.')
    } catch {
      if (current.current === operation) setFeedback('Your movie picks could not load. Try again in a moment.')
    } finally {
      if (current.current === operation) {
        current.current = null
        setPending(false)
      }
    }
  }

  function close() {
    current.current = null
    setPending(false)
    setFeedback('')
    setPick(null)
  }

  return <div className="surprise-action">
    <Button className="primary" onClick={() => void choose()} disabled={pending} aria-busy={pending}>
      <span aria-hidden="true">✦</span> {pending && !pick ? 'Finding a movie…' : 'Surprise Me'}
    </Button>
    {!pick && feedback && <p role="status">{feedback}</p>}
    {pick && <Dialog title="Surprise Me" className="surprise-dialog" onClose={close}>
      <div className="surprise-movie" aria-live="polite">
        <div className="surprise-poster"><MovieImage path={pick.movie.poster_path} title={pick.movie.title} eager /></div>
        <div>
          <p className="eyebrow">{pick.personalized ? 'For You' : 'General discovery'}</p>
          <h3>{pick.movie.title}</h3>
          <div className="surprise-meta">{releaseYear(pick.movie.release_date)}
            {pick.movie.tmdb_rating !== null && <MovieRating rating={pick.movie.tmdb_rating} votes={pick.movie.tmdb_vote_count} />}
          </div>
          <p>{pick.explanation}</p>
        </div>
      </div>
      {feedback && <p role="status">{feedback}</p>}
      <div className="surprise-actions">
        <Link className="button primary" to={'/movies/' + pick.movie.tmdb_id} state={{ from: '/for-you' }} onClick={close}>View Movie</Link>
        <Button className="ghost" disabled={pending} onClick={() => void choose()}>{pending ? 'Finding a movie…' : 'Surprise Me Again'}</Button>
      </div>
    </Dialog>}
  </div>
}

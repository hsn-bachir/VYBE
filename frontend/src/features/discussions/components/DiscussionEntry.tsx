import { Link, useLocation } from 'react-router-dom'
import { useAuth } from '../../auth/hooks/useAuth'
import '../discussion.css'

export function DiscussionEntry({ movie, title }: { movie: number; title: string }) {
  const auth = useAuth()
  const location = useLocation()
  const destination = `/movies/${movie}/discussion`
  return <div className="discussion-entry">
    <div><p className="eyebrow">Live community</p><h2>Discuss {title}</h2><p>Join a live, movie-focused room. Messages are saved so reconnecting viewers can catch up.</p></div>
    {auth.isPending ? <span role="status">Checking discussion access…</span>
      : !auth.data ? <Link className="button" to="/login" state={{ from: destination }}>Sign in to join</Link>
        : !auth.data.email_verified_at ? <Link className="button" to="/verify-email">Verify email to join</Link>
          : <Link className="button" to={destination} state={{ from: location.pathname }}>Open discussion</Link>}
  </div>
}

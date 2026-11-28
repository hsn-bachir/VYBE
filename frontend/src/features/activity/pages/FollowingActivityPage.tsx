import { Link, useSearchParams } from 'react-router-dom'
import { useAuth } from '../../auth/hooks/useAuth'
import { ActivitySection } from '../components/ActivitySection'
import { PeopleDiscovery } from '../../follows/components/PeopleDiscovery'
import { activityView, activityViewParams } from '../hooks/activityNavigation'
import { MovieState } from '../../movies/components/MovieState'
import '../activity.css'

export default function FollowingActivityPage() {
  const auth = useAuth()
  const owner = auth.data?.email_verified_at ? auth.data.id : 0
  const [params] = useSearchParams()
  const view = activityView(params)
  return <div className="activity-page"><header className="activity-page-heading"><p className="eyebrow">A shared love of cinema</p><h1 id="activity-heading">Activity<span className="accent-period">.</span></h1><p>Discover members and the reviews, ratings and public collections they choose to share.</p><Link className="text-link" to="/profile#activity-sharing">Manage your activity sharing ↗</Link></header>
    <nav className="activity-views" aria-label="Activity views"><Link className="button" aria-current={view === 'following' ? 'page' : undefined} to={`?${activityViewParams(params, 'following')}`}>Following</Link><Link className="button" aria-current={view === 'people' ? 'page' : undefined} to={`?${activityViewParams(params, 'people')}`}>Discover People</Link></nav>
    {view === null ? <MovieState title="Invalid activity link"><Link to="/activity">Open Activity</Link></MovieState> : owner ? view === 'people' ? <PeopleDiscovery key={owner} viewer={owner} /> : <ActivitySection key={owner} owner={owner} /> : <p role="status">Checking activity access…</p>}
  </div>
}

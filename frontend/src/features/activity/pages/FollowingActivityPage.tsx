import { Link } from 'react-router-dom'
import { useAuth } from '../../auth/hooks/useAuth'
import { ActivitySection } from '../components/ActivitySection'
import '../activity.css'

export default function FollowingActivityPage() {
  const auth = useAuth()
  const owner = auth.data?.email_verified_at ? auth.data.id : 0
  return <div className="activity-page"><header className="activity-page-heading"><p className="eyebrow">A shared love of cinema</p><h1 id="activity-heading">Following Activity<span className="accent-period">.</span></h1><p>Reviews, ratings and public collections from members you follow, shared by choice.</p><Link className="text-link" to="/profile#activity-sharing">Manage your activity sharing ↗</Link></header>
    {owner ? <ActivitySection key={owner} owner={owner} /> : <p role="status">Checking activity access…</p>}
  </div>
}

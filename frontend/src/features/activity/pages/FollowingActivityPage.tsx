import { Link, useSearchParams } from 'react-router-dom'
import { useAuth } from '../../auth/hooks/useAuth'
import { ActivitySection } from '../components/ActivitySection'
import { PeopleDiscovery } from '../../follows/components/PeopleDiscovery'
import { activityView } from '../hooks/activityNavigation'
import { MovieState } from '../../movies/components/MovieState'
import '../activity.css'

export default function FollowingActivityPage({ people = false, everyone = false }: { people?: boolean; everyone?: boolean }) {
  const auth = useAuth()
  const owner = auth.data?.email_verified_at ? auth.data.id : 0
  const [params] = useSearchParams()
  return <div className="activity-page">
    {activityView(params) === null ? <MovieState title="Invalid activity link"><Link to="/community/feed">Open Feed</Link></MovieState>
      : everyone ? <ActivitySection key="everyone" everyone />
        : owner ? people ? <PeopleDiscovery key={owner} viewer={owner} /> : <ActivitySection key={owner} owner={owner} />
          : <p role="status">Checking activity access…</p>}
  </div>
}

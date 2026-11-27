import { useQuery } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { activityFailure, validActivityCursor } from '../api/activityApi'
import { activityOptions } from '../hooks/useActivity'
import { ActivityCard } from './ActivityCard'
import { MovieState } from '../../movies/components/MovieState'
import { Button } from '../../../components/ui/Button'
import { useLibraryAccessError } from '../../library/hooks/useLibrary'
import '../activity.css'

export function ActivitySection({ owner = 0, subject = null }: { owner?: number; subject?: number | null }) {
  const [params, setParams] = useSearchParams()
  const field = subject === null ? 'cursor' : 'activity_cursor'
  const cursor = params.get(field)
  const valid = validActivityCursor(cursor)
  const result = useQuery(activityOptions(owner, subject, cursor))
  useLibraryAccessError(subject === null ? result.error : null, owner)
  const page = (next: string | null) => { const updated = new URLSearchParams(params); if (next === null) updated.delete(field); else updated.set(field, next); setParams(updated) }
  const failure = result.isError ? activityFailure(result.error) : null
  return <section className="activity-section" aria-labelledby="activity-heading">
    {subject !== null && <div className="section-heading"><div><h2 id="activity-heading">Shared activity<span className="accent-period">.</span></h2><p className="text-muted">Only activity this member has chosen to share publicly appears here.</p></div></div>}
    {!valid ? <MovieState title="Invalid activity link"><Button onClick={() => page(null)}>Open newest activity</Button></MovieState>
      : failure ? <MovieState title={failure.title} retry={failure.retry ? () => void result.refetch() : undefined}>{failure.message}</MovieState>
        : result.isPending || result.isFetching ? <div className="activity-loading" role="status" aria-label="Loading shared activity"><span className="sr-only">Loading shared activity…</span>{[1, 2].map(i => <div className="activity-skeleton skeleton" key={i} aria-hidden="true" />)}</div>
          : result.data && <>
            {result.data.meta.metadata_unavailable && <p role="status" className="text-muted">Some movie information is temporarily unavailable. Shared activity is still available.</p>}
            {result.data.data.length > 0 ? <div className="activity-grid">{result.data.data.map(activity => <ActivityCard key={activity.id} activity={activity} />)}</div>
              : <MovieState title={cursor ? 'No activity on this page.' : subject === null ? 'Your next movie conversation starts here.' : 'No shared activity yet.'}>{cursor ? 'Activity may have been withdrawn. Continue to older activity or return to the newest.' : subject === null ? <>Follow members from their public profiles to see the movie activity they choose to share. <Link to="/collections">Discover public collections</Link></> : 'Sharing is optional. Private activity stays private.'}</MovieState>}
            <nav className="activity-pagination" aria-label="Activity pages">{cursor && <Button onClick={() => page(null)}>Newest activity</Button>}{result.data.meta.next_cursor && <Button onClick={() => page(result.data.meta.next_cursor)}>Older activity →</Button>}</nav>
          </>}
  </section>
}

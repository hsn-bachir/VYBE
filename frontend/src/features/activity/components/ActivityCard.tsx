import { Link, useLocation } from 'react-router-dom'
import { Avatar } from '../../../components/ui/Avatar'
import { CollectionCard } from '../../collections/components/CollectionCard'
import { MovieCard } from '../../movies/components/MovieCard'
import { ReviewBody } from '../../reviews/components/ReviewCard'
import type { Activity } from '../types/activity.types'
import '../../reviews/reviews.css'
import '../../collections/collections.css'

export function ActivityCard({ activity }: { activity: Activity }) {
  const location = useLocation()
  const action = activity.kind === 'review' ? 'shared a review' : activity.kind === 'rating' ? 'rated a movie' : 'published a collection'
  return <article className="activity-card">
    <header className="activity-card-heading"><Avatar username={activity.actor.username} url={activity.actor.avatar_url} />
      <div><Link to={`/users/${activity.actor.id}`} state={{ publicProfileFrom: location.pathname + location.search }}>@{activity.actor.username}</Link><p>{action} · <time dateTime={activity.occurred_at}>{new Date(activity.occurred_at).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })}</time></p></div>
    </header>
    {activity.kind === 'collection' ? <ul className="activity-collection"><CollectionCard collection={activity.collection} publicView /></ul>
      : <div className="activity-movie-row"><ul className="activity-movie">{activity.movie ? <MovieCard movie={activity.movie} />
        : <li><Link className="activity-missing-movie" to={`/movies/${activity.kind === 'review' ? activity.review.tmdb_id : activity.rating.tmdb_id}`} state={{ from: location.pathname + location.search }}>Open movie #{activity.kind === 'review' ? activity.review.tmdb_id : activity.rating.tmdb_id} ↗</Link></li>}</ul><div className="activity-copy">
        {activity.kind === 'review' ? <ReviewBody key={JSON.stringify([activity.id, activity.review.body, activity.review.contains_spoilers, activity.review.updated_at])} review={activity.review} />
          : <p className="activity-member-rating"><strong>{activity.rating.rating}<span> / 5</span></strong><span>Member rating</span></p>}
        {activity.metadata_status !== 'available' && <p className="text-muted">Movie information is {activity.metadata_status === 'unavailable' ? 'temporarily unavailable' : 'not available yet'}. The shared activity is still available.</p>}
      </div></div>}
  </article>
}

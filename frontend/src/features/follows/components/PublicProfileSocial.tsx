import { useState } from 'react'
import { useIsMutating, useQuery } from '@tanstack/react-query'
import { Link, useLocation } from 'react-router-dom'
import { Button } from '../../../components/ui/Button'
import { useAuth } from '../../auth/hooks/useAuth'
import { useLibraryAccessError } from '../../library/hooks/useLibrary'
import { MovieState } from '../../movies/components/MovieState'
import { followFailure } from '../api/followsApi'
import { followCountsOptions, followKeys, followRelationshipOptions, useFollowMutation } from '../hooks/useFollows'
import '../follows.css'

function RelationshipAction({ viewer, id }: { viewer: number; id: number }) {
  const [feedback, setFeedback] = useState('')
  const result = useQuery(followRelationshipOptions(viewer, id))
  const mutation = useFollowMutation(viewer, id, follow => setFeedback(follow ? 'You’re now following this member.' : 'You unfollowed this member.'))
  const pending = useIsMutating({ mutationKey: followKeys.mutation(viewer, id) }) > 0
  useLibraryAccessError(result.error ?? mutation.error, viewer)
  if (result.isError) {
    const failure = followFailure(result.error)
    return <div className="follow-action"><p role="alert">{failure.message}</p>{failure.retry && <Button onClick={() => void result.refetch()}>Retry relationship</Button>}</div>
  }
  if (result.isPending) return <p className="follow-action" role="status">Checking relationship…</p>
  const relationship = result.data
  const allowed = relationship.is_following ? relationship.can_unfollow : relationship.can_follow
  return <div className="follow-action">
    {allowed ? <Button className={relationship.is_following ? 'follow-active' : 'primary'} disabled={pending || result.isFetching} aria-label={relationship.is_following ? 'Unfollow this member' : 'Follow this member'} onClick={() => { setFeedback(''); mutation.reset(); mutation.change(!relationship.is_following) }}>{pending ? 'Saving…' : relationship.is_following ? 'Following' : 'Follow'}</Button>
      : <p className="text-muted">Following new members is unavailable for your account.</p>}
    <p className="follow-feedback" role="status">{feedback}</p>
    {mutation.isError && <p role="alert">{followFailure(mutation.error).message}</p>}
  </div>
}

export function PublicProfileSocial({ id }: { id: number }) {
  const counts = useQuery(followCountsOptions(id))
  const auth = useAuth()
  const location = useLocation()
  if (counts.isError) {
    const failure = followFailure(counts.error)
    return <div className="public-profile-social"><MovieState title={failure.title} retry={failure.retry ? () => void counts.refetch() : undefined}>{failure.message}</MovieState></div>
  }
  return <div className="public-profile-social" aria-label="Public relationships">
    {counts.isPending ? <p className="follow-counts" role="status">Loading relationship counts…</p> : <nav className="follow-counts" aria-label="Member relationships">
      <Link to={`/users/${id}/followers`} state={location.state}><strong>{counts.data.followers_count.toLocaleString()}</strong> followers</Link>
      <Link to={`/users/${id}/following`} state={location.state}><strong>{counts.data.following_count.toLocaleString()}</strong> following</Link>
    </nav>}
    <p className="follow-disclosure">Followers and following are publicly visible.</p>
    {auth.isSuccess && auth.data === null ? <Link className="text-link follow-sign-in" to="/login" state={{ from: `/users/${id}` }}>Sign in to follow members</Link>
      : auth.isSuccess && auth.data?.email_verified_at && auth.data.id !== id ? <RelationshipAction key={`${auth.data.id}:${id}`} viewer={auth.data.id} id={id} /> : null}
  </div>
}

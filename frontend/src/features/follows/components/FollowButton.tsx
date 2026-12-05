import { useState } from 'react'
import { useIsMutating } from '@tanstack/react-query'
import { Button } from '../../../components/ui/Button'
import { useLibraryAccessError } from '../../library/hooks/useLibrary'
import { followFailure } from '../api/followsApi'
import { followKeys, useFollowMutation } from '../hooks/useFollows'
import type { FollowRelationship } from '../types/follow.types'

// Relationship reads belong to the enclosing profile or directory, never to a card.
export function FollowButton({ viewer, id, relationship, checking = false, username, onConfirmed }: {
  viewer: number; id: number; relationship: FollowRelationship; checking?: boolean; username?: string; onConfirmed?: (follow: boolean) => void
}) {
  const [feedback, setFeedback] = useState('')
  const mutation = useFollowMutation(viewer, id, follow => { setFeedback(follow ? 'You’re now following this member.' : 'You unfollowed this member.'); onConfirmed?.(follow) })
  const pending = useIsMutating({ mutationKey: followKeys.mutation(viewer, id) }) > 0
  useLibraryAccessError(mutation.error, viewer)
  const allowed = relationship.is_following ? relationship.can_unfollow : relationship.can_follow
  return <div className="follow-action">
    {allowed ? <Button className={relationship.is_following ? 'follow-active' : 'primary'} disabled={pending || checking} aria-label={`${relationship.is_following ? 'Unfollow' : 'Follow'} ${username ? `@${username}` : 'this member'}`} onClick={() => { setFeedback(''); mutation.reset(); mutation.change(!relationship.is_following) }}>{pending ? 'Saving…' : relationship.is_following ? 'Following' : 'Follow'}</Button>
      : <p className="text-muted">Following new members is unavailable for your account.</p>}
    <p className="follow-feedback" role="status">{feedback}</p>
    {mutation.isError && <p role="alert">{followFailure(mutation.error).message}</p>}
  </div>
}

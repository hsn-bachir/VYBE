import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { activityFailure } from '../api/activityApi'
import { privacyOptions, usePrivacyMutation } from '../hooks/useActivity'
import { useLibraryAccessError } from '../../library/hooks/useLibrary'
import { Button } from '../../../components/ui/Button'
import type { SharingField } from '../types/activity.types'
import '../activity.css'

const categories: { field: SharingField; label: string; description: string }[] = [
  { field: 'share_reviews', label: 'Review activity', description: 'Share new public reviews. Editing an older review does not publish activity.' },
  { field: 'share_ratings', label: 'Rating activity', description: 'Share new ratings and meaningful rating changes.' },
  { field: 'share_collections', label: 'Collection activity', description: 'Share publication of public custom collections. Private collections and Favorites are never shared.' },
  { field: 'share_watched', label: 'Watched activity', description: 'Let followers’ Circle recommendations count future watches. No individual viewer names or watch history are shown.' },
]
export function ActivityPrivacySettings({ owner }: { owner: number }) {
  const result = useQuery(privacyOptions(owner))
  const [feedback, setFeedback] = useState('')
  const mutation = usePrivacyMutation(owner, operation => setFeedback(`${categories.find(c => c.field === operation.field)!.label} sharing is ${operation.value ? 'on for future qualifying actions' : 'off; its previously shared activity was removed'}.`))
  useLibraryAccessError(result.error, owner)
  const failure = result.isError ? activityFailure(result.error) : null
  return <section className="activity-privacy" aria-labelledby="activity-privacy-title"><p className="eyebrow">Your choice, always</p><h2 id="activity-privacy-title">Activity sharing</h2>
    <p id="activity-audience"><strong>Shared reviews, ratings and collections are public.</strong> They appear in Community’s For Everyone feed and on your public profile, visible to everyone—including signed-out visitors. Followers also see them in Following. The watched setting applies only to followers’ Circle recommendations.</p>
    <p className="text-muted">All categories start off. Enabling shares only future qualifying actions, never historical activity. Turning a category off removes its existing activity entries; turning it back on does not restore them. Original reviews, ratings and collection visibility stay unchanged.</p>
    {failure ? <div role="alert"><p>{failure.message}</p>{failure.retry && <Button onClick={() => void result.refetch()}>Retry privacy settings</Button>}</div>
      : result.isPending ? <p role="status">Loading sharing preferences…</p>
        : result.data && <fieldset disabled={mutation.isPending || result.isFetching} aria-describedby="activity-audience"><legend className="sr-only">Activity sharing categories</legend>
          {!result.data.can_enable_sharing && <p className="text-muted">Your account can turn sharing off, but cannot enable sharing right now.</p>}
          {categories.map(category => <label className="activity-privacy-choice" key={category.field}><input type="checkbox" checked={result.data[category.field]} disabled={!result.data.can_enable_sharing && !result.data[category.field]} onChange={event => { setFeedback(''); mutation.reset(); mutation.change(category.field, event.target.checked) }} /><span><strong>{category.label}</strong><span>{category.description}</span></span></label>)}
        </fieldset>}
    <p role="status" className="activity-feedback">{mutation.isPending ? 'Saving sharing preference…' : result.isFetching ? 'Checking current sharing preferences…' : feedback}</p>
    {mutation.isError && <p role="alert">{activityFailure(mutation.error).message}</p>}
  </section>
}

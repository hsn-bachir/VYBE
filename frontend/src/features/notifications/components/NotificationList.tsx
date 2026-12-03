import { useEffect, useRef, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { Avatar } from '../../../components/ui/Avatar'
import { Button } from '../../../components/ui/Button'
import { notificationFailure } from '../api/notificationsApi'
import { notificationListOptions, useNotificationCooldown, useNotificationRead } from '../hooks/useNotifications'
import type { Notification, NotificationCategory } from '../types/notification.types'
import type { MovieNightNotification } from '../types/notification.types'
import { isMovieNightNotificationKind } from '../types/notification.types'
import { movieNightNotificationTarget, prepareMovieNightNotificationNavigation } from '../hooks/notificationNavigation'
import { authKey } from '../../auth/hooks/useAuth'
import type { User } from '../../auth/types/auth.types'

const movieNightMessages: Record<MovieNightNotification['kind'], (title: string) => string> = {
  movie_night_invitation: title => `You were invited to “${title}”.`,
  movie_night_invitation_accepted: title => `An invitee accepted your invitation to “${title}”.`,
  movie_night_invitation_declined: title => `An invitee declined your invitation to “${title}”.`,
  movie_night_winner_selected: title => `A movie was selected for “${title}”.`,
  movie_night_cancelled: title => `“${title}” was cancelled.`,
  movie_night_rescheduled: title => `The schedule for “${title}” changed.`,
}

export function NotificationRow({ item, busy, read, navigate, viewer }: { item: Notification; busy: boolean; read: (id: string) => void; navigate?: () => void; viewer?: number }) {
  const location = useLocation()
  const go = useNavigate()
  const client = useQueryClient()
  const session = client.getQueryData<User | null>(authKey)
  const movie = isMovieNightNotificationKind(item.kind) && 'movie_night' in item ? item : null
  const target = movie ? movieNightNotificationTarget(movie) : null
  const follow = item.kind === 'follow'
  if (!follow && item.kind !== 'report_reviewed' && !movie) return null
  if (movie && !target) return <li className="notification-row"><p className="notification-copy">This Movie Night notification is unavailable.</p></li>
  const readLabel = follow ? `Mark notification from @${item.actor.username} as read` : movie ? `Mark Movie Night notification for ${movie.movie_night.title} as read` : 'Mark reviewed report notification as read'
  return <li className={`notification-row ${item.read_at === null ? 'is-unread' : ''}`}>
    {follow ? <Avatar username={item.actor.username} url={item.actor.avatar_url} /> : <span className="notification-system-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5">{movie ? <><rect x="4" y="5" width="16" height="16" rx="2" /><path d="M8 3v4m8-4v4M4 11h16m-10 3 5 2-5 2z" /></> : <><path d="M12 3 4 6v6c0 4 8 9 8 9s8-5 8-9V6L12 3Z" /><path d="m8 12 3 3 5-6" /></>}</svg></span>}
    <div className="notification-copy"><p>{follow ? <><Link to={`/users/${item.actor.id}`} state={{ publicProfileFrom: location.pathname + location.search }} onClick={() => { if (item.read_at === null && !busy) read(item.id); navigate?.() }}>@{item.actor.username}</Link> started following you.</> : movie ? target ? <Link to={target} onClick={event => {
      if (event.button !== 0) return
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
        if (item.read_at === null && !busy && session && client.getQueryData(authKey) === session) read(item.id)
        return
      }
      event.preventDefault()
      const destination = prepareMovieNightNotificationNavigation(client, viewer ?? session?.id ?? 0, movie, session)
      if (!destination) return
      if (item.read_at === null && !busy) read(item.id)
      navigate?.()
      go(destination)
    }}>{movieNightMessages[movie.kind](movie.movie_night.title)}</Link> : 'This Movie Night notification is unavailable.' : 'Your submitted report has been reviewed.'}</p>
      <time dateTime={item.created_at} title={new Date(item.created_at).toLocaleString()}>{new Date(item.created_at).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })}</time>
      <span className="notification-read-label">{item.read_at === null ? 'Unread' : 'Read'}</span>
    </div>
    {item.read_at === null && <Button className="compact ghost" disabled={busy} onClick={() => read(item.id)} aria-label={readLabel}>Mark read</Button>}
  </li>
}

export function NotificationList({ viewer, perPage = 20, before = null, navigate, onOlder, refreshVersion = 0, category = 'all' }: { viewer: number; perPage?: number; before?: string | null; navigate?: () => void; onOlder?: (id: string) => void; refreshVersion?: number; category?: NotificationCategory }) {
  const client = useQueryClient()
  const result = useQuery(notificationListOptions(client, viewer, perPage, before, category))
  const { refetch, isFetching } = result
  const observedVersion = useRef(refreshVersion)
  useEffect(() => {
    if (!refreshVersion || observedVersion.current === refreshVersion) return
    observedVersion.current = refreshVersion
    // Revalidate recent content only while its panel is mounted, reusing count refreshes.
    if (!isFetching) void refetch()
  }, [refreshVersion, isFetching, refetch])
  const [feedback, setFeedback] = useState('')
  const mutation = useNotificationRead(viewer, all => setFeedback(all ? 'Notifications marked as read.' : 'Notification marked as read.'))
  const cooling = useNotificationCooldown(result.error, result.errorUpdatedAt)
  const writeCooling = useNotificationCooldown(mutation.error, mutation.submittedAt)
  const read = (id: string, all = false) => { setFeedback(''); mutation.read(id, all) }
  const unavailable = result.isError
  const boundary = !unavailable && !result.isFetching ? result.data?.meta.read_through_id : null
  return <>
    <div className="notification-toolbar"><Button className="compact ghost" disabled={!boundary || mutation.busy || writeCooling} onClick={() => { if (boundary) read(boundary, true) }}>Mark all notifications as read</Button></div>
    {feedback && <p role="status" className="notification-feedback">{feedback}</p>}
    {mutation.isError && <p role="alert" className="form-error">{notificationFailure(mutation.error)}</p>}
    {unavailable ? <div role="alert" className="notification-state"><p>{notificationFailure(result.error)}</p><Button disabled={cooling || result.isFetching} onClick={() => void result.refetch()}>Try again</Button></div>
      : result.isPending ? <p role="status" className="notification-state">Loading notifications…</p>
        : result.data && <>
          {result.isFetching && <p role="status" className="text-muted">Refreshing notifications…</p>}
          {result.data.meta.unsupported_kinds && <p role="status">Some notifications require a newer version of VYBE. Reload this page to view them.</p>}
          {result.data.data.length ? <ul className="notification-list" aria-label="Notifications">{result.data.data.map(item => <NotificationRow key={item.id} item={item} viewer={viewer} busy={mutation.busy || writeCooling || result.isFetching} read={id => read(id)} navigate={navigate} />)}</ul>
            : !result.data.meta.unsupported_kinds && <div className="notification-state"><p>{before ? 'No notifications on this page.' : 'No notifications yet.'}</p><p className="text-muted">New followers, report updates and Movie Night notifications appear here.</p></div>}
          {onOlder && result.data.meta.next_before_id && <Button disabled={result.isFetching} onClick={() => onOlder(result.data!.meta.next_before_id!)}>Older notifications →</Button>}
        </>}
  </>
}

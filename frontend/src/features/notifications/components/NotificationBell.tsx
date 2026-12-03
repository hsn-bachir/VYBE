import { useEffect, useId, useRef, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useLocation } from 'react-router-dom'
import { Button } from '../../../components/ui/Button'
import { usePageVisible } from '../../../hooks/useMotionPreference'
import { notificationFailure } from '../api/notificationsApi'
import { unreadOptions, useNotificationSession } from '../hooks/useNotifications'
import { NotificationList } from './NotificationList'
import { installNotificationDismissal } from './notificationDismissal'
import '../notifications.css'

export function NotificationBell() {
  const session = useNotificationSession()
  // Remount transient disclosure state for a replacement authenticated identity.
  return session.allowed ? <EligibleNotificationBell key={session.viewer} viewer={session.viewer} /> : null
}
function EligibleNotificationBell({ viewer }: { viewer: number }) {
  const client = useQueryClient()
  const visible = usePageVisible()
  const unread = useQuery({ ...unreadOptions(client, viewer, true), enabled: visible })
  const location = useLocation()
  return <NotificationDisclosure key={location.key} viewer={viewer} count={!unread.isError ? unread.data?.unread_count : undefined} error={unread.error} refreshVersion={unread.isSuccess ? unread.dataUpdatedAt : 0} />
}
function NotificationDisclosure({ viewer, count, error, refreshVersion }: { viewer: number; count: number | undefined; error: unknown; refreshVersion: number }) {
  const [open, setOpen] = useState(false)
  const root = useRef<HTMLDivElement>(null)
  const trigger = useRef<HTMLButtonElement>(null)
  const heading = useRef<HTMLHeadingElement>(null)
  const panel = useId()
  useEffect(() => {
    if (!open || !root.current || !trigger.current) return
    heading.current?.focus({ preventScroll: true })
    return installNotificationDismissal(root.current, trigger.current, () => setOpen(false))
  }, [open])
  const label = count === undefined ? `Notifications, unread count ${error ? 'unavailable' : 'loading'}` : `Notifications, ${count} unread`
  return <div ref={root} className="notification-bell" onBlur={event => { if (event.relatedTarget && !event.currentTarget.contains(event.relatedTarget as Node)) setOpen(false) }}>
    <Button ref={trigger} className="ghost notification-trigger" aria-label={label} aria-expanded={open} aria-controls={panel} aria-haspopup="dialog" onClick={() => setOpen(!open)}>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" /></svg>
      {count !== undefined && count > 0 && <span className="notification-badge" aria-hidden="true">{count > 99 ? '99+' : count}</span>}
      {!!error && <span className="notification-badge is-unknown" aria-hidden="true">!</span>}
    </Button>
    {open && <section id={panel} role="dialog" aria-label="Recent notifications" className="notification-panel">
      <h2 ref={heading} tabIndex={-1}>Notifications<span className="accent-period">.</span></h2>
      {!!error && <p role="status" className="text-muted">{notificationFailure(error)}</p>}
      <NotificationList viewer={viewer} perPage={5} navigate={() => setOpen(false)} refreshVersion={refreshVersion} />
      <Link className="notification-view-all" to="/notifications" onClick={() => setOpen(false)}>View all notifications →</Link>
    </section>}
  </div>
}

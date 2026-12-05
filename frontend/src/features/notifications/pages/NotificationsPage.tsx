import { useSearchParams } from 'react-router-dom'
import { Button } from '../../../components/ui/Button'
import type { NotificationCategory } from '../types/notification.types'
import { notificationHistoryParams, notificationHistoryState } from '../hooks/notificationNavigation'
import { useNotificationSession } from '../hooks/useNotifications'
import { NotificationList } from '../components/NotificationList'
import '../notifications.css'

export default function NotificationsPage() {
  const session = useNotificationSession()
  const [params, setParams] = useSearchParams()
  const { before, category, valid } = notificationHistoryState(params)
  const newest = () => setParams(notificationHistoryParams(category))
  const categories: { value: NotificationCategory; label: string }[] = [{ value: 'all', label: 'All' }, { value: 'social', label: 'Social' }, { value: 'system', label: 'System' }]
  return <section className="notifications-page" aria-labelledby="notifications-heading">
    <div className="section-heading"><div><h1 id="notifications-heading">Notifications<span className="accent-period">.</span></h1><p className="text-muted">Your connections and updates, in one place.</p></div></div>
    {!valid ? <div role="alert"><p>Invalid notification link.</p><Button onClick={newest}>Newest notifications</Button></div>
      : session.auth.isPending || session.access.isPending ? <p role="status">Checking notification access…</p>
        : !session.allowed ? <div role="alert"><p>Notifications are unavailable for this session.</p><Button onClick={() => void session.access.refetch()}>Check account access</Button></div>
          : <><nav className="notification-pagination" aria-label="Notification categories">{categories.map(item => <Button key={item.value} aria-current={item.value === category ? 'page' : undefined} onClick={() => setParams(notificationHistoryParams(item.value))}>{item.label}</Button>)}</nav>
            <p className="text-muted">Unread counts and “Mark all notifications as read” include every category.</p>
            <nav className="notification-pagination" aria-label="Notification pages">{before && <Button onClick={newest}>Newest notifications</Button>}</nav><NotificationList key={`${session.viewer}:${category}:${before}`} viewer={session.viewer} before={before} category={category} onOlder={id => setParams(notificationHistoryParams(category, id))} /></>}
  </section>
}

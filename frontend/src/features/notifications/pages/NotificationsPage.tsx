import { useSearchParams } from 'react-router-dom'
import { Button } from '../../../components/ui/Button'
import { notificationId } from '../api/notificationsApi'
import { useNotificationSession } from '../hooks/useNotifications'
import { NotificationList } from '../components/NotificationList'
import '../notifications.css'

export default function NotificationsPage() {
  const session = useNotificationSession()
  const [params, setParams] = useSearchParams()
  const before = params.get('before_id')
  const valid = (before === null || notificationId(before)) && [...params.keys()].every(key => key === 'before_id') && params.getAll('before_id').length <= 1
  const newest = () => setParams({})
  return <section className="notifications-page" aria-labelledby="notifications-heading">
    <div className="section-heading"><div><h1 id="notifications-heading">Notifications<span className="accent-period">.</span></h1><p className="text-muted">Your connections, one new introduction at a time.</p></div></div>
    {!valid ? <div role="alert"><p>Invalid notification link.</p><Button onClick={newest}>Newest notifications</Button></div>
      : session.auth.isPending || session.access.isPending ? <p role="status">Checking notification access…</p>
        : !session.allowed ? <div role="alert"><p>Notifications are unavailable for this session.</p><Button onClick={() => void session.access.refetch()}>Check account access</Button></div>
          : <><nav className="notification-pagination" aria-label="Notification pages">{before && <Button onClick={newest}>Newest notifications</Button>}</nav><NotificationList key={`${session.viewer}:${before}`} viewer={session.viewer} before={before} onOlder={id => setParams({ before_id: id })} /></>}
  </section>
}

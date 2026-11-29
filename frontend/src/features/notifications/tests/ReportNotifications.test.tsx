import { IsRestoringProvider, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import { authKey, storeAuthenticatedUser } from '../../auth/hooks/useAuth'
import { accessKey } from '../../auth/hooks/useAccess'
import { readNotifications } from '../api/notificationsApi'
import { notificationKeys, refreshNotifications } from '../hooks/notificationCache'
import { notificationListOptions } from '../hooks/useNotifications'
import { notificationHistoryParams, notificationHistoryState } from '../hooks/notificationNavigation'
import { NotificationList, NotificationRow } from '../components/NotificationList'
import NotificationsPage from '../pages/NotificationsPage'
import type { Notification, NotificationPage } from '../types/notification.types'

const viewer = { id: 5, username: 'viewer', email: 'fixture@example.test', avatar_url: null, email_verified_at: '2026-01-01' }
const system: Notification = { id: '9007199254740993', kind: 'report_reviewed', created_at: '2026-11-29T10:00:00.000000Z', read_at: null }
const follow: Notification = { ...system, id: '9007199254740994', kind: 'follow', actor: { id: 7, username: 'member', avatar_url: null } }
const page = (data: Notification[] = [system]): NotificationPage => ({ data, meta: { per_page: 20, next_before_id: null, read_through_id: follow.id } })
const clients: QueryClient[] = []
function cache() { const client = new QueryClient(); clients.push(client); client.setQueryData(authKey, viewer); client.setQueryData(accessKey(5), { role: 'user', account_status: 'restricted', can_read_notifications: true }); return client }
function render(client: QueryClient, content: React.ReactNode, path = '/notifications') {
  return renderToStaticMarkup(<QueryClientProvider client={client}><IsRestoringProvider value><MemoryRouter initialEntries={[path]}>{content}</MemoryRouter></IsRestoringProvider></QueryClientProvider>)
}
afterEach(() => { vi.restoreAllMocks(); clients.splice(0).forEach(client => client.clear()) })

it('projects a neutral system DTO without trusting actor, report, outcome or moderation details', async () => {
  vi.spyOn(api, 'get').mockResolvedValue({ data: { ...page(), data: [{ ...system, actor: { id: 1, username: 'private moderator' }, report_id: 9, resolution_action: 'hide', resolution_note: 'private' }] } })
  expect(await readNotifications(20, null)).toEqual(page())
})
it('renders a shield and exact neutral wording with no profile, report or admin destination', () => {
  const html = render(cache(), <NotificationRow item={system} busy={false} read={() => {}} />)
  expect(html).toContain('Your submitted report has been reviewed.')
  expect(html).toContain('notification-system-icon')
  expect(html).toContain('Mark reviewed report notification as read')
  expect(html).not.toContain('href=')
  expect(html).not.toContain('/admin')
  expect(html).not.toContain('actor')
})
it('sends a server-side category with the existing string boundary and AbortSignal', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: page() }), signal = new AbortController().signal
  await readNotifications(20, follow.id, signal, 'system')
  expect(get).toHaveBeenCalledExactlyOnceWith('/api/v1/me/notifications', { params: { per_page: 20, before_id: follow.id, category: 'system' }, signal })
  await expect(readNotifications(20, null, signal, 'movie_nights' as never)).rejects.toThrow('Invalid notification link.')
  expect(get).toHaveBeenCalledTimes(1)
})
it('does not trust a category response containing another supported kind', async () => {
  vi.spyOn(api, 'get').mockResolvedValue({ data: page([follow]) })
  await expect(readNotifications(20, null, undefined, 'system')).rejects.toThrow()
})
it('keeps supported rows, warns on future kinds and advances using the raw server boundary', async () => {
  vi.spyOn(api, 'get').mockResolvedValue({ data: { data: [follow, { ...system, kind: 'future_kind', private_payload: 'never show' }], meta: { per_page: 2, next_before_id: system.id, read_through_id: follow.id } } })
  const result = await readNotifications(2, null)
  expect(result.data).toEqual([follow]); expect(result.meta.next_before_id).toBe(system.id); expect(result.meta.unsupported_kinds).toBe(true)
  const client = cache(); client.setQueryData(notificationKeys.list(5, 2, null), result)
  const html = render(client, <NotificationList viewer={5} perPage={2} onOlder={() => {}} />)
  expect(html).toContain('newer version of VYBE'); expect(html).toContain('started following you.'); expect(html).toContain('Older notifications')
  expect(html).not.toContain('never show')
})
it('does not disguise an unsupported-only page as an empty inbox', () => {
  const client = cache(); client.setQueryData(notificationKeys.list(5, 20, null), { ...page([]), meta: { ...page().meta, unsupported_kinds: true } })
  const html = render(client, <NotificationList viewer={5} />)
  expect(html).toContain('newer version of VYBE'); expect(html).not.toContain('No notifications yet.')
  expect(render(client, <NotificationRow item={{ ...system, kind: 'future_kind' } as never} busy={false} read={() => {}} />)).toBe('')
})
it('isolates category keys while retaining global unread/read-all scope', () => {
  const client = cache()
  expect(notificationKeys.list(5, 20, null, 'social')).not.toEqual(notificationKeys.list(5, 20, null, 'system'))
  client.setQueryData(notificationKeys.list(5, 20, null, 'system'), page())
  const html = render(client, <NotificationsPage />, '/notifications?category=system')
  expect(html).toContain('All'); expect(html).toContain('Social'); expect(html).toContain('System'); expect(html).not.toContain('Movie Nights')
  expect(html).toContain('include every category'); expect(html).toContain('Mark all notifications as read')
  expect(html).toContain('Your submitted report has been reviewed.')
})
it('resets category pagination and preserves the selected category on older/newest/back URLs', () => {
  expect(notificationHistoryParams('social').toString()).toBe('category=social')
  const older = notificationHistoryParams('system', system.id)
  expect(notificationHistoryState(older)).toEqual({ category: 'system', before: system.id, valid: true })
  expect(notificationHistoryParams('system').has('before_id')).toBe(false)
  expect(notificationHistoryParams('all').toString()).toBe('')
  for (const query of ['category=movie_nights', 'category=system&category=social', 'category=system&before_id=01']) expect(notificationHistoryState(new URLSearchParams(query)).valid).toBe(false)
})
it('does not require an actor when synchronizing identity and removes system caches on account switch', async () => {
  const client = cache(), key = notificationKeys.list(5, 20, null, 'system')
  client.setQueryData(key, page()); await refreshNotifications(client, () => true, 7)
  expect(client.getQueryData(key)).toEqual(page())
  await refreshNotifications(client, () => true, 7, true); expect(client.getQueryData(key)).toBeUndefined()
  client.setQueryData(key, page()); await storeAuthenticatedUser(client, { ...viewer, id: 6 }); expect(client.getQueryData(key)).toBeUndefined()
})
it('uses no history polling timer for any category', () => {
  expect(notificationListOptions(cache(), 5, 20, null, 'system')).not.toHaveProperty('refetchInterval')
})

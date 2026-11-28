import { IsRestoringProvider, MutationObserver, QueryClient, QueryClientProvider, QueryObserver } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import { authKey, isPrivateSessionQuery, storeAuthenticatedUser } from '../../auth/hooks/useAuth'
import { accessKey } from '../../auth/hooks/useAccess'
import type { User } from '../../auth/types/auth.types'
import { notificationId, markNotificationsRead, notificationFailure, notificationRetryAt, readNotifications, readUnreadNotifications } from '../api/notificationsApi'
import { notificationKeys, refreshNotifications } from '../hooks/notificationCache'
import { notificationEligible, notificationListOptions, notificationMutationOptions, submitNotificationRead, unreadOptions } from '../hooks/useNotifications'
import { NotificationBell } from '../components/NotificationBell'
import { NotificationList, NotificationRow } from '../components/NotificationList'
import { installNotificationDismissal } from '../components/notificationDismissal'
import NotificationsPage from '../pages/NotificationsPage'
import { synchronizeProfile } from '../../profile/hooks/useProfile'
import { useAdminUserChange } from '../../admin/hooks/useAdminUsers'
import type { Notification, NotificationPage } from '../types/notification.types'

const viewer: User = { id: 5, username: 'viewer', email: 'fixture@example.test', email_verified_at: '2026-01-01', avatar_url: null }
const access = { role: 'user' as const, account_status: 'active' as const, can_read_notifications: true }
const entry: Notification = { id: '9007199254740993', kind: 'follow', actor: { id: 7, username: 'film_fan', avatar_url: null }, created_at: '2026-11-28T10:00:00.000000Z', read_at: null }
const page = (entries = [entry], next: string | null = null, perPage = 20): NotificationPage => ({ data: entries, meta: { per_page: perPage, next_before_id: next, read_through_id: entry.id } })
const failure = (status: number, headers = {}) => ({ isAxiosError: true, response: { status, headers, data: { message: 'private diagnostic' } } })
const clients: QueryClient[] = []
function cache() { const client = new QueryClient({ defaultOptions: { queries: { gcTime: Infinity, retry: false } } }); clients.push(client); client.setQueryData(authKey, viewer); client.setQueryData(accessKey(5), access); return client }
function render(client: QueryClient, child: React.ReactNode, path = '/notifications') {
  return renderToStaticMarkup(<QueryClientProvider client={client}><IsRestoringProvider value><MemoryRouter initialEntries={[path]}>{child}</MemoryRouter></IsRestoringProvider></QueryClientProvider>)
}
afterEach(() => { vi.restoreAllMocks(); clients.splice(0).forEach(client => client.clear()) })

it('uses a bounded cancellable Core request and strips all unapproved identity fields', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { ...page(), data: [{ ...entry, secret: 'private', actor: { ...entry.actor, email: 'private', invitation_pending: true } }] } })
  const signal = new AbortController().signal
  expect(await readNotifications(20, null, signal)).toEqual(page())
  expect(get).toHaveBeenCalledExactlyOnceWith('/api/v1/me/notifications', { params: { per_page: 20 }, signal })
  get.mockResolvedValueOnce({ data: page([{ ...entry, id: '9007199254740992' }]) })
  await readNotifications(20, entry.id, signal)
  expect(get).toHaveBeenLastCalledWith('/api/v1/me/notifications', { params: { per_page: 20, before_id: entry.id }, signal })
})
it.each(['0', '01', '-1', '1e2', ' 1', '', '9223372036854775808', '18446744073709551615'])('rejects invalid notification IDs without sending requests: %s', async id => {
  const get = vi.spyOn(api, 'get')
  expect(notificationId(id)).toBe(false)
  await expect(readNotifications(20, id)).rejects.toThrow()
  await expect(markNotificationsRead(id, false, () => true)).rejects.toThrow()
  expect(get).not.toHaveBeenCalled()
})
it('keeps maximum signed BIGINT IDs as strings and accepts empty pages with a nonempty global boundary', async () => {
  vi.spyOn(api, 'get').mockResolvedValue({ data: page([{ ...entry, id: '9223372036854775807' }]) })
  // The row must not exceed its server boundary.
  await expect(readNotifications(20, null)).rejects.toThrow()
  vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [], meta: { per_page: 20, next_before_id: null, read_through_id: '9223372036854775807' } } })
  expect((await readNotifications(20, '9223372036854775807')).meta.read_through_id).toBe('9223372036854775807')
  expect(notificationId('9223372036854775807')).toBe(true)
})
it.each([
  { ...entry, id: 9007199254740992 }, { ...entry, kind: 'movie_night' }, { ...entry, created_at: 'invalid' },
  { ...entry, actor: { ...entry.actor, id: '7' } }, { ...entry, read_at: false },
])('rejects malformed and unsupported rows rather than presenting fake follow events', async item => {
  vi.spyOn(api, 'get').mockResolvedValue({ data: page([item as Notification]) })
  await expect(readNotifications(20, null)).rejects.toThrow('Notifications are unavailable.')
})
it('rejects repeated, out-of-order and nonadvancing pagination results', async () => {
  const get = vi.spyOn(api, 'get')
  for (const result of [page([entry, entry]), page([entry], '1'), page([entry], entry.id, 1)]) {
    get.mockResolvedValueOnce({ data: result })
    await expect(readNotifications(result.meta.per_page, entry.id)).rejects.toThrow()
  }
})
it('reads authoritative count and boundary together without exposing extra fields', async () => {
  const signal = new AbortController().signal
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { unread_count: 2, read_through_id: entry.id, secret: 'private' } } })
  expect(await readUnreadNotifications(signal)).toEqual({ unread_count: 2, read_through_id: entry.id })
  expect(get).toHaveBeenCalledWith('/api/v1/me/notifications/unread-count', { signal })
  get.mockResolvedValueOnce({ data: { data: { unread_count: 1, read_through_id: null } } })
  await expect(readUnreadNotifications()).rejects.toThrow()
})
it('sends exact body-free individual and captured-boundary bulk PATCH requests after CSRF', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({})
  const patch = vi.spyOn(api, 'patch').mockResolvedValue({ status: 204 })
  await markNotificationsRead(entry.id, false, () => true)
  expect(patch).toHaveBeenLastCalledWith(`/api/v1/me/notifications/${entry.id}/read`)
  await markNotificationsRead(entry.id, true, () => true)
  expect(patch).toHaveBeenLastCalledWith('/api/v1/me/notifications/read-all', { through_id: entry.id })
  expect(get).toHaveBeenCalledTimes(2)
  patch.mockResolvedValueOnce({ status: 200 })
  await expect(markNotificationsRead(entry.id, false, () => true)).rejects.toThrow('confirmed')
})
it('checks the originating session again after CSRF before sending a write', async () => {
  let current = true
  vi.spyOn(api, 'get').mockImplementationOnce(async () => { current = false; return {} })
  const patch = vi.spyOn(api, 'patch')
  await expect(markNotificationsRead(entry.id, true, () => current)).rejects.toThrow('account changed')
  expect(patch).not.toHaveBeenCalled()
})
it.each([0, 3, 150])('renders an eligible bell with an authoritative accessible count: %s', count => {
  const client = cache(); client.setQueryData(notificationKeys.unread(5), { unread_count: count, read_through_id: count ? entry.id : null })
  const html = render(client, <NotificationBell />)
  expect(html).toContain(`Notifications, ${count} unread`)
  expect(html).toContain('aria-expanded="false"')
  expect(html).not.toContain('role="menu"')
  expect(html.includes('notification-badge')).toBe(count > 0)
  if (count > 99) expect(html).toContain('99+')
  expect(html).not.toContain('Recent notifications')
  expect(client.getQueryData(notificationKeys.list(5, 5, null))).toBeUndefined()
})
it('does not mount a bell for guest, unresolved capability, failure, unverified or ineligible sessions', () => {
  const client = cache()
  for (const user of [null, { ...viewer, email_verified_at: null }]) { client.setQueryData(authKey, user); expect(render(client, <NotificationBell />)).toBe('') }
  client.setQueryData(authKey, viewer)
  for (const state of [{ ...access, can_read_notifications: false }, { ...access, can_read_notifications: undefined }, { ...access, account_status: 'banned' }]) {
    client.setQueryData(accessKey(5), state); expect(render(client, <NotificationBell />)).toBe('')
  }
  client.removeQueries({ queryKey: accessKey(5) }); expect(render(client, <NotificationBell />)).toBe('')
  expect(notificationEligible(viewer, { ...access, account_status: 'restricted' })).toBe(true)
})
it('fails closed when a formerly eligible capability check fails', async () => {
  const client = cache()
  await client.fetchQuery({ queryKey: accessKey(5), queryFn: () => Promise.reject(failure(500)), retry: false }).catch(() => {})
  expect(render(client, <NotificationBell />)).toBe('')
})
it('does not present a failed count as a confirmed zero', async () => {
  const client = cache(), key = notificationKeys.unread(5)
  client.setQueryData(key, { unread_count: 0, read_through_id: null })
  await client.fetchQuery({ queryKey: key, queryFn: () => Promise.reject(failure(500)), retry: false }).catch(() => {})
  const html = render(client, <NotificationBell />)
  expect(html).toContain('unread count unavailable')
  expect(html).not.toContain('Notifications, 0 unread')
})
it.each([500, 429])('renders recoverable list failure and rate-limit feedback safely: %s', async status => {
  const client = cache(), key = notificationKeys.list(5, 20, null)
  await client.fetchQuery({ queryKey: key, queryFn: () => Promise.reject(failure(status, { 'retry-after': '60' })), retry: false }).catch(() => {})
  const html = render(client, <NotificationList viewer={5} />)
  expect(html).toContain('Try again')
  expect(html).not.toContain('private diagnostic')
  if (status === 429) expect(html).toContain('Too many requests')
})
it('renders historic wording, safe avatar fallback, profile link and separate read button', () => {
  const html = render(cache(), <NotificationRow item={{ ...entry, actor: { ...entry.actor, username: '<script>long_name</script>', avatar_url: 'javascript:unsafe()' } }} busy={false} read={() => {}} />)
  expect(html).toContain('started following you.')
  expect(html).toContain('href="/users/7"')
  expect(html).toContain('&lt;script&gt;')
  expect(html).not.toContain('javascript:')
  expect(html).toContain('</a> started following you.')
  expect(html).toContain('dateTime="2026-11-28T10:00:00.000000Z"')
  expect(html).toContain('Mark read')
  expect(render(cache(), <NotificationRow item={{ ...entry, read_at: entry.created_at }} busy={false} read={() => {}} />)).not.toContain('Mark read')
})
it('renders empty, loading and paginated history states without another polling owner', () => {
  const client = cache()
  expect(render(client, <NotificationList viewer={5} />)).toContain('Loading notifications')
  client.setQueryData(notificationKeys.list(5, 20, null), page([]))
  expect(render(client, <NotificationList viewer={5} />)).toContain('No notifications yet.')
  client.setQueryData(notificationKeys.list(5, 20, null), page([entry]))
  expect(render(client, <NotificationsPage />)).toContain('started following you.')
  expect(render(client, <NotificationsPage />, '/notifications?before_id=9007199254740993')).toContain('Newest notifications')
  expect(render(client, <NotificationsPage />, '/notifications?before_id=01')).toContain('Invalid notification link.')
  expect(render(client, <NotificationsPage />, '/notifications?before_id=1&before_id=2')).toContain('Invalid notification link.')
  expect(notificationListOptions(client, 5, 20, null)).not.toHaveProperty('refetchInterval')
})
it('handles Escape, outside interaction and listener cleanup with focus restoration only for Escape', () => {
  const doc = new EventTarget(), close = vi.fn(), focus = vi.fn()
  let inside = true
  const stop = installNotificationDismissal({ contains: () => inside } as unknown as HTMLElement, { focus } as unknown as HTMLButtonElement, close, doc as unknown as Document)
  doc.dispatchEvent(new Event('pointerdown')); expect(close).not.toHaveBeenCalled()
  inside = false; doc.dispatchEvent(new Event('pointerdown')); expect(close).toHaveBeenCalledTimes(1); expect(focus).not.toHaveBeenCalled()
  doc.dispatchEvent(Object.assign(new Event('keydown', { cancelable: true }), { key: 'Escape' }))
  expect(close).toHaveBeenCalledTimes(2); expect(focus).toHaveBeenCalledWith({ preventScroll: true })
  stop(); doc.dispatchEvent(Object.assign(new Event('keydown'), { key: 'Escape' })); expect(close).toHaveBeenCalledTimes(2)
})
it('keeps confirmed reads successful when list refresh fails and never invents a timestamp or decrements the counter', async () => {
  const client = cache(), key = notificationKeys.list(5, 20, null), confirmed = vi.fn()
  client.setQueryData(key, page()); client.setQueryData(notificationKeys.unread(5), { unread_count: 3, read_through_id: entry.id })
  const observer = new QueryObserver(client, { queryKey: key, queryFn: () => Promise.reject(failure(500)), staleTime: Infinity, retry: false })
  const stop = observer.subscribe(() => {})
  vi.spyOn(api, 'get').mockResolvedValue({}); vi.spyOn(api, 'patch').mockResolvedValue({ status: 204 })
  const mutation = new MutationObserver(client, notificationMutationOptions(client, 5, confirmed))
  await mutation.mutate({ id: entry.id, all: false, session: viewer })
  await vi.waitFor(() => expect(observer.getCurrentResult().isError).toBe(true))
  expect(mutation.getCurrentResult().status).toBe('success'); expect(confirmed).toHaveBeenCalledWith(false)
  expect(client.getQueryData(notificationKeys.unread(5))).toBeUndefined()
  stop()
})
it('preserves failed writes and recovers unavailable notifications with authoritative refresh', async () => {
  const client = cache(), key = notificationKeys.list(5, 20, null), confirmed = vi.fn()
  client.setQueryData(key, page())
  vi.spyOn(api, 'get').mockResolvedValue({}); const patch = vi.spyOn(api, 'patch').mockRejectedValue(failure(500))
  const mutation = new MutationObserver(client, notificationMutationOptions(client, 5, confirmed))
  await expect(mutation.mutate({ id: entry.id, all: false, session: viewer })).rejects.toBeTruthy()
  expect(confirmed).not.toHaveBeenCalled(); expect(client.getQueryData(key)).toEqual(page())
  patch.mockRejectedValueOnce(failure(404))
  await expect(mutation.mutate({ id: entry.id, all: false, session: viewer })).rejects.toBeTruthy()
  await vi.waitFor(() => expect(client.getQueryData(key)).toBeUndefined())
})
it('captures the observed bulk boundary before CSRF even when a new notification arrives', async () => {
  const client = cache(), confirmed = vi.fn()
  const newer = '9007199254740994'
  const get = vi.spyOn(api, 'get').mockImplementationOnce(async () => { client.setQueryData(notificationKeys.unread(5), { unread_count: 2, read_through_id: newer }); return {} })
  const patch = vi.spyOn(api, 'patch').mockResolvedValue({ status: 204 })
  const mutation = new MutationObserver(client, notificationMutationOptions(client, 5, confirmed))
  await mutation.mutate({ id: entry.id, all: true, session: viewer })
  expect(get).toHaveBeenCalledTimes(1)
  expect(patch).toHaveBeenCalledWith('/api/v1/me/notifications/read-all', { through_id: entry.id })
  expect(confirmed).toHaveBeenCalledWith(true)
})
it('prevents duplicate in-flight submissions and ignores old-account mutation callbacks', async () => {
  const client = cache(), confirmed = vi.fn()
  let finish!: (value: { status: number }) => void
  vi.spyOn(api, 'get').mockResolvedValue({}); vi.spyOn(api, 'patch').mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
  const mutation = new MutationObserver(client, notificationMutationOptions(client, 5, confirmed))
  const pending = mutation.mutate({ id: entry.id, all: false, session: viewer })
  await vi.waitFor(() => expect(finish).toBeTypeOf('function'))
  expect(submitNotificationRead(client, 5, entry.id, true, vi.fn())).toBe(false)
  await storeAuthenticatedUser(client, { ...viewer, id: 6 })
  finish({ status: 204 }); await expect(pending).rejects.toThrow('account changed')
  expect(confirmed).not.toHaveBeenCalled()
  expect(client.getQueryData(authKey)).toMatchObject({ id: 6 })
})
it('cancels late account queries and clears all private notification families on account replacement', async () => {
  const client = cache(); let finish!: (value: { data: NotificationPage }) => void; let signal: AbortSignal | undefined
  vi.spyOn(api, 'get').mockImplementationOnce((_url, config) => { signal = config?.signal as AbortSignal; return new Promise(resolve => { finish = resolve }) })
  const pending = client.fetchQuery(notificationListOptions(client, 5, 20, null)).catch(() => {})
  client.setQueryData(notificationKeys.cooldown(5), { until: 100 })
  expect(isPrivateSessionQuery({ queryKey: notificationKeys.cooldown(5) })).toBe(true)
  await storeAuthenticatedUser(client, { ...viewer, id: 6 }); expect(signal?.aborted).toBe(true)
  finish({ data: page() }); await pending
  expect(client.getQueryData(notificationKeys.list(5, 20, null))).toBeUndefined()
  expect(client.getQueryData(notificationKeys.cooldown(5))).toBeUndefined()
})
it.each([401, 403])('revokes notification capability and clears stale data after authoritative denial %s', async status => {
  const client = cache(); client.setQueryData(notificationKeys.list(5, 20, null), page())
  vi.spyOn(api, 'get').mockRejectedValue(failure(status))
  await client.fetchQuery(unreadOptions(client, 5)).catch(() => {})
  await vi.waitFor(() => expect(client.getQueryData(notificationKeys.list(5, 20, null))).toBeUndefined())
  expect(client.getQueryData(accessKey(5))).toMatchObject({ can_read_notifications: false })
  expect(render(client, <NotificationBell />)).toBe('')
})
it('honors Retry-After across recent/history/count remounts without extending the deadline', async () => {
  const client = cache(), get = vi.spyOn(api, 'get').mockRejectedValue(failure(429, { 'retry-after': '120' }))
  await expect(client.fetchQuery(unreadOptions(client, 5))).rejects.toThrow()
  const deadline = client.getQueryData<{ until: number }>(notificationKeys.cooldown(5))!.until
  await expect(client.fetchQuery(notificationListOptions(client, 5, 5, null))).rejects.toThrow()
  expect(get).toHaveBeenCalledTimes(1)
  expect(client.getQueryData<{ until: number }>(notificationKeys.cooldown(5))!.until).toBe(deadline)
  expect(notificationRetryAt(failure(429, { 'retry-after': '2' }), 1000)).toBe(3000)
  expect(notificationRetryAt(failure(429), 1000)).toBe(61000)
})
it('synchronizes identity projections after profile edits and all notification pages after eligibility restoration', async () => {
  const client = cache(), key = notificationKeys.list(5, 20, null)
  client.setQueryData(key, page([{ ...entry, actor: { ...entry.actor, id: 5 } }]))
  await synchronizeProfile(client, 5, { user: { ...viewer, username: 'changed' }, bio: null, member_since: null, statistics: { watched_count: 0, watchlist_count: 0, review_count: 0 } })
  expect(client.getQueryData(key)).toBeUndefined()
  const capture = vi.fn<(mutation: ReturnType<typeof useAdminUserChange>) => void>()
  function Hook() { capture(useAdminUserChange(5)); return null }
  render(client, <Hook />)
  vi.spyOn(api, 'get').mockResolvedValue({}); vi.spyOn(api, 'put').mockResolvedValue({ data: { data: { id: 7, username: 'restored', account_status: 'active' } } })
  client.setQueryData(key, page([])); client.setQueryData(notificationKeys.unread(5), { unread_count: 0, read_through_id: null })
  await capture.mock.lastCall![0].mutateAsync({ kind: 'status', id: 7, values: { account_status: 'active' } })
  expect(client.getQueryData(key)).toBeUndefined(); expect(client.getQueryData(notificationKeys.unread(5))).toBeUndefined()
})
it('refreshes only notification queries and cancels unresolved identity projections', async () => {
  const client = cache(), key = notificationKeys.list(5, 20, null)
  let finish!: (value: NotificationPage) => void; let signal: AbortSignal | undefined
  const pending = client.fetchQuery({ queryKey: key, queryFn: context => { signal = context.signal; return new Promise<NotificationPage>(resolve => { finish = resolve }) } }).catch(() => {})
  const unrelated = [['movies', 'detail', '550'], ['me', 5, 'activity'], ['me', 5, 'collections'], ['public-profile-reviews', 7]]
  unrelated.forEach(key => client.setQueryData(key, 'preserved'))
  await refreshNotifications(client, () => true, 7)
  expect(signal?.aborted).toBe(true); finish(page()); await pending
  unrelated.forEach(key => expect(client.getQueryData(key)).toBe('preserved'))
})
it('never displays private diagnostics in failure feedback', () => {
  for (const status of [401, 403, 404, 422, 429, 500]) expect(notificationFailure(failure(status))).not.toContain('private diagnostic')
})

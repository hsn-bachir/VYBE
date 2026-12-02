import { IsRestoringProvider, MutationObserver, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import { authKey, storeAuthenticatedUser } from '../../auth/hooks/useAuth'
import { accessKey } from '../../auth/hooks/useAccess'
import { guardedRequest, nightKeys, requestContext } from '../../movie-nights/hooks/cache'
import { readNotifications } from '../api/notificationsApi'
import { NotificationList, NotificationRow } from '../components/NotificationList'
import { notificationKeys } from '../hooks/notificationCache'
import { movieNightNotificationTarget, prepareMovieNightNotificationNavigation } from '../hooks/notificationNavigation'
import { notificationMutationOptions } from '../hooks/useNotifications'
import type { MovieNightNotification, MovieNightNotificationKind, NotificationPage } from '../types/notification.types'

const viewer = { id: 5, username: 'viewer', email: 'fixture@example.test', avatar_url: null, email_verified_at: '2026-01-01' }
const entry: MovieNightNotification = { id: '9007199254740993', kind: 'movie_night_invitation', created_at: '2026-12-02T10:00:00.000000Z', read_at: null,
  movie_night: { id: 12, title: 'Friday cinema', starts_at: '2026-12-04T18:00:00.000000Z', timezone: 'Asia/Beirut', status: 'scheduled', can_view_details: false } }
const messages: [MovieNightNotificationKind, string][] = [
  ['movie_night_invitation', 'You were invited to “Friday cinema”.'],
  ['movie_night_invitation_accepted', 'An invitee accepted your invitation to “Friday cinema”.'],
  ['movie_night_invitation_declined', 'An invitee declined your invitation to “Friday cinema”.'],
  ['movie_night_winner_selected', 'A movie was selected for “Friday cinema”.'],
  ['movie_night_cancelled', '“Friday cinema” was cancelled.'],
  ['movie_night_rescheduled', 'The schedule for “Friday cinema” changed.'],
]
const page = (item = entry): NotificationPage => ({ data: [item], meta: { per_page: 20, next_before_id: null, read_through_id: item.id } })
const clients: QueryClient[] = []
function cache() {
  const client = new QueryClient(); clients.push(client)
  client.setQueryData(authKey, viewer)
  client.setQueryData(accessKey(5), { role: 'user', account_status: 'restricted', can_read_notifications: true })
  return client
}
function render(client: QueryClient, node: React.ReactNode) {
  return renderToStaticMarkup(<QueryClientProvider client={client}><IsRestoringProvider value><MemoryRouter initialEntries={['/notifications']}>{node}</MemoryRouter></IsRestoringProvider></QueryClientProvider>)
}
afterEach(() => { vi.restoreAllMocks(); clients.splice(0).forEach(client => client.clear()) })

it.each(messages)('projects and renders %s in System with the current title', async (kind, message) => {
  const item: MovieNightNotification = { ...entry, kind }
  vi.spyOn(api, 'get').mockResolvedValue({ data: page(item) })
  expect(await readNotifications(20, null, undefined, 'system')).toEqual(page(item))
  const html = render(cache(), <NotificationRow item={item} busy={false} read={() => {}} />)
  expect(html).toContain(message)
  expect(html).toContain('href="/movie-nights?view=invitations"')
  expect(html).toContain('Mark Movie Night notification for Friday cinema as read')
  expect(html).toContain('notification-system-icon')
  expect(html).not.toContain('submitted report')
  await expect(readNotifications(20, null, undefined, 'social')).rejects.toThrow('Notifications are unavailable.')
})

it.each([true, false])('uses only can_view_details=%s for safe event navigation', allowed => {
  const client = cache()
  const item = { ...entry, movie_night: { ...entry.movie_night, can_view_details: allowed } }
  const target = allowed ? '/movie-nights/12' : '/movie-nights?view=invitations'
  expect(movieNightNotificationTarget(item)).toBe(target)
  expect(render(client, <NotificationRow item={item} busy={false} read={() => {}} />)).toContain(`href="${target}"`)
  expect(prepareMovieNightNotificationNavigation(client, 5, item, viewer)).toBe(target)
})

it('discards private extra fields and arbitrary URLs instead of storing or rendering them', async () => {
  const raw = { ...entry, invitation_id: 99, actor: { username: 'private identity' }, movie_night: { ...entry.movie_night,
    location: 'private address', meeting_url: 'https://private.example.test', votes: [1], finalized_tmdb_id: 550, url: 'javascript:bad()' } }
  vi.spyOn(api, 'get').mockResolvedValue({ data: { ...page(), data: [raw] } })
  const result = await readNotifications(20, null)
  expect(result).toEqual(page())
  const html = render(cache(), <NotificationRow item={result.data[0]} busy={false} read={() => {}} />)
  for (const secret of ['private address', 'private.example', 'private identity', 'javascript:', 'finalized_tmdb_id', 'invitation_id']) expect(html).not.toContain(secret)
})

it.each([
  undefined, null, [], {},
  { ...entry.movie_night, id: '12' }, { ...entry.movie_night, id: 0 }, { ...entry.movie_night, id: -1 },
  { ...entry.movie_night, id: 12.5 }, { ...entry.movie_night, id: Number.MAX_SAFE_INTEGER + 1 },
  { ...entry.movie_night, id: '12/../../admin' }, { ...entry.movie_night, title: '' },
  { ...entry.movie_night, starts_at: 'bad' }, { ...entry.movie_night, timezone: null },
  { ...entry.movie_night, status: 'deleted' }, { ...entry.movie_night, can_view_details: 'false' },
  { ...entry.movie_night, can_view_details: undefined },
])('fails closed for malformed or missing event projection: %j', async movie_night => {
  vi.spyOn(api, 'get').mockResolvedValue({ data: { ...page(), data: [{ ...entry, movie_night }] } })
  await expect(readNotifications(20, null)).rejects.toThrow('Notifications are unavailable.')
})

it('shows a recoverable notification error for a malformed event instead of creating a fake link', async () => {
  const client = cache()
  vi.spyOn(api, 'get').mockResolvedValue({ data: { ...page(), data: [{ ...entry, movie_night: null }] } })
  const key = notificationKeys.list(5, 20, null, 'system')
  await client.fetchQuery({ queryKey: key, queryFn: () => readNotifications(20, null, undefined, 'system'), retry: false }).catch(() => {})
  const html = render(client, <NotificationList viewer={5} category="system" />)
  expect(html).toContain('Try again')
  expect(html).not.toContain('href="/movie-nights')
})

it('escapes an event title as text', () => {
  const item = { ...entry, movie_night: { ...entry.movie_night, title: '<img src=x onerror=bad()>' } }
  const html = render(cache(), <NotificationRow item={item} busy={false} read={() => {}} />)
  expect(html).toContain('&lt;img')
  expect(html).not.toContain('<img src="x"')
})

it('purges only the viewer event and mixed summaries before navigation, retaining other owners/events and notifications', () => {
  const client = cache()
  const event = [...nightKeys.event(5, 12), { kind: 'detail', id: 12 }]
  const other = [...nightKeys.event(5, 13), { kind: 'detail', id: 13 }]
  const owner = [...nightKeys.event(6, 12), { kind: 'detail', id: 12 }]
  for (const key of [event, other, owner, nightKeys.lists(5), nightKeys.inbox(5)]) client.setQueryData(key, { private: true })
  client.setQueryData(notificationKeys.unread(5), { unread_count: 1 })
  const old = requestContext(client, 5, 12)
  const unrelated = requestContext(client, 5, 13)
  expect(prepareMovieNightNotificationNavigation(client, 5, entry, viewer)).toBe('/movie-nights?view=invitations')
  for (const key of [event, nightKeys.lists(5), nightKeys.inbox(5)]) expect(client.getQueryData(key)).toBeUndefined()
  expect(client.getQueryData(other)).toEqual({ private: true })
  expect(client.getQueryData(owner)).toEqual({ private: true })
  expect(client.getQueryData(notificationKeys.unread(5))).toEqual({ unread_count: 1 })
  expect(old.isCurrent()).toBe(false)
  expect(unrelated.isCurrent()).toBe(true)
})

it('rejects a late Movie Night read ignoring cancellation after notification navigation', async () => {
  const client = cache()
  let resolve!: (value: { location: string }) => void
  const late = new Promise<{ location: string }>(done => { resolve = done })
  const pending = guardedRequest(client, 5, 12, () => late, undefined, 'read')
  const rejected = expect(pending).rejects.toThrow()
  prepareMovieNightNotificationNavigation(client, 5, entry, viewer)
  resolve({ location: 'stale private address' })
  await rejected
})

it.each(['account', 'same-account-session', 'capability', 'guest'] as const)('blocks navigation from stale/ineligible %s state', async change => {
  const client = cache()
  if (change === 'account') await storeAuthenticatedUser(client, { ...viewer, id: 6 })
  else if (change === 'same-account-session') { client.setQueryData(authKey, null); await storeAuthenticatedUser(client, { ...viewer }) }
  else if (change === 'guest') client.setQueryData(authKey, null)
  else client.setQueryData(accessKey(5), { role: 'user', account_status: 'active', can_read_notifications: false })
  expect(prepareMovieNightNotificationNavigation(client, 5, entry, viewer)).toBeNull()
})

it.each(['bad', '0', '9223372036854775808'])('refuses invalid notification IDs before navigation: %s', id => {
  expect(movieNightNotificationTarget({ ...entry, id })).toBeNull()
})

it.each([false, true])('reuses confirmed %s bulk read semantics and the captured global boundary for Movie Night rows', async all => {
  const client = cache(), confirmed = vi.fn()
  const get = vi.spyOn(api, 'get').mockResolvedValue({})
  const patch = vi.spyOn(api, 'patch').mockResolvedValue({ status: 204 })
  const mutation = new MutationObserver(client, notificationMutationOptions(client, 5, confirmed))
  const boundary = all ? '9007199254740994' : entry.id
  await mutation.mutate({ id: boundary, all, session: viewer })
  expect(get).toHaveBeenCalledWith('/sanctum/csrf-cookie')
  if (all) expect(patch).toHaveBeenCalledWith('/api/v1/me/notifications/read-all', { through_id: boundary })
  else expect(patch).toHaveBeenCalledWith(`/api/v1/me/notifications/${entry.id}/read`)
  expect(confirmed).toHaveBeenCalledWith(all)
})

it('renders read/busy states without enabling duplicate read operations', () => {
  const client = cache()
  expect(render(client, <NotificationRow item={{ ...entry, read_at: entry.created_at }} busy={false} read={() => {}} />)).not.toContain('Mark read</button>')
  expect(render(client, <NotificationRow item={entry} busy read={() => {}} />)).toContain('disabled=""')
})

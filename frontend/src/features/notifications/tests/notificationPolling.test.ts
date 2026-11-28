import { afterEach, expect, it, vi } from 'vitest'

// QueryObserver deliberately disables interval timers in a server environment.
// This timer-only harness models browser query scheduling, without DOM/browser automation.
vi.hoisted(() => { vi.stubGlobal('window', { addEventListener() {}, removeEventListener() {} }) })
import { focusManager, onlineManager, QueryClient, QueryObserver } from '@tanstack/react-query'
import { api } from '../../../lib/api/client'
import { authKey, storeAuthenticatedUser } from '../../auth/hooks/useAuth'
import { accessKey } from '../../auth/hooks/useAccess'
import { notificationCanRefetch, notificationListOptions, unreadOptions } from '../hooks/useNotifications'
import { notificationKeys } from '../hooks/notificationCache'

const viewer = { id: 5, username: 'viewer', email: 'fixture@example.test', avatar_url: null, email_verified_at: '2026-01-01' }
const access = { role: 'user', account_status: 'active', can_read_notifications: true }
const clients: QueryClient[] = []
const stops: (() => void)[] = []
function cache() {
  const client = new QueryClient(); clients.push(client); client.mount()
  client.setQueryData(authKey, viewer); client.setQueryData(accessKey(5), access)
  focusManager.setFocused(true); onlineManager.setOnline(true)
  return client
}
afterEach(() => { stops.splice(0).forEach(stop => stop()); clients.splice(0).forEach(client => { client.unmount(); client.clear() }); focusManager.setFocused(undefined); onlineManager.setOnline(true); vi.useRealTimers(); vi.restoreAllMocks() })

it('polls the shared count every thirty seconds without fetching notification content', async () => {
  vi.useFakeTimers()
  const client = cache(), get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { unread_count: 2, read_through_id: '145' } } })
  const observer = new QueryObserver(client, unreadOptions(client, 5, true)); stops.push(observer.subscribe(() => {}))
  await vi.advanceTimersByTimeAsync(0); expect(get).toHaveBeenCalledTimes(1)
  await vi.advanceTimersByTimeAsync(29_999); expect(get).toHaveBeenCalledTimes(1)
  await vi.advanceTimersByTimeAsync(1); expect(get).toHaveBeenCalledTimes(2)
  expect(get.mock.calls.every(call => call[0] === '/api/v1/me/notifications/unread-count')).toBe(true)
  expect(notificationListOptions(client, 5, 20, null)).not.toHaveProperty('refetchInterval')
})
it('pauses the count observer while hidden, matching the layout visibility gate', async () => {
  vi.useFakeTimers()
  const client = cache(), get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { unread_count: 0, read_through_id: null } } })
  const options = unreadOptions(client, 5, true)
  const observer = new QueryObserver(client, options); stops.push(observer.subscribe(() => {}))
  await vi.advanceTimersByTimeAsync(0)
  observer.setOptions({ ...options, enabled: false }); focusManager.setFocused(false)
  await vi.advanceTimersByTimeAsync(90_000); expect(get).toHaveBeenCalledTimes(1)
  observer.setOptions({ ...options, enabled: true }); focusManager.setFocused(true)
  await vi.advanceTimersByTimeAsync(0); expect(get).toHaveBeenCalledTimes(2)
})
it('does not poll offline and refreshes on reconnection', async () => {
  vi.useFakeTimers()
  const client = cache(), get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { unread_count: 0, read_through_id: null } } })
  const observer = new QueryObserver(client, unreadOptions(client, 5, true)); stops.push(observer.subscribe(() => {}))
  await vi.advanceTimersByTimeAsync(0)
  onlineManager.setOnline(false); await vi.advanceTimersByTimeAsync(60_000); expect(get).toHaveBeenCalledTimes(1)
  onlineManager.setOnline(true); await vi.advanceTimersByTimeAsync(0); expect(get).toHaveBeenCalledTimes(2)
})
it('refreshes on focus without creating an additional polling observer', async () => {
  vi.useFakeTimers()
  const client = cache(), get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { unread_count: 0, read_through_id: null } } })
  const observer = new QueryObserver(client, unreadOptions(client, 5, true)); stops.push(observer.subscribe(() => {}))
  await vi.advanceTimersByTimeAsync(0)
  focusManager.setFocused(false); focusManager.setFocused(true); await vi.advanceTimersByTimeAsync(0)
  expect(get).toHaveBeenCalledTimes(2)
  expect(client.getQueryCache().find({ queryKey: notificationKeys.unread(5) })?.getObserversCount()).toBe(1)
})
it('backs off automatic polling and focus refresh for Retry-After', async () => {
  vi.useFakeTimers()
  const client = cache(), get = vi.spyOn(api, 'get').mockRejectedValue({ isAxiosError: true, response: { status: 429, headers: { 'retry-after': '120' } } })
  const observer = new QueryObserver(client, unreadOptions(client, 5, true)); stops.push(observer.subscribe(() => {}))
  await vi.advanceTimersByTimeAsync(0)
  focusManager.setFocused(false); focusManager.setFocused(true); await vi.advanceTimersByTimeAsync(90_000)
  expect(get).toHaveBeenCalledTimes(1)
  get.mockResolvedValue({ data: { data: { unread_count: 1, read_through_id: '146' } } })
  await vi.advanceTimersByTimeAsync(30_000); expect(get).toHaveBeenCalledTimes(2)
})
it('stops automatic refetching after access denial until server capability is re-established', async () => {
  vi.useFakeTimers()
  const client = cache(), get = vi.spyOn(api, 'get').mockRejectedValue({ isAxiosError: true, response: { status: 403 } })
  const observer = new QueryObserver(client, unreadOptions(client, 5, true)); stops.push(observer.subscribe(() => {}))
  await vi.advanceTimersByTimeAsync(0)
  expect(client.getQueryData(accessKey(5))).toMatchObject({ can_read_notifications: false })
  await vi.advanceTimersByTimeAsync(90_000); expect(get).toHaveBeenCalledTimes(1)
  expect(notificationCanRefetch({ state: { error: { isAxiosError: true, response: { status: 403 } }, errorUpdatedAt: Date.now() } })).toBe(false)
  client.setQueryData(accessKey(5), access)
  get.mockResolvedValue({ data: { data: { unread_count: 1, read_through_id: '146' } } })
  const refreshed = new QueryObserver(client, unreadOptions(client, 5, true)); stops.push(refreshed.subscribe(() => {}))
  await vi.advanceTimersByTimeAsync(0); expect(get).toHaveBeenCalledTimes(2)
})
it('does not issue unauthorized requests for missing capability or replacement-account observers', async () => {
  vi.useFakeTimers()
  const client = cache(), get = vi.spyOn(api, 'get')
  client.setQueryData(accessKey(5), { ...access, can_read_notifications: false })
  await expect(client.fetchQuery(unreadOptions(client, 5, true))).rejects.toThrow('access changed')
  await storeAuthenticatedUser(client, { ...viewer, id: 6 })
  await expect(client.fetchQuery(unreadOptions(client, 5, true))).rejects.toThrow('access changed')
  expect(get).not.toHaveBeenCalled()
})

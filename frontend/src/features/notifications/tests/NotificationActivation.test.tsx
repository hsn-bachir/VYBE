import { MutationObserver, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { ComponentProps, MouseEvent } from 'react'
import { renderToStaticMarkup } from 'react-dom/server'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import { authKey, storeAuthenticatedUser } from '../../auth/hooks/useAuth'
import { accessKey } from '../../auth/hooks/useAccess'
import { NotificationRow } from '../components/NotificationList'
import { notificationKeys } from '../hooks/notificationCache'
import { notificationMutationOptions, submitNotificationRead } from '../hooks/useNotifications'
import type { MovieNightNotification, NotificationPage } from '../types/notification.types'

const links = vi.hoisted(() => ({ capture: vi.fn(), go: vi.fn() }))
vi.mock('react-router-dom', async importOriginal => {
  const router = await importOriginal<typeof import('react-router-dom')>()
  return { ...router, useNavigate: () => links.go, Link: (props: ComponentProps<typeof router.Link>) => {
    links.capture(props)
    return <router.Link {...props} />
  } }
})

const viewer = { id: 5, username: 'viewer', email: 'fixture@example.test', avatar_url: null, email_verified_at: '2026-01-01' }
const access = { role: 'user', account_status: 'active', can_read_notifications: true }
const entry: MovieNightNotification = { id: '17', kind: 'movie_night_invitation', created_at: '2026-12-02T10:00:00.000000Z', read_at: null,
  movie_night: { id: 12, title: 'Friday cinema', starts_at: '2026-12-04T18:00:00.000000Z', timezone: 'Asia/Beirut', status: 'scheduled', can_view_details: true } }
const page: NotificationPage = { data: [entry], meta: { per_page: 20, next_before_id: null, read_through_id: entry.id } }
const unread = { unread_count: 1, read_through_id: entry.id }
const activations = ['ordinary', 'Ctrl', 'Cmd'] as const
const clients: QueryClient[] = []

function row(item = entry) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: Infinity } } }); clients.push(client)
  client.setQueryData(authKey, viewer); client.setQueryData(accessKey(5), access)
  client.setQueryData(notificationKeys.list(5, 20, null), page); client.setQueryData(notificationKeys.unread(5), unread)
  const confirmed = vi.fn(), close = vi.fn()
  const mutation = new MutationObserver(client, notificationMutationOptions(client, 5, confirmed))
  let pending: Promise<unknown> | undefined
  const read = (id: string) => submitNotificationRead(client, 5, id, false, operation => {
    pending = mutation.mutate(operation)
    void pending.catch(() => {})
  })
  const html = renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter initialEntries={['/notifications']}>
    <NotificationRow item={item} viewer={5} busy={false} read={read} navigate={close} />
  </MemoryRouter></QueryClientProvider>)
  const onClick = (links.capture.mock.calls.at(-1)![0] as ComponentProps<typeof import('react-router-dom').Link>).onClick!
  return { client, confirmed, close, mutation, html,
    activate(mode: typeof activations[number]) {
      const preventDefault = vi.fn()
      onClick({ button: 0, ctrlKey: mode === 'Ctrl', metaKey: mode === 'Cmd', shiftKey: false, altKey: false, preventDefault } as unknown as MouseEvent<HTMLAnchorElement>)
      expect(preventDefault).toHaveBeenCalledTimes(mode === 'ordinary' ? 1 : 0)
      if (mode === 'ordinary') { expect(links.go).toHaveBeenCalledExactlyOnceWith(item.movie_night.can_view_details ? '/movie-nights/12' : '/movie-nights?view=invitations'); expect(close).toHaveBeenCalledOnce() }
      else { expect(links.go).not.toHaveBeenCalled(); expect(close).not.toHaveBeenCalled() }
    },
    completed() { if (!pending) throw new Error('No read was submitted'); return pending },
  }
}

afterEach(() => { vi.restoreAllMocks(); links.capture.mockClear(); links.go.mockClear(); clients.splice(0).forEach(client => client.clear()) })

it.each(activations.flatMap(mode => [true, false].map(allowed => ({ mode, allowed }))))('$mode click reads an unread notification and preserves its authorized destination ($allowed)', async ({ mode, allowed }) => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({})
  let finish!: (value: { status: number }) => void
  const patch = vi.spyOn(api, 'patch').mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
  const h = row({ ...entry, movie_night: { ...entry.movie_night, can_view_details: allowed } })
  expect(h.html).toContain(`href="${allowed ? '/movie-nights/12' : '/movie-nights?view=invitations'}"`)
  h.activate(mode)
  await vi.waitFor(() => expect(patch).toHaveBeenCalledExactlyOnceWith('/api/v1/me/notifications/17/read'))
  expect(get).toHaveBeenCalledExactlyOnceWith('/sanctum/csrf-cookie')
  expect(h.confirmed).not.toHaveBeenCalled()
  expect(h.client.getQueryData(notificationKeys.list(5, 20, null))).toEqual(page)
  expect(h.client.getQueryData(notificationKeys.unread(5))).toEqual(unread)
  finish({ status: 204 }); await h.completed()
  expect(h.confirmed).toHaveBeenCalledExactlyOnceWith(false)
  expect(entry.read_at).toBeNull()
})

it.each(activations)('%s click on an already-read notification navigates without a write', async mode => {
  const get = vi.spyOn(api, 'get'), patch = vi.spyOn(api, 'patch')
  const h = row({ ...entry, read_at: entry.created_at })
  h.activate(mode)
  await Promise.resolve()
  expect(get).not.toHaveBeenCalled(); expect(patch).not.toHaveBeenCalled(); expect(h.confirmed).not.toHaveBeenCalled()
})

it.each(activations)('%s click preserves navigation and unread state when the read fails', async mode => {
  vi.spyOn(api, 'get').mockResolvedValue({})
  const patch = vi.spyOn(api, 'patch').mockRejectedValue({ isAxiosError: true, response: { status: 500 } })
  const h = row(); h.activate(mode)
  await expect(h.completed()).rejects.toBeTruthy()
  expect(patch).toHaveBeenCalledExactlyOnceWith('/api/v1/me/notifications/17/read')
  expect(h.confirmed).not.toHaveBeenCalled(); expect(h.mutation.getCurrentResult().status).toBe('error')
  expect(h.client.getQueryData(notificationKeys.list(5, 20, null))).toEqual(page)
  expect(h.client.getQueryData(notificationKeys.unread(5))).toEqual(unread)
})

it.each(activations.flatMap(mode => ['account', 'session'].map(change => ({ mode, change }))))('$mode click cannot confirm a late read after an $change change', async ({ mode, change }) => {
  vi.spyOn(api, 'get').mockResolvedValue({})
  let finish!: (value: { status: number }) => void
  const patch = vi.spyOn(api, 'patch').mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
  const h = row(); h.activate(mode)
  await vi.waitFor(() => expect(patch).toHaveBeenCalledExactlyOnceWith('/api/v1/me/notifications/17/read'))
  h.client.setQueryData(authKey, null)
  const replacement = { ...viewer, id: change === 'account' ? 6 : 5 }
  await storeAuthenticatedUser(h.client, replacement)
  h.client.setQueryData(accessKey(replacement.id), access)
  const currentUnread = { unread_count: 9, read_through_id: '99' }
  h.client.setQueryData(notificationKeys.unread(replacement.id), currentUnread)
  finish({ status: 204 })
  await expect(h.completed()).rejects.toThrow('account changed')
  expect(h.confirmed).not.toHaveBeenCalled()
  expect(h.client.getQueryData(notificationKeys.unread(replacement.id))).toEqual(currentUnread)
})

it.each(activations)('%s click cannot submit a read from a replaced account', async mode => {
  const get = vi.spyOn(api, 'get'), patch = vi.spyOn(api, 'patch')
  const h = row()
  await storeAuthenticatedUser(h.client, { ...viewer, id: 6 })
  const preventDefault = vi.fn()
  const onClick = (links.capture.mock.calls.at(-1)![0] as ComponentProps<typeof import('react-router-dom').Link>).onClick!
  onClick({ button: 0, ctrlKey: mode === 'Ctrl', metaKey: mode === 'Cmd', shiftKey: false, altKey: false, preventDefault } as unknown as MouseEvent<HTMLAnchorElement>)
  await Promise.resolve()
  expect(preventDefault).toHaveBeenCalledTimes(mode === 'ordinary' ? 1 : 0)
  expect(get).not.toHaveBeenCalled(); expect(patch).not.toHaveBeenCalled(); expect(links.go).not.toHaveBeenCalled(); expect(h.close).not.toHaveBeenCalled()
})

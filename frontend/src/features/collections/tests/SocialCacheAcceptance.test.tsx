import { QueryClient, QueryClientProvider, QueryObserver } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { afterEach, expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import { authKey } from '../../auth/hooks/useAuth'
import { useAdminUserChange } from '../../admin/hooks/useAdminUsers'
import { publicProfileKey } from '../../profile/hooks/profileKeys'
import { publicCollectionKeys, refreshPublicCreator } from '../hooks/usePublicCollections'

const clients: QueryClient[] = []
afterEach(() => { vi.restoreAllMocks(); clients.splice(0).forEach(client => client.clear()) })

it.each(['status', 'email'] as const)('revokes public discovery/profile/detail/movie caches after confirmed admin %s changes', async kind => {
  const client = new QueryClient({ defaultOptions: { queries: { gcTime: Infinity, retry: false } } }); clients.push(client)
  client.setQueryData(authKey, { id: 1, email_verified_at: '2026-01-01' })
  const capture = vi.fn<(mutation: ReturnType<typeof useAdminUserChange>) => void>()
  function Hook() { capture(useAdminUserChange(1)); return null }
  renderToStaticMarkup(<QueryClientProvider client={client}><Hook /></QueryClientProvider>)
  const creator = { id: 7, username: 'target', avatar_url: null }
  const collection = { id: 9, name: 'Shared', description: null, movie_count: 1, creator }
  const discovery = publicCollectionKeys.discovery(1, 20)
  const keys = [discovery, [...publicCollectionKeys.author(7), 1], publicCollectionKeys.detail(9), publicCollectionKeys.movies(9, 1), publicProfileKey(7)]
  client.setQueryData(discovery, { data: [collection], meta: {} })
  client.setQueryData(publicCollectionKeys.detail(9), collection)
  for (const key of keys.slice(1)) if (!client.getQueryData(key)) client.setQueryData(key, { existing: true })
  const unrelated = publicCollectionKeys.detail(10); client.setQueryData(unrelated, { ...collection, id: 10, creator: { ...creator, id: 8 } })
  client.setQueryData(['movies', 'detail', '550'], 'unrelated movie')
  let finish!: (value: unknown) => void
  let signal: AbortSignal | undefined
  const pending = client.fetchQuery({ queryKey: discovery, queryFn: context => { signal = context.signal; return new Promise(resolve => { finish = resolve }) }, staleTime: 0 }).catch(() => {})
  vi.spyOn(api, 'get').mockResolvedValue({})
  vi.spyOn(api, kind === 'status' ? 'put' : 'patch').mockResolvedValue({ data: { data: { ...creator, account_status: 'banned' } } })
  await capture.mock.lastCall![0].mutateAsync(kind === 'status' ? { kind, id: 7, values: { account_status: 'banned', reason: 'Fixture' } } : { kind: 'edit', id: 7, values: { email: 'changed@example.test' } })
  expect(signal?.aborted).toBe(true)
  finish({ data: [collection], meta: {} }); await pending
  for (const key of keys) expect(client.getQueryData(key)).toBeUndefined()
  expect(client.getQueryData(unrelated)).toEqual({ ...collection, id: 10, creator: { ...creator, id: 8 } })
  expect(client.getQueryData(['movies', 'detail', '550'])).toBe('unrelated movie')
})

it('refreshes empty discovery and cancels unresolved detail/movie reads when eligibility is restored', async () => {
  const client = new QueryClient(); clients.push(client)
  const discovery = publicCollectionKeys.discovery(2, 20), detail = publicCollectionKeys.detail(9), movies = publicCollectionKeys.movies(9, 1)
  client.setQueryData(discovery, { data: [], meta: {} })
  const signals: AbortSignal[] = []
  const finish: ((value: unknown) => void)[] = []
  const pending = [detail, movies].map(queryKey => client.fetchQuery({ queryKey, queryFn: ({ signal }) => { signals.push(signal); return new Promise(resolve => { finish.push(resolve) }) } }).catch(() => {}))
  await refreshPublicCreator(client, 7, () => true, true)
  expect(signals.every(signal => signal.aborted)).toBe(true)
  finish.forEach(resolve => resolve({ old: true })); await Promise.all(pending)
  for (const key of [discovery, detail, movies]) expect(client.getQueryData(key)).toBeUndefined()
})

it('preserves a confirmed admin write when active public cache refreshes fail', async () => {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } }); clients.push(client)
  client.setQueryData(authKey, { id: 1, email_verified_at: '2026-01-01' })
  const key = publicCollectionKeys.discovery(1, 20)
  client.setQueryData(key, { data: [], meta: {} })
  const observer = new QueryObserver(client, { queryKey: key, queryFn: () => Promise.reject(new Error('Unavailable')), staleTime: Infinity })
  const stop = observer.subscribe(() => {})
  const capture = vi.fn<(mutation: ReturnType<typeof useAdminUserChange>) => void>()
  function Hook() { capture(useAdminUserChange(1)); return null }
  renderToStaticMarkup(<QueryClientProvider client={client}><Hook /></QueryClientProvider>)
  vi.spyOn(api, 'get').mockResolvedValue({})
  vi.spyOn(api, 'put').mockResolvedValue({ data: { data: { id: 7, username: 'target', account_status: 'active' } } })
  const mutation = capture.mock.lastCall![0]
  await expect(mutation.mutateAsync({ kind: 'status', id: 7, values: { account_status: 'active' } })).resolves.toBeTruthy()
  await vi.waitFor(() => expect(observer.getCurrentResult().isError).toBe(true))
  expect(client.getQueryData(key)).toBeUndefined(); stop()
})

it('ignores obsolete account callbacks before canceling new account requests', async () => {
  const client = new QueryClient(); clients.push(client)
  const cancel = vi.spyOn(client, 'cancelQueries')
  expect(await refreshPublicCreator(client, 7, () => false, true)).toBe(false)
  expect(cancel).not.toHaveBeenCalled()
})

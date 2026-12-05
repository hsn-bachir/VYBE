import { QueryClient, QueryClientProvider, QueryObserver } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { createRoutesFromChildren, MemoryRouter, type RouteObject } from 'react-router-dom'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import App from '../../../App'
import { MovieNavigation } from '../../../components/navigation/MovieNavigation'
import { api } from '../../../lib/api/client'
import { PublicOrVerified, RequireAuth } from '../../auth/guards/AuthGuards'
import { accessKey } from '../../auth/hooks/useAccess'
import { authKey, isPrivateSessionQuery, storeAuthenticatedUser } from '../../auth/hooks/useAuth'
import { synchronizeProfile } from '../../profile/hooks/useProfile'
import { discoverPublicCollections, publicPerPage } from '../api/publicCollectionsApi'
import { CollectionForm } from '../components/CollectionForm'
import { collectionKeys, synchronizeCollections } from '../hooks/useCollections'
import { publicCollectionDiscoveryOptions, publicCollectionKeys } from '../hooks/usePublicCollections'
import PublicCollectionsDiscoveryPage from '../pages/PublicCollectionsDiscoveryPage'
import type { CollectionOperation } from '../types/collection.types'
import type { PublicCollection, PublicCollectionsResponse } from '../types/publicCollection.types'

const creator = { id: 7, username: 'film_fan', avatar_url: null }
const user = { ...creator, email: 'private@example.test', email_verified_at: '2026-11-01T00:00:00Z' }
const collection: PublicCollection = { id: 4, name: 'Weekend', description: 'Thoughtful films', movie_count: 2, creator, preview_movies: [{ tmdb_id: 550, title: 'Fixture', poster_path: null }] }
const response = (data: PublicCollection[] = [collection], page = 1): PublicCollectionsResponse => ({ data,
  meta: { page, per_page: 20, total_pages: 2, total_results: 21, preview_metadata_unavailable: false } })
const failure = (status: number) => ({ isAxiosError: true, response: { status, data: { message: 'Internal diagnostic' } } })
const clients: QueryClient[] = []
function cache(authenticated = false) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity, gcTime: Infinity } } })
  client.setQueryData(authKey, authenticated ? user : null)
  client.setQueryData(accessKey(7), { role: 'user', account_status: 'active' })
  clients.push(client)
  return client
}
function render(client: QueryClient, path = '/collections', node: React.ReactNode = <PublicCollectionsDiscoveryPage />) {
  return renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter initialEntries={[path]}>{node}</MemoryRouter></QueryClientProvider>)
}
beforeEach(() => vi.restoreAllMocks())
afterEach(() => clients.splice(0).forEach(client => client.clear()))

it('uses the public Core GET, bounded parameters, exact response and cancellation', async () => {
  const payload = response()
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: payload })
  const signal = new AbortController().signal
  expect(await discoverPublicCollections(2, 20, signal)).toEqual(payload)
  expect(get).toHaveBeenCalledExactlyOnceWith('/api/v1/collections', { params: { page: 2, per_page: 20 }, signal })
  for (const value of ['0', '01', '51', 'bad', '1\n']) expect(publicPerPage(value)).toBeNull()
  expect(publicPerPage(null)).toBe(20)
  expect(publicPerPage('50')).toBe(50)
  await expect(discoverPublicCollections(0, 20)).rejects.toThrow('Invalid discovery page')
  await expect(discoverPublicCollections(1, 51)).rejects.toThrow('Invalid discovery page')
  expect(get).toHaveBeenCalledTimes(1)
})

it('separates discovery pages and sizes from owner, author and detail keys without persisted stale data', () => {
  const options = publicCollectionDiscoveryOptions(1, 20)
  expect(options.queryKey).toEqual(['public-collections', 'discovery', 1, 20])
  const keys = [options.queryKey, publicCollectionDiscoveryOptions(2, 20).queryKey, publicCollectionDiscoveryOptions(1, 50).queryKey,
    collectionKeys.lists(7), publicCollectionKeys.author(7), publicCollectionKeys.detail(4)]
  expect(new Set(keys.map(key => JSON.stringify(key))).size).toBe(keys.length)
  expect(options).toMatchObject({ staleTime: 0, gcTime: 0, retry: false, retryOnMount: false, refetchOnMount: 'always', refetchOnWindowFocus: true })
  expect(isPrivateSessionQuery({ queryKey: options.queryKey })).toBe(true)
  expect(publicCollectionDiscoveryOptions(0).enabled).toBe(false)
})

it.each([false, true])('renders discovery and separate keyboard-accessible creator/card links for authenticated=%s', authenticated => {
  const client = cache(authenticated)
  client.setQueryData(publicCollectionDiscoveryOptions(1).queryKey, response())
  const html = render(client)
  expect(html).toContain('Weekend')
  expect(html).toContain('Thoughtful films')
  expect(html).toContain('2 movies')
  expect(html).toContain('aria-label="View @film_fan’s public profile"')
  const collectionLink = html.indexOf('href="/collections/4"')
  const firstClose = html.indexOf('</a>', collectionLink)
  const creatorLink = html.indexOf('href="/users/7"')
  expect(collectionLink).toBeGreaterThan(0)
  expect(creatorLink).toBeGreaterThan(firstClose)
  expect(html).toContain('tabindex="-1"')
  expect(html).toContain('href="/collections?page=2"')
  expect(html).not.toMatch(/private@example|Edit collection|Delete collection/)
})

it('shows loading, empty, out-of-range and metadata-unavailable states', () => {
  const client = cache()
  expect(render(client)).toContain('Loading public collections')
  client.setQueryData(publicCollectionDiscoveryOptions(1).queryKey, { ...response([]), meta: { ...response().meta, total_results: 0, total_pages: 0 } })
  expect(render(client)).toContain('No public collections yet')
  client.setQueryData(publicCollectionDiscoveryOptions(2).queryKey, response([], 2))
  expect(render(client, '/collections?page=2')).toContain('Go to the first page')
  client.setQueryData(publicCollectionDiscoveryOptions(1).queryKey, { ...response(), meta: { ...response().meta, preview_metadata_unavailable: true } })
  const unavailable = render(client)
  expect(unavailable).toContain('Poster information is temporarily unavailable')
  expect(unavailable).toContain('Weekend')
})

it.each(['page=0', 'page=10001', 'per_page=51', 'per_page=01', 'search=private', 'page=1&page=2'])('shows invalid URL state instead of cached results: %s', query => {
  const client = cache()
  client.setQueryData(publicCollectionDiscoveryOptions(1).queryKey, response())
  const html = render(client, '/collections?'+query)
  expect(html).toContain('Invalid discovery page')
  expect(html).not.toContain('Weekend')
})

it('preserves per-page URL state across pagination', () => {
  const client = cache()
  client.setQueryData(publicCollectionDiscoveryOptions(2, 50).queryKey, { ...response([], 2), meta: { ...response().meta, page: 2, per_page: 50, total_pages: 3 } })
  const html = render(client, '/collections?page=2&per_page=50')
  expect(html).toContain('href="/collections?page=3&amp;per_page=50"')
})

it('does not retry rate limits or show retained collections after an error', async () => {
  const client = cache()
  const get = vi.spyOn(api, 'get').mockRejectedValue(failure(429))
  const observer = new QueryObserver(client, publicCollectionDiscoveryOptions(1))
  const unsubscribe = observer.subscribe(() => {})
  try {
    await vi.waitFor(() => expect(observer.getCurrentResult().isError).toBe(true))
    expect(get).toHaveBeenCalledTimes(1)
    const html = render(client)
    expect(html).toContain('Please wait a minute')
    expect(html).not.toContain('Try again')
    client.setQueryData(publicCollectionDiscoveryOptions(1).queryKey, response())
    client.getQueryCache().find({ queryKey: publicCollectionDiscoveryOptions(1).queryKey })!.setState({ status: 'error', error: failure(500) as unknown as Error })
    const failed = render(client)
    expect(failed).toContain('Try again')
    expect(failed).not.toContain('Weekend')
    expect(failed).not.toContain('Internal diagnostic')
  } finally { unsubscribe() }
})

it('shows the approved publishing explanation without changing the private default', () => {
  const client = cache(true)
  const form = (publicValue: boolean) => render(client, '/collections', <CollectionForm owner={7} collection={publicValue ? { ...collection, visibility: 'public', created_at: null, updated_at: null } : undefined} onSaved={() => {}} onCancel={() => {}} />)
  expect(form(false)).toContain('value="private" selected=""')
  expect(form(true)).toContain('Anyone can discover and view this collection through VYBE&#x27;s public Collections page and your public profile, including visitors who are signed out.')
})

const operations: CollectionOperation[] = [
  { action: 'create', values: { name: 'New', description: null, visibility: 'public' } },
  { action: 'edit', id: 4, values: { visibility: 'private' } },
  { action: 'edit', id: 4, values: { name: 'Updated' } },
  { action: 'membership', id: 4, tmdbId: 550, add: true },
  { action: 'membership', id: 4, tmdbId: 550, add: false },
  { action: 'delete', id: 4 },
]
it.each(operations)('clears all discovery pages after confirmed $action without invalidating movie metadata', async operation => {
  const client = cache(true)
  client.setQueryData(publicCollectionDiscoveryOptions(1).queryKey, response())
  client.setQueryData(publicCollectionDiscoveryOptions(2).queryKey, response([], 2))
  client.setQueryData(['movies', 'detail', 550], 'untouched')
  await synchronizeCollections(client, 7, operation, null)
  expect(client.getQueryData(publicCollectionDiscoveryOptions(1).queryKey)).toBeUndefined()
  expect(client.getQueryData(publicCollectionDiscoveryOptions(2).queryKey)).toBeUndefined()
  expect(client.getQueryState(['movies', 'detail', 550])?.isInvalidated).toBe(false)
})

it('refreshes matching creator projections while retaining other creators and rejects old-account writes', async () => {
  const client = cache(true)
  client.setQueryData(publicCollectionDiscoveryOptions(1).queryKey, response())
  client.setQueryData(publicCollectionDiscoveryOptions(2).queryKey, response([{ ...collection, creator: { ...creator, id: 8 } }], 2))
  await synchronizeProfile(client, 7, { user: { ...user, username: 'updated' }, bio: null, member_since: null, statistics: { watched_count: 0, watchlist_count: 0, review_count: 0 } })
  expect(client.getQueryState(publicCollectionDiscoveryOptions(1).queryKey)?.isInvalidated).toBe(true)
  expect(client.getQueryState(publicCollectionDiscoveryOptions(2).queryKey)?.isInvalidated).toBe(false)
  await storeAuthenticatedUser(client, { ...user, id: 8 })
  expect(client.getQueryData(publicCollectionDiscoveryOptions(1).queryKey)).toBeUndefined()
  expect(await synchronizeCollections(client, 7, { action: 'delete', id: 4 }, null)).toBe(false)
})

it('cancels old discovery responses and resets active observers after withdrawal', async () => {
  const client = cache(true)
  let finish!: (value: unknown) => void
  let signal: AbortSignal | undefined
  const empty = { ...response([]), meta: { ...response().meta, total_results: 0, total_pages: 0 } }
  vi.spyOn(api, 'get').mockImplementationOnce((_url, config) => { signal = config?.signal as AbortSignal; return new Promise(resolve => { finish = resolve }) }).mockResolvedValue({ data: empty })
  client.setQueryData(publicCollectionDiscoveryOptions(1).queryKey, response())
  const observer = new QueryObserver(client, publicCollectionDiscoveryOptions(1))
  const unsubscribe = observer.subscribe(() => {})
  try {
    await synchronizeCollections(client, 7, { action: 'edit', id: 4, values: { visibility: 'private' } }, null)
    expect(signal?.aborted).toBe(true)
    await vi.waitFor(() => expect(observer.getCurrentResult().data?.data).toEqual([]))
    finish({ data: response() })
    await new Promise(resolve => setTimeout(resolve, 0))
    expect(observer.getCurrentResult().data?.data).toEqual([])
  } finally { unsubscribe() }
})

it('registers public discovery outside RequireAuth and exposes navigation to guests and members', () => {
  const find = (routes: RouteObject[], parents: unknown[] = []): unknown[] | undefined => {
    for (const route of routes) {
      const chain = [...parents, (route.element as { type?: unknown })?.type]
      if (route.path === '/collections') return chain
      const nested = route.children && find(route.children, chain)
      if (nested) return nested
    }
  }
  const guards = find(createRoutesFromChildren(App().props.children))
  expect(guards).toContain(PublicOrVerified)
  expect(guards).not.toContain(RequireAuth)
  for (const authenticated of [false, true]) {
    for (const path of ['/community/collections', '/collections', '/collections/4']) {
      const html = render(cache(authenticated), path, <MovieNavigation showLibrary={authenticated} />)
      const link = html.match(/<a[^>]*href="\/community"[^>]*>/)?.[0]
      expect(link).toContain('aria-current="page"')
      expect(html).toContain('Community')
    }
  }
})

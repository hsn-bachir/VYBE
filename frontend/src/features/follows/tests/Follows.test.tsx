import { MutationObserver, QueryClient, QueryClientProvider, QueryObserver } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { createRoutesFromChildren, MemoryRouter, Route, Routes, type RouteObject } from 'react-router-dom'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import App from '../../../App'
import { api } from '../../../lib/api/client'
import { PublicOrVerified, RequireAuth } from '../../auth/guards/AuthGuards'
import { authKey, isPrivateSessionQuery, storeAuthenticatedUser, useLogout } from '../../auth/hooks/useAuth'
import { useAdminUserChange, adminKeys } from '../../admin/hooks/useAdminUsers'
import type { AdminUser } from '../../admin/api/adminUsersApi'
import { synchronizeProfile } from '../../profile/hooks/useProfile'
import { publicProfileOptions } from '../../profile/hooks/usePublicProfile'
import PublicProfilePage from '../../profile/pages/PublicProfilePage'
import { changeFollow, readFollowCounts, readFollowPage, readFollowRelationship } from '../api/followsApi'
import { PublicProfileSocial } from '../components/PublicProfileSocial'
import { followCountsOptions, followIdentityFilter, followKeys, followListOptions, followMutationOptions, followRelationshipOptions, refreshFollowEligibility, submitFollow, synchronizeFollows, useFollowMutation } from '../hooks/useFollows'
import FollowListPage from '../pages/FollowListPage'
import type { FollowPage, FollowRelationship } from '../types/follow.types'

const user = { id: 5, username: 'viewer', email: 'private@example.test', email_verified_at: '2026-01-01', avatar_url: null }
const member = { id: 7, username: 'film_fan', avatar_url: null }
const counts = { followers_count: 12, following_count: 3 }
const relation = (following = false, allowed = true): FollowRelationship => ({ target_id: 7, is_following: following, can_follow: !following && allowed, can_unfollow: following && allowed })
const page = (members = [member], current = 1, perPage = 20): FollowPage => ({ data: members, meta: { page: current, per_page: perPage, total_results: 21, total_pages: 2 } })
const failure = (status: number) => ({ isAxiosError: true, response: { status, data: { message: 'Private diagnostic' } } })
const clients: QueryClient[] = []
function cache(authenticated = true) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity, gcTime: Infinity } } })
  client.setQueryData(authKey, authenticated ? user : null)
  clients.push(client)
  return client
}
function render(client: QueryClient, node: React.ReactNode = <PublicProfileSocial id={7} />, path = '/users/7') {
  return renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter initialEntries={[path]}><Routes><Route path="/users/:id/*" element={node} /></Routes></MemoryRouter></QueryClientProvider>)
}
function error(client: QueryClient, key: readonly unknown[], status: number) {
  client.getQueryCache().find({ queryKey: key })!.setState({ status: 'error', error: failure(status) as unknown as Error })
}
function seed(client: QueryClient) {
  client.setQueryData(followKeys.counts(7), counts)
  client.setQueryData(followKeys.relationship(5, 7), relation())
  client.setQueryData(publicProfileOptions(7).queryKey, member)
}
beforeEach(() => vi.restoreAllMocks())
afterEach(() => clients.splice(0).forEach(client => client.clear()))

it('reads exact Core paths with bounded parameters/signals and projects safe DTOs', async () => {
  const signal = new AbortController().signal
  const get = vi.spyOn(api, 'get').mockResolvedValueOnce({ data: { data: { ...counts, email: 'private' } } })
    .mockResolvedValueOnce({ data: { ...page(), data: [{ ...member, email: 'private', bio: 'private' }] } })
    .mockResolvedValueOnce({ data: { data: { ...relation(), email: 'private' } } })
  expect(await readFollowCounts(7, signal)).toEqual(counts)
  expect(await readFollowPage(7, 'followers', 1, 20, signal)).toEqual(page())
  expect(await readFollowRelationship(7, signal)).toEqual(relation())
  expect(get.mock.calls).toEqual([
    ['/api/v1/users/7/follow-counts', { signal }],
    ['/api/v1/users/7/followers', { params: { page: 1, per_page: 20 }, signal }],
    ['/api/v1/me/following/7', { signal }],
  ])
  get.mockResolvedValueOnce({ data: page([], 2, 50) })
  await readFollowPage(7, 'following', 2, 50, signal)
  expect(get).toHaveBeenLastCalledWith('/api/v1/users/7/following', { params: { page: 2, per_page: 50 }, signal })
})

it('rejects invalid links and malformed responses without exposing extra fields', async () => {
  const get = vi.spyOn(api, 'get')
  await expect(readFollowCounts(0)).rejects.toThrow()
  await expect(readFollowPage(7, 'followers', 10001, 20)).rejects.toThrow()
  await expect(readFollowPage(7, 'followers', 1, 51)).rejects.toThrow()
  expect(get).not.toHaveBeenCalled()
  get.mockResolvedValueOnce({ data: { data: { ...counts, followers_count: -1 } } })
  await expect(readFollowCounts(7)).rejects.toThrow()
  get.mockResolvedValueOnce({ data: { data: { ...relation(), target_id: 8 } } })
  await expect(readFollowRelationship(7)).rejects.toThrow()
  get.mockResolvedValueOnce({ data: page([{ ...member, avatar_url: undefined } as unknown as typeof member]) })
  await expect(readFollowPage(7, 'followers', 1, 20)).rejects.toThrow()
})

it('uses body-free CSRF-protected PUT/DELETE and accepts the empty 204 response', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({})
  const put = vi.spyOn(api, 'put').mockResolvedValue({ data: { data: relation(true) } })
  const remove = vi.spyOn(api, 'delete').mockResolvedValue({ status: 204, data: '' })
  expect(await changeFollow(7, true, () => true)).toEqual(relation(true))
  expect(await changeFollow(7, false, () => true)).toBeNull()
  expect(get).toHaveBeenCalledTimes(2)
  expect(get).toHaveBeenCalledWith('/sanctum/csrf-cookie')
  expect(put).toHaveBeenCalledExactlyOnceWith('/api/v1/me/following/7')
  expect(remove).toHaveBeenCalledExactlyOnceWith('/api/v1/me/following/7')
})

it('keeps public keys separate from viewer relationships and preserves public query policies', () => {
  expect(followKeys.counts(7)).toEqual(['public-follows', 'counts', 7])
  expect(followKeys.list(7, 'following', 2, 20)).toEqual(['public-follows', 'following', 7, 2, 20])
  expect(followKeys.relationship(5, 7)).toEqual(['me', 5, 'following', 7])
  expect(followKeys.relationship(8, 7)).not.toEqual(followKeys.relationship(5, 7))
  for (const options of [followCountsOptions(7), followListOptions(7, 'followers', 1), followRelationshipOptions(5, 7)]) {
    expect(options).toMatchObject({ staleTime: 0, gcTime: 0, retry: false, retryOnMount: false, refetchOnMount: 'always', refetchOnWindowFocus: true })
    expect(isPrivateSessionQuery({ queryKey: options.queryKey })).toBe(true)
  }
  expect(followRelationshipOptions(0, 7).enabled).toBe(false)
  expect(followRelationshipOptions(7, 7).enabled).toBe(false)
})

it('shows public counts and a safe sign-in link to guests without a private relationship query', () => {
  const client = cache(false)
  seed(client)
  client.removeQueries({ queryKey: followKeys.relationship(5, 7) })
  const html = render(client)
  expect(html).toContain('12</strong> followers')
  expect(html).toContain('3</strong> following')
  expect(html).toContain('href="/users/7/followers"')
  expect(html).toContain('href="/login"')
  expect(html).toContain('Followers and following are publicly visible')
  expect(client.getQueryCache().getAll().some(query => query.queryKey[0] === 'me')).toBe(false)
})

it('does not show controls or create a private query on the self profile', () => {
  const client = cache()
  client.setQueryData(followKeys.counts(5), counts)
  const html = render(client, <PublicProfileSocial id={5} />, '/users/5')
  expect(html).not.toMatch(/Follow this member|Unfollow this member|Sign in to follow/)
  expect(client.getQueryData(followKeys.relationship(5, 5))).toBeUndefined()
})

it.each([[false, true, 'Follow this member'], [true, true, 'Unfollow this member'], [false, false, 'Following new members is unavailable']])('uses server capabilities following=%s allowed=%s', (following, allowed, label) => {
  const client = cache()
  seed(client)
  client.setQueryData(followKeys.relationship(5, 7), relation(following as boolean, allowed as boolean))
  expect(render(client)).toContain(label as string)
})

it('never substitutes zero counts while loading or hides a retained graph error', () => {
  const client = cache(false)
  const loading = render(client)
  expect(loading).toContain('Loading relationship counts')
  expect(loading).not.toContain('0</strong>')
  client.setQueryData(followKeys.counts(7), counts)
  error(client, followKeys.counts(7), 404)
  const unavailable = render(client)
  expect(unavailable).toContain('Member unavailable')
  expect(unavailable).not.toContain('12</strong>')
})

it('hides retained relationship state after authoritative errors and never retries rate limits automatically', async () => {
  const client = cache()
  seed(client)
  const get = vi.spyOn(api, 'get').mockRejectedValue(failure(429))
  const observer = new QueryObserver(client, followRelationshipOptions(5, 7))
  const unsubscribe = observer.subscribe(() => {})
  try {
    await vi.waitFor(() => expect(observer.getCurrentResult().isError).toBe(true))
    expect(get).toHaveBeenCalledTimes(1)
    const html = render(client)
    expect(html).toContain('Please wait a minute')
    expect(html).not.toContain('Follow this member')
    expect(html).not.toContain('Retry relationship')
    expect(html).not.toContain('Private diagnostic')
  } finally { unsubscribe() }
})

it('renders follower identities, safe back navigation and per-page pagination without per-row actions', () => {
  const client = cache(false)
  seed(client)
  client.setQueryData(followKeys.list(7, 'followers', 2, 50), page([{ id: 8, username: 'long_member_name_'.repeat(3), avatar_url: null }], 2, 50))
  const html = render(client, <FollowListPage />, '/users/7/followers?page=2&per_page=50')
  expect(html).toContain('href="/users/7"')
  expect(html).toContain('href="/users/8"')
  expect(html).toContain('user-avatar')
  expect(html).toContain('href="/users/7/followers?per_page=50"')
  expect(html).toContain('tabindex="-1"')
  expect(html).not.toContain('Follow this member')
})

it.each(['/users/01/followers', '/users/7/followers?page=0', '/users/7/following?page=10001', '/users/7/following?per_page=51', '/users/7/followers?owner=5', '/users/7/followers?page=1&page=2'])('rejects invalid list URLs: %s', path => {
  const client = cache(false)
  seed(client)
  expect(render(client, <FollowListPage />, path)).toContain('Invalid relationship link')
  expect(client.getQueryCache().getAll().some(query => query.queryKey[0] === 'public-follows' && query.queryKey[1] !== 'counts')).toBe(false)
})

it('shows list loading, empty, out-of-range and recoverable errors; parent unavailability hides retained members', () => {
  const client = cache(false)
  seed(client)
  expect(render(client, <FollowListPage />, '/users/7/following')).toContain('Loading members')
  client.setQueryData(followKeys.list(7, 'following', 1, 20), { ...page([]), meta: { ...page().meta, total_results: 0, total_pages: 0 } })
  expect(render(client, <FollowListPage />, '/users/7/following')).toContain('Not following anyone yet')
  client.setQueryData(followKeys.list(7, 'following', 2, 20), page([], 2))
  expect(render(client, <FollowListPage />, '/users/7/following?page=2')).toContain('Go to the first page')
  client.setQueryData(followKeys.list(7, 'following', 1, 20), page())
  error(client, followKeys.list(7, 'following', 1, 20), 500)
  expect(render(client, <FollowListPage />, '/users/7/following')).toContain('Try again')
  error(client, publicProfileOptions(7).queryKey, 404)
  const unavailable = render(client, <FollowListPage />, '/users/7/following')
  expect(unavailable).toContain('Member unavailable')
  expect(unavailable).not.toContain('href="/users/7" aria-label')
  expect(unavailable).not.toContain('@film_fan')
})

it.each([true, false])('confirms follow=%s then resets only affected counts and list pages', async follow => {
  const client = cache()
  const confirmed = vi.fn()
  for (const id of [5, 7, 8]) client.setQueryData(followKeys.counts(id), counts)
  for (const current of [1, 2]) {
    client.setQueryData(followKeys.list(7, 'followers', current, 20), page())
    client.setQueryData(followKeys.list(5, 'following', current, 20), page())
    client.setQueryData(followKeys.list(8, 'followers', current, 20), page())
  }
  client.setQueryData(['movies', 'detail', 550], 'untouched')
  client.setQueryData(['public-collections', 'discovery', 1, 20], 'untouched')
  vi.spyOn(api, 'get').mockResolvedValue({})
  vi.spyOn(api, 'put').mockResolvedValue({ data: { data: relation(true) } })
  vi.spyOn(api, 'delete').mockResolvedValue({ status: 204 })
  const mutation = new MutationObserver(client, followMutationOptions(client, 5, 7, confirmed))
  await mutation.mutate({ follow, session: client.getQueryData(authKey)! })
  expect(confirmed).toHaveBeenCalledExactlyOnceWith(follow)
  expect(client.getQueryData(followKeys.counts(5))).toBeUndefined()
  expect(client.getQueryData(followKeys.counts(7))).toBeUndefined()
  expect(client.getQueryData(followKeys.counts(8))).toEqual(counts)
  for (const current of [1, 2]) {
    expect(client.getQueryData(followKeys.list(7, 'followers', current, 20))).toBeUndefined()
    expect(client.getQueryData(followKeys.list(5, 'following', current, 20))).toBeUndefined()
    expect(client.getQueryData(followKeys.list(8, 'followers', current, 20))).toBeDefined()
  }
  expect(client.getQueryState(['movies', 'detail', 550])?.isInvalidated).toBe(false)
  expect(client.getQueryState(['public-collections', 'discovery', 1, 20])?.isInvalidated).toBe(false)
})

it('preserves confirmed relationship and counts after failed mutation, without success feedback', async () => {
  const client = cache()
  seed(client)
  client.setQueryData(followKeys.relationship(5, 7), relation(true))
  vi.spyOn(api, 'get').mockResolvedValue({})
  vi.spyOn(api, 'delete').mockRejectedValue(failure(500))
  const confirmed = vi.fn()
  const mutation = new MutationObserver(client, followMutationOptions(client, 5, 7, confirmed))
  await expect(mutation.mutate({ follow: false, session: client.getQueryData(authKey)! })).rejects.toBeDefined()
  expect(client.getQueryData(followKeys.relationship(5, 7))).toEqual(relation(true))
  expect(client.getQueryData(followKeys.counts(7))).toEqual(counts)
  expect(confirmed).not.toHaveBeenCalled()
})

it('the real mutation hook suppresses duplicate clicks and calls confirmed feedback only once', async () => {
  const client = cache()
  const confirmed = vi.fn()
  const capture = vi.fn<(value: ReturnType<typeof useFollowMutation>) => void>()
  function Harness() { capture(useFollowMutation(5, 7, confirmed)); return null }
  render(client, <Harness />)
  const action = capture.mock.calls[0][0]
  let finish!: (value: unknown) => void
  vi.spyOn(api, 'get').mockResolvedValue({})
  const put = vi.spyOn(api, 'put').mockImplementation(() => new Promise(resolve => { finish = resolve }))
  expect(action.change(true)).toBe(true)
  expect(action.change(true)).toBe(false)
  await vi.waitFor(() => expect(put).toHaveBeenCalledTimes(1))
  finish({ data: { data: relation(true) } })
  await vi.waitFor(() => expect(confirmed).toHaveBeenCalledExactlyOnceWith(true))
})

it('cancels outdated active reads before revalidation and rejects their late results', async () => {
  const client = cache()
  seed(client)
  let finish!: (value: unknown) => void
  let oldSignal: AbortSignal | undefined
  vi.spyOn(api, 'get').mockImplementationOnce((_url, config) => { oldSignal = config?.signal as AbortSignal; return new Promise(resolve => { finish = resolve }) })
    .mockResolvedValue({ data: { data: relation(true) } })
  const observer = new QueryObserver(client, followRelationshipOptions(5, 7))
  const unsubscribe = observer.subscribe(() => {})
  try {
    await synchronizeFollows(client, 5, 7, () => true)
    expect(oldSignal?.aborted).toBe(true)
    expect(observer.getCurrentResult().data).toEqual(relation(true))
    finish({ data: { data: relation(false) } })
    await new Promise(resolve => setTimeout(resolve, 0))
    expect(observer.getCurrentResult().data).toEqual(relation(true))
  } finally { unsubscribe() }
})

it('blocks a write after an account change during CSRF preparation', async () => {
  const client = cache()
  let finish!: (value: unknown) => void
  vi.spyOn(api, 'get').mockImplementation(() => new Promise(resolve => { finish = resolve }))
  const put = vi.spyOn(api, 'put')
  const confirmed = vi.fn()
  const mutation = new MutationObserver(client, followMutationOptions(client, 5, 7, confirmed))
  const promise = mutation.mutate({ follow: true, session: client.getQueryData(authKey)! })
  await vi.waitFor(() => expect(finish).toBeDefined())
  await storeAuthenticatedUser(client, { ...user, id: 8 })
  finish({})
  await expect(promise).rejects.toThrow('account changed')
  expect(put).not.toHaveBeenCalled()
  expect(confirmed).not.toHaveBeenCalled()
})

it('ignores old-account mutation responses after switching and clears graph queries on real logout', async () => {
  const client = cache()
  let finish!: (value: unknown) => void
  vi.spyOn(api, 'get').mockResolvedValue({})
  vi.spyOn(api, 'put').mockImplementation(() => new Promise(resolve => { finish = resolve }))
  const confirmed = vi.fn()
  const mutation = new MutationObserver(client, followMutationOptions(client, 5, 7, confirmed))
  const promise = mutation.mutate({ follow: true, session: client.getQueryData(authKey)! })
  await vi.waitFor(() => expect(finish).toBeDefined())
  await storeAuthenticatedUser(client, { ...user, id: 8 })
  client.setQueryData(followKeys.relationship(8, 7), relation(false))
  client.setQueryData(followKeys.counts(7), counts)
  finish({ data: { data: relation(true) } })
  await promise
  expect(confirmed).not.toHaveBeenCalled()
  expect(client.getQueryData(followKeys.relationship(8, 7))).toEqual(relation(false))
  expect(client.getQueryData(followKeys.counts(7))).toEqual(counts)
  const capture = vi.fn<(value: ReturnType<typeof useLogout>) => void>()
  function Harness() { capture(useLogout()); return null }
  render(client, <Harness />)
  const logout = capture.mock.calls[0][0]
  vi.spyOn(api, 'post').mockResolvedValue({})
  await logout.mutateAsync()
  expect(client.getQueryData(authKey)).toBeNull()
  expect(client.getQueryData(followKeys.counts(7))).toBeUndefined()
  expect(client.getQueryData(followKeys.relationship(8, 7))).toBeUndefined()
})

it('refreshes only matching list identity projections after profile edits', async () => {
  const client = cache()
  const matching = followKeys.list(7, 'followers', 1, 20)
  const other = followKeys.list(8, 'followers', 1, 20)
  client.setQueryData(matching, page([{ id: 5, username: user.username, avatar_url: null }]))
  client.setQueryData(other, page())
  await synchronizeProfile(client, 5, { user: { ...user, username: 'updated' }, bio: null, member_since: null, statistics: { watched_count: 0, watchlist_count: 0, review_count: 0 } })
  expect(client.getQueryState(matching)?.isInvalidated).toBe(true)
  expect(client.getQueryState(other)?.isInvalidated).toBe(false)
  expect(followIdentityFilter(5).predicate({ queryKey: matching, state: { data: undefined } })).toBe(true)
  expect(followIdentityFilter(5).predicate({ queryKey: other, state: { data: page(), fetchStatus: 'fetching' } })).toBe(true)
})

it.each(['status', 'edit'] as const)('the real admin %s hook refreshes graph and collection eligibility while preserving movie caches', async kind => {
  const client = cache()
  seed(client)
  client.setQueryData(followKeys.counts(8), counts)
  client.setQueryData(followKeys.list(8, 'followers', 1, 20), page())
  client.setQueryData(['public-collections', 'discovery', 1, 20], 'untouched')
  client.setQueryData(['movies', 'detail', '550'], 'untouched movie')
  const capture = vi.fn<(value: ReturnType<typeof useAdminUserChange>) => void>()
  function Harness() { capture(useAdminUserChange(5)); return null }
  render(client, <Harness />)
  const action = capture.mock.calls[0][0]
  const target: AdminUser = { ...user, id: 7, role: 'user', account_status: 'banned', invitation_pending: false, created_at: '', updated_at: '' }
  vi.spyOn(api, 'get').mockResolvedValue({})
  vi.spyOn(api, kind === 'status' ? 'put' : 'patch').mockResolvedValue({ data: { data: target } })
  await action.mutateAsync(kind === 'status' ? { kind, id: 7, values: { account_status: 'banned' } } : { kind, id: 7, values: { email: 'updated@example.test' } })
  expect(client.getQueryData(followKeys.counts(8))).toBeUndefined()
  expect(client.getQueryData(followKeys.list(8, 'followers', 1, 20))).toBeUndefined()
  expect(client.getQueryData(followKeys.relationship(5, 7))).toBeUndefined()
  expect(client.getQueryData(adminKeys.user(5, 7))).toEqual(target)
  expect(client.getQueryData(['public-collections', 'discovery', 1, 20])).toBeUndefined()
  expect(client.getQueryData(['movies', 'detail', '550'])).toBe('untouched movie')
})

it.each(['username', 'role'] as const)('admin %s edits avoid graph-wide count/list resets', async kind => {
  const client = cache()
  seed(client)
  const matching = followKeys.list(8, 'followers', 1, 20)
  const other = followKeys.list(9, 'following', 1, 20)
  client.setQueryData(matching, page())
  client.setQueryData(other, page([{ ...member, id: 9 }]))
  const capture = vi.fn<(value: ReturnType<typeof useAdminUserChange>) => void>()
  function Harness() { capture(useAdminUserChange(5)); return null }
  render(client, <Harness />)
  const target: AdminUser = { ...user, id: 7, role: 'moderator', account_status: 'active', invitation_pending: false, created_at: '', updated_at: '' }
  vi.spyOn(api, 'get').mockResolvedValue({})
  vi.spyOn(api, kind === 'role' ? 'put' : 'patch').mockResolvedValue({ data: { data: target } })
  await capture.mock.calls[0][0].mutateAsync(kind === 'role'
    ? { kind, id: 7, values: { role: 'moderator' } }
    : { kind: 'edit', id: 7, values: { username: 'updated' } })
  expect(client.getQueryData(followKeys.counts(7))).toEqual(counts)
  expect(client.getQueryState(followKeys.counts(7))?.isInvalidated).toBe(false)
  expect(client.getQueryData(other)).toBeDefined()
  expect(client.getQueryState(other)?.isInvalidated).toBe(false)
  expect(client.getQueryState(matching)?.isInvalidated).toBe(kind === 'username')
  expect(client.getQueryData(followKeys.relationship(5, 7))).toEqual(relation())
})

it('keeps a confirmed follow successful when revalidation fails and allows authoritative recovery', async () => {
  const client = cache()
  seed(client)
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: relation(false) } })
  const observer = new QueryObserver(client, followRelationshipOptions(5, 7))
  const unsubscribe = observer.subscribe(() => {})
  const confirmed = vi.fn()
  const mutation = new MutationObserver(client, followMutationOptions(client, 5, 7, confirmed))
  try {
    await vi.waitFor(() => expect(observer.getCurrentResult().isFetching).toBe(false))
    get.mockImplementation(url => url === '/sanctum/csrf-cookie' ? Promise.resolve({}) : Promise.reject(failure(500)))
    vi.spyOn(api, 'put').mockResolvedValue({ data: { data: relation(true) } })
    await mutation.mutate({ follow: true, session: client.getQueryData(authKey)! })
    expect(mutation.getCurrentResult().status).toBe('success')
    expect(mutation.getCurrentResult().error).toBeNull()
    expect(confirmed).toHaveBeenCalledExactlyOnceWith(true)
    expect(observer.getCurrentResult().isError).toBe(true)
    expect(render(client)).toContain('Retry relationship')
    get.mockResolvedValue({ data: { data: relation(true) } })
    await observer.refetch()
    expect(observer.getCurrentResult().data).toEqual(relation(true))
    expect(render(client)).toContain('Unfollow this member')
  } finally { unsubscribe() }
})

it('does not reset a new account’s graph through an outdated eligibility callback', async () => {
  const client = cache()
  seed(client)
  expect(await refreshFollowEligibility(client, () => false)).toBe(false)
  expect(client.getQueryData(followKeys.counts(7))).toEqual(counts)
  expect(submitFollow(client, 8, 7, true, vi.fn())).toBe(false)
})

it('admin eligibility changes remove and restore a member in active peer lists and counts', async () => {
  const client = cache()
  let visible = true
  const payload = () => ({ data: visible ? [member] : [], meta: { page: 1, per_page: 20, total_results: visible ? 1 : 0, total_pages: visible ? 1 : 0 } })
  vi.spyOn(api, 'get').mockImplementation(url => {
    if (url === '/sanctum/csrf-cookie') return Promise.resolve({})
    return Promise.resolve({ data: url.endsWith('/follow-counts')
      ? { data: { followers_count: visible ? 1 : 0, following_count: 0 } } : payload() })
  })
  const list = new QueryObserver(client, followListOptions(8, 'followers', 1))
  const total = new QueryObserver(client, followCountsOptions(8))
  const unsubscribeList = list.subscribe(() => {})
  const unsubscribeTotal = total.subscribe(() => {})
  const capture = vi.fn<(value: ReturnType<typeof useAdminUserChange>) => void>()
  function Harness() { capture(useAdminUserChange(5)); return null }
  render(client, <Harness />)
  vi.spyOn(api, 'put').mockImplementation((_url, values) => {
    const status = (values as { account_status: AdminUser['account_status'] }).account_status
    visible = status === 'active'
    return Promise.resolve({ data: { data: { ...user, id: 7, role: 'user', account_status: status, invitation_pending: false, created_at: '', updated_at: '' } } })
  })
  try {
    await vi.waitFor(() => expect(list.getCurrentResult().data?.data).toEqual([member]))
    await capture.mock.calls[0][0].mutateAsync({ kind: 'status', id: 7, values: { account_status: 'banned' } })
    expect(list.getCurrentResult().data?.data).toEqual([])
    expect(total.getCurrentResult().data?.followers_count).toBe(0)
    await capture.mock.calls[0][0].mutateAsync({ kind: 'status', id: 7, values: { account_status: 'active' } })
    expect(list.getCurrentResult().data?.data).toEqual([member])
    expect(total.getCurrentResult().data?.followers_count).toBe(1)
  } finally { unsubscribeList(); unsubscribeTotal() }
})

it('registers both public list routes and hides all social content when parent identity is unavailable', () => {
  const ancestors = (routes: RouteObject[], target: string, parents: unknown[] = []): unknown[] | undefined => {
    for (const route of routes) {
      const chain = [...parents, (route.element as { type?: unknown })?.type]
      if (route.path === target) return chain
      const nested = route.children && ancestors(route.children, target, chain)
      if (nested) return nested
    }
  }
  for (const path of ['/users/:id/followers', '/users/:id/following']) {
    const chain = ancestors(createRoutesFromChildren(App().props.children), path)
    expect(chain).toContain(PublicOrVerified)
    expect(chain).not.toContain(RequireAuth)
  }
  const client = cache()
  seed(client)
  error(client, publicProfileOptions(7).queryKey, 404)
  const html = render(client, <PublicProfilePage />)
  expect(html).toContain('Profile unavailable')
  expect(html).not.toMatch(/Public relationships|Public collections|Follow this member/)
})

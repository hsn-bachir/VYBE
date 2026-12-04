import { IsRestoringProvider, MutationObserver, QueryClient, QueryClientProvider, QueryObserver } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import { authKey, isPrivateSessionQuery, storeAuthenticatedUser } from '../../auth/hooks/useAuth'
import type { User } from '../../auth/types/auth.types'
import { activityKeys } from '../../activity/hooks/activityCache'
import { activityOptions, privacyMutationOptions } from '../../activity/hooks/useActivity'
import { readActivity } from '../../activity/api/activityApi'
import { activityView, activityViewParams, activityFilterParams, peopleSearchParams } from '../../activity/hooks/activityNavigation'
import FollowingActivityPage from '../../activity/pages/FollowingActivityPage'
import { ActivitySection } from '../../activity/components/ActivitySection'
import { publicReviewKeys } from '../../reviews/hooks/publicProfileReviewCache'
import { synchronizeProfile } from '../../profile/hooks/useProfile'
import { useAdminUserChange } from '../../admin/hooks/useAdminUsers'
import PublicProfilePage from '../../profile/pages/PublicProfilePage'
import { publicProfileKey } from '../../profile/hooks/profileKeys'
import { readPeople, normalizePeopleQuery, validPeopleQuery } from '../api/followsApi'
import { peopleKeys, peopleOptions, refreshPeople } from '../hooks/peopleCache'
import { followKeys, followMutationOptions } from '../hooks/useFollows'
import { PeopleDiscovery } from '../components/PeopleDiscovery'
import { FollowButton } from '../components/FollowButton'
import type { PeoplePage } from '../types/follow.types'

const viewer: User = { id: 5, username: 'viewer', email: 'fixture@example.test', email_verified_at: '2026-01-01', avatar_url: null }
const member = { id: 7, username: 'film_fan', avatar_url: null }
const relationship = { target_id: 7, is_following: false, can_follow: true, can_unfollow: false }
const page = (members = [{ member, relationship }]): PeoplePage => ({ data: members, meta: { page: 1, per_page: 20, total_pages: 2, total_results: 21 } })
const emptyActivity = { data: [], meta: { per_page: 20, next_cursor: null, metadata_unavailable: false } }
const failure = (status: number) => ({ isAxiosError: true, response: { status, data: { message: 'Private diagnostic' } } })
const clients: QueryClient[] = []
function cache() { const client = new QueryClient({ defaultOptions: { queries: { gcTime: Infinity, retry: false } } }); clients.push(client); client.setQueryData(authKey, viewer); return client }
function render(client: QueryClient, child: React.ReactNode, path = '/activity?view=people', restoring = true) {
  return renderToStaticMarkup(<QueryClientProvider client={client}><IsRestoringProvider value={restoring}><MemoryRouter initialEntries={[path]}>{child}</MemoryRouter></IsRestoringProvider></QueryClientProvider>)
}
afterEach(() => { vi.restoreAllMocks(); clients.splice(0).forEach(client => client.clear()) })

it('uses one bounded body-free Core directory request and projects only approved fields', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { ...page(), data: [{ member: { ...member, email: 'private', role: 'admin' }, relationship: { ...relationship, secret: 'private' } }] } })
  const signal = new AbortController().signal
  expect(await readPeople('film', 1, signal)).toEqual(page())
  expect(get).toHaveBeenCalledExactlyOnceWith('/api/v1/me/people', { params: { q: 'film', page: 1, per_page: 20 }, signal })
  get.mockResolvedValueOnce({ data: page() }); await readPeople(null, 1, signal)
  expect(get).toHaveBeenLastCalledWith('/api/v1/me/people', { params: { page: 1, per_page: 20 }, signal })
})
it.each(['', 'x', 'ab%', 'a b', 'a.b', 'a@b', 'éé', 'a'.repeat(31)])('rejects invalid submitted directory input without a request: %s', async query => {
  const get = vi.spyOn(api, 'get')
  expect(validPeopleQuery(query)).toBe(false)
  expect(peopleOptions(5, query, 1).enabled).toBe(false)
  await expect(readPeople(query, 1)).rejects.toThrow('Invalid people search.')
  expect(get).not.toHaveBeenCalled()
})
it('validates directory pagination and rejects malformed relationship projections', async () => {
  const get = vi.spyOn(api, 'get')
  await expect(readPeople(null, 10001)).rejects.toThrow()
  get.mockResolvedValueOnce({ data: page([{ member, relationship: { ...relationship, target_id: 8 } }]) })
  await expect(readPeople(null, 1)).rejects.toThrow()
  get.mockResolvedValueOnce({ data: { ...page(), meta: { ...page().meta, page: 2 } } })
  await expect(readPeople(null, 1)).rejects.toThrow()
})
it('normalizes submitted search, resets people pagination and preserves inactive feed state', () => {
  const params = new URLSearchParams('view=people&q=old&people_page=3&kind=review&cursor=opaque')
  const next = peopleSearchParams(params, '  FILM_F  ')!
  expect(normalizePeopleQuery('  FILM_F ')).toBe('film_f')
  expect(next.get('q')).toBe('film_f'); expect(next.has('people_page')).toBe(false)
  expect(next.get('kind')).toBe('review'); expect(next.get('cursor')).toBe('opaque')
  expect(peopleSearchParams(params, 'x')).toBeNull()
  expect(peopleSearchParams(params, '')!.has('q')).toBe(false)
  expect(params.get('people_page')).toBe('3')
})
it('keeps view history state independent and mounts only the selected query family', () => {
  const client = cache()
  client.setQueryData(peopleKeys.page(5, null, 1), page())
  const html = render(client, <FollowingActivityPage people />, '/community/people')
  expect(html).toContain('Username starts with'); expect(html).not.toContain('Activity categories')
  expect(client.getQueryCache().findAll({ queryKey: ['me', 5, 'activity'] })).toHaveLength(0)
  const next = activityViewParams(new URLSearchParams('view=people&q=film&people_page=2&kind=rating&cursor=opaque'), 'following')
  expect(next.has('view')).toBe(false); expect(next.get('people_page')).toBe('2'); expect(next.get('cursor')).toBe('opaque')
  expect(activityView(next)).toBe('following')
  expect(activityView(new URLSearchParams('view=other'))).toBeNull()
  expect(activityView(new URLSearchParams('view=people&view=following'))).toBeNull()
  expect(render(client, <FollowingActivityPage />, '/activity?view=other')).toContain('Invalid activity link')
})
it('renders read-only public identities and sibling follow controls without per-card reads', async () => {
  const client = cache()
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: page() })
  await client.fetchQuery(peopleOptions(5, null, 1))
  const html = render(client, <PeopleDiscovery viewer={5} />)
  expect(html).toContain('href="/users/7"'); expect(html).toContain('aria-label="Follow @film_fan"')
  expect(html).toContain('name="q"'); expect(html).toContain('type="submit"'); expect(html).toContain('Clear search')
  expect(html).toMatch(/<\/a><div class="follow-action">/)
  expect(get).toHaveBeenCalledTimes(1)
  expect(get.mock.calls[0][0]).toBe('/api/v1/me/people')
  expect(html).not.toContain('fixture@example.test'); expect(html).not.toContain('followers')
})
it('renders restricted capabilities with unfollow but no new follow action', () => {
  const client = cache()
  const unavailable = render(client, <FollowButton viewer={5} id={7} relationship={{ ...relationship, can_follow: false }} />)
  expect(unavailable).toContain('Following new members is unavailable'); expect(unavailable).not.toContain('aria-label="Follow this member"')
  const following = render(client, <FollowButton viewer={5} id={7} relationship={{ ...relationship, is_following: true, can_follow: false, can_unfollow: true }} />)
  expect(following).toContain('aria-label="Unfollow this member"')
})
it('uses independent people page links and truthful empty states', () => {
  const client = cache(); client.setQueryData(peopleKeys.page(5, 'film', 1), page())
  const html = render(client, <PeopleDiscovery viewer={5} />, '/activity?view=people&q=film&kind=rating&cursor=opaque')
  expect(html).toContain('people_page=2'); expect(html).toContain('q=film'); expect(html).toContain('kind=rating'); expect(html).toContain('cursor=opaque')
  client.setQueryData(peopleKeys.page(5, 'film', 1), page([]))
  expect(render(client, <PeopleDiscovery viewer={5} />, '/activity?view=people&q=film')).toContain('No matching members.')
  client.setQueryData(peopleKeys.page(5, null, 1), page([]))
  expect(render(client, <PeopleDiscovery viewer={5} />)).toContain('No other public members yet.')
})
it('renders invalid search and loading states without fallback cards', () => {
  const client = cache()
  expect(render(client, <PeopleDiscovery viewer={5} />)).toContain('Finding VYBE members')
  expect(render(client, <PeopleDiscovery viewer={5} />, '/activity?view=people&q=x')).toContain('Enter at least two characters')
  expect(render(client, <PeopleDiscovery viewer={5} />, '/activity?view=people&people_page=10001')).toContain('Invalid people search')
})
it.each([401, 403, 404, 422, 429, 500])('hides stale directory data and private diagnostics after HTTP %s', async status => {
  const client = cache(), key = peopleKeys.page(5, null, 1)
  client.setQueryData(key, page())
  await client.fetchQuery({ queryKey: key, queryFn: () => Promise.reject(failure(status)), staleTime: 0 }).catch(() => {})
  const html = render(client, <PeopleDiscovery viewer={5} />, '/activity?view=people', false)
  expect(html).not.toContain('@film_fan'); expect(html).not.toContain('Private diagnostic')
  if (status === 429) expect(html).toContain('A moment between scenes')
  if (status === 500) expect(html).toContain('Try again')
})
it('isolates viewer/query/page keys and follows nonpersistent cancellation policy', () => {
  const options = peopleOptions(5, 'film', 1)
  expect(options.queryKey).not.toEqual(peopleOptions(6, 'film', 1).queryKey)
  expect(options.queryKey).not.toEqual(peopleOptions(5, 'other', 1).queryKey)
  expect(options.queryKey).not.toEqual(peopleOptions(5, 'film', 2).queryKey)
  expect(options).toMatchObject({ staleTime: 0, gcTime: 0, retry: false, retryOnMount: false, refetchOnMount: 'always', refetchOnWindowFocus: true })
  expect(isPrivateSessionQuery({ queryKey: options.queryKey })).toBe(true)
})
it.each([true, false])('refreshes directory capabilities after confirmed follow=%s without deriving permissions from DELETE 204', async follow => {
  const client = cache(), key = peopleKeys.page(5, null, 1), confirmed = vi.fn()
  client.setQueryData(key, page())
  vi.spyOn(api, 'get').mockResolvedValue({})
  vi.spyOn(api, 'put').mockResolvedValue({ data: { data: { ...relationship, is_following: true, can_follow: false, can_unfollow: true } } })
  vi.spyOn(api, 'delete').mockResolvedValue({ status: 204 })
  const mutation = new MutationObserver(client, followMutationOptions(client, 5, 7, confirmed))
  await mutation.mutate({ follow, session: client.getQueryData<User>(authKey)! })
  expect(client.getQueryData(key)).toBeUndefined(); expect(confirmed).toHaveBeenCalledExactlyOnceWith(follow)
  expect(client.getQueryData(followKeys.relationship(5, 7))).toBeUndefined()
})
it('preserves directory data on failed writes but clears it on authoritative unavailable responses', async () => {
  const client = cache(), key = peopleKeys.page(5, null, 1), confirmed = vi.fn()
  vi.spyOn(api, 'get').mockResolvedValue({}); const put = vi.spyOn(api, 'put')
  const mutation = new MutationObserver(client, followMutationOptions(client, 5, 7, confirmed))
  client.setQueryData(key, page()); put.mockRejectedValueOnce(failure(500))
  await expect(mutation.mutate({ follow: true, session: client.getQueryData<User>(authKey)! })).rejects.toBeTruthy()
  expect(client.getQueryData(key)).toEqual(page()); expect(confirmed).not.toHaveBeenCalled()
  put.mockRejectedValueOnce(failure(404))
  await expect(mutation.mutate({ follow: true, session: client.getQueryData<User>(authKey)! })).rejects.toBeTruthy()
  expect(client.getQueryData(key)).toBeUndefined()
})
it('keeps confirmed writes successful when active directory revalidation fails', async () => {
  const client = cache(), key = peopleKeys.page(5, null, 1), confirmed = vi.fn()
  client.setQueryData(key, page())
  const observer = new QueryObserver(client, { queryKey: key, queryFn: () => Promise.reject(failure(500)), staleTime: Infinity, retry: false })
  const stop = observer.subscribe(() => {})
  vi.spyOn(api, 'get').mockResolvedValue({}); vi.spyOn(api, 'delete').mockResolvedValue({ status: 204 })
  const mutation = new MutationObserver(client, followMutationOptions(client, 5, 7, confirmed))
  await mutation.mutate({ follow: false, session: client.getQueryData<User>(authKey)! })
  await vi.waitFor(() => expect(observer.getCurrentResult().isError).toBe(true))
  expect(mutation.getCurrentResult().status).toBe('success'); expect(confirmed).toHaveBeenCalledWith(false); stop()
})
it('cancels late directory responses and preserves unrelated movie caches', async () => {
  const client = cache(), key = peopleKeys.page(5, null, 1)
  let finish!: (value: PeoplePage) => void, signal: AbortSignal | undefined
  const pending = client.fetchQuery({ queryKey: key, queryFn: context => { signal = context.signal; return new Promise<PeoplePage>(resolve => { finish = resolve }) } }).catch(() => {})
  client.setQueryData(['movies', 'detail', '550'], 'unchanged')
  await refreshPeople(client, () => true)
  expect(signal?.aborted).toBe(true); finish(page()); await pending
  expect(client.getQueryData(key)).toBeUndefined(); expect(client.getQueryData(['movies', 'detail', '550'])).toBe('unchanged')
})
it('clears all searches on identity edits and eligibility restoration even for absent members', async () => {
  const client = cache(), key = peopleKeys.page(5, 'film', 2)
  client.setQueryData(key, { ...page([]), meta: { ...page().meta, page: 2 } })
  await synchronizeProfile(client, 5, { user: viewer, bio: null, member_since: null, statistics: { watched_count: 0, watchlist_count: 0, review_count: 0 } })
  expect(client.getQueryData(key)).toBeUndefined()
  const capture = vi.fn<(mutation: ReturnType<typeof useAdminUserChange>) => void>()
  function Hook() { capture(useAdminUserChange(5)); return null }
  render(client, <Hook />)
  vi.spyOn(api, 'get').mockResolvedValue({}); vi.spyOn(api, 'put').mockResolvedValue({ data: { data: { ...member, account_status: 'active' } } })
  client.setQueryData(key, page([]))
  await capture.mock.lastCall![0].mutateAsync({ kind: 'status', id: 7, values: { account_status: 'active' } })
  expect(client.getQueryData(key)).toBeUndefined()
})
it('ignores old-account callbacks and discards people data during account switching', async () => {
  const client = cache(), key = peopleKeys.page(5, null, 1)
  client.setQueryData(key, page())
  await storeAuthenticatedUser(client, { ...viewer, id: 6 })
  expect(client.getQueryData(key)).toBeUndefined()
  const cancel = vi.spyOn(client, 'cancelQueries')
  expect(await refreshPeople(client, () => false)).toBe(false); expect(cancel).not.toHaveBeenCalled()
})
it('does not invalidate directory or public reviews for activity preference changes', async () => {
  const client = cache(), key = peopleKeys.page(5, null, 1), reviews = publicReviewKeys.page(5, 1)
  client.setQueryData(key, page()); client.setQueryData(reviews, 'unchanged')
  await privacyMutationOptions(client, 5, vi.fn()).onSuccess({ share_reviews: false, share_ratings: false, share_collections: false, share_watched: false, can_enable_sharing: true }, { field: 'share_reviews', value: false, session: client.getQueryData<User>(authKey)! })
  expect(client.getQueryData(key)).toEqual(page()); expect(client.getQueryData(reviews)).toBe('unchanged')
})
it('keeps the filtered feed, cursor, people search and public-profile presentation independent', () => {
  const client = cache(), params = new URLSearchParams('kind=review&cursor=opaque&view=people&q=film&people_page=3')
  const next = activityFilterParams(params, 'rating')
  expect(next.get('kind')).toBe('rating'); expect(next.has('cursor')).toBe(false)
  expect(next.get('q')).toBe('film'); expect(next.get('people_page')).toBe('3')
  expect(activityOptions(5, null, null, 'rating').queryKey).not.toEqual(activityOptions(5, null, null, 'review').queryKey)
  expect(activityOptions(5, null, null, 'rating').queryKey).toEqual(activityKeys.following(5, null, 'rating'))
  client.setQueryData(activityKeys.following(5, null, 'review'), emptyActivity)
  const html = render(client, <FollowingActivityPage />, '/activity?kind=review')
  expect(html).toContain('No shared reviews from members you follow yet.'); expect(html).toContain('Try All activity'); expect(html).toContain('Discover People')
  client.setQueryData(activityKeys.public(7, null), emptyActivity)
  const publicHtml = render(client, <ActivitySection subject={7} />, '/users/7?kind=rating')
  expect(publicHtml).toContain('No shared activity yet.'); expect(publicHtml).not.toContain('Activity categories')
})
it.each(['review', 'rating', 'collection'] as const)('sends category %s explicitly to both activity endpoints with cancellation', async kind => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: emptyActivity }), signal = new AbortController().signal
  await readActivity(null, null, signal, kind); await readActivity(7, null, signal, kind)
  expect(get.mock.calls).toEqual([['/api/v1/me/activity', { params: { per_page: 20, kind }, signal }], ['/api/v1/users/7/activity', { params: { per_page: 20, kind }, signal }]])
})
it('preserves safe return navigation from a directory member profile', () => {
  const client = cache(); client.setQueryData(publicProfileKey(7), member)
  const from = '/activity?view=people&q=film&people_page=2'
  const html = renderToStaticMarkup(<QueryClientProvider client={client}><IsRestoringProvider value={true}><MemoryRouter initialEntries={[{ pathname: '/users/7', state: { publicProfileFrom: from } }]}><Routes><Route path="/users/:id" element={<PublicProfilePage />} /></Routes></MemoryRouter></IsRestoringProvider></QueryClientProvider>)
  expect(html).toContain('Back to activity'); expect(html).toContain('href="/activity?view=people&amp;q=film&amp;people_page=2"')
})

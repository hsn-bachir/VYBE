import { IsRestoringProvider, MutationObserver, QueryClient, QueryClientProvider, QueryObserver } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import { authKey, isPrivateSessionQuery, storeAuthenticatedUser } from '../../auth/hooks/useAuth'
import type { User } from '../../auth/types/auth.types'
import { readActivity, readActivityPrivacy, changeActivityPrivacy, projectPrivacy, validActivityCursor, activityFailure } from '../api/activityApi'
import { activityOptions, privacyOptions, privacyMutationOptions } from '../hooks/useActivity'
import { activityKeys, refreshActivity } from '../hooks/activityCache'
import { ActivitySection } from '../components/ActivitySection'
import { ActivityCard } from '../components/ActivityCard'
import { ActivityPrivacySettings } from '../components/ActivityPrivacySettings'
import FollowingActivityPage from '../pages/FollowingActivityPage'
import { synchronizeFollows } from '../../follows/hooks/useFollows'
import { synchronizeReview } from '../../reviews/hooks/useReviews'
import { synchronizeRating } from '../../ratings/hooks/useRatings'
import { synchronizeCollections } from '../../collections/hooks/useCollections'
import type { Activity, ActivityPage } from '../types/activity.types'
import { MovieDetailsPage } from '../../movies/pages/MovieDetailsPage'
import { detailOptions } from '../../movies/hooks/useMovies'

const user: User = { id: 5, username: 'viewer', email: 'private@example.test', email_verified_at: '2026-01-01', avatar_url: null }
const actor = { id: 7, username: 'film_fan', avatar_url: null }
const privacy = { share_reviews: false, share_ratings: true, share_collections: false, share_watched: false, can_enable_sharing: true }
const rating: Activity = { id: '18446744073709551615', kind: 'rating', occurred_at: '2026-11-27T10:00:00Z', actor, rating: { tmdb_id: 550, rating: 4 }, movie: null, metadata_status: 'missing' }
const review: Activity = { id: '9007199254740993', kind: 'review', occurred_at: rating.occurred_at, actor, review: { id: '9007199254740992', tmdb_id: 550, body: 'Secret plot twist', contains_spoilers: true, created_at: null, updated_at: null }, movie: null, metadata_status: 'unavailable' }
const collection: Activity = { id: '3', kind: 'collection', occurred_at: rating.occurred_at, actor, collection: { id: 10, name: 'Shared films', description: null, movie_count: 1, creator: actor, preview_movies: [{ tmdb_id: 550, title: null, poster_path: null }] } }
const cursor = btoa('v1:18446744073709551615').replace(/=+$/, '')
const page = (data: Activity[] = [rating], next: string | null = null): ActivityPage => ({ data, meta: { per_page: 20, next_cursor: next, metadata_unavailable: false } })
const clients: QueryClient[] = []
function cache() { const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: Infinity } } }); client.setQueryData(authKey, user); clients.push(client); return client }
function render(client: QueryClient, child: React.ReactNode, path = '/activity') { return renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter initialEntries={[path]}>{child}</MemoryRouter></QueryClientProvider>) }
const failure = (status: number) => ({ isAxiosError: true, response: { status, data: { message: 'Private server diagnostic' } } })
afterEach(() => { vi.restoreAllMocks(); clients.splice(0).forEach(client => client.clear()) })

it('calls only the exact Core activity endpoints with opaque cursors and cancellation', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: page() })
  const signal = new AbortController().signal
  expect(await readActivity(null, cursor, signal)).toEqual(page())
  expect(await readActivity(7, null, signal)).toEqual(page())
  expect(get.mock.calls).toEqual([['/api/v1/me/activity', { params: { per_page: 20, cursor }, signal }], ['/api/v1/users/7/activity', { params: { per_page: 20 }, signal }]])
})
it('preserves string BIGINTs and projects out private/owner fields for every kind', async () => {
  vi.spyOn(api, 'get').mockResolvedValue({ data: { ...page([rating, review, collection]), data: [rating, review, collection].map(item => ({ ...item, email: 'private', actor: { ...actor, email: 'private' } })) } })
  const result = await readActivity(7, null)
  expect(result).toEqual(page([rating, review, collection]))
  expect(result.data[0].id).toBe('18446744073709551615')
  expect(JSON.stringify(result)).not.toContain('private')
})
it.each(['', 'invalid', 'a'.repeat(1000), btoa('v1:0').replace(/=/g, ''), btoa('v1:01').replace(/=/g, ''), btoa('v2:5').replace(/=/g, ''), btoa('v1:18446744073709551616').replace(/=/g, ''), cursor + '='])('rejects malformed cursors before requesting: %s', async value => {
  const get = vi.spyOn(api, 'get')
  expect(validActivityCursor(value)).toBe(false)
  await expect(readActivity(null, value)).rejects.toThrow('Invalid activity link.')
  expect(get).not.toHaveBeenCalled()
})
it('rejects invalid subjects and malformed or mismatched source projections', async () => {
  const get = vi.spyOn(api, 'get')
  await expect(readActivity(0, null)).rejects.toThrow()
  expect(get).not.toHaveBeenCalled()
  for (const bad of [{ ...rating, id: 9007199254740992 }, { ...rating, rating: { tmdb_id: 550, rating: 6 } }, { ...review, review: { ...review.review, contains_spoilers: 'false' } }, { ...collection, collection: { ...collection.collection, creator: { ...actor, id: 8 } } }]) {
    get.mockResolvedValueOnce({ data: page([bad as unknown as Activity]) })
    await expect(readActivity(7, null)).rejects.toThrow('Activity response is unavailable.')
  }
  get.mockResolvedValueOnce({ data: page([], cursor) })
  await expect(readActivity(7, cursor)).rejects.toThrow()
})
it('keeps empty filtered pages with next cursors and metadata degradation intact', async () => {
  vi.spyOn(api, 'get').mockResolvedValue({ data: { ...page([], cursor), meta: { ...page([], cursor).meta, metadata_unavailable: true } } })
  expect((await readActivity(null, null)).meta).toEqual({ per_page: 20, next_cursor: cursor, metadata_unavailable: true })
})
it('rejects a wrong public subject and mismatched movie summaries', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValueOnce({ data: page([{ ...rating, actor: { ...actor, id: 8 } }]) })
  await expect(readActivity(7, null)).rejects.toThrow()
  get.mockResolvedValueOnce({ data: page([{ ...rating, movie: { tmdb_id: 551 } } as Activity]) })
  await expect(readActivity(7, null)).rejects.toThrow()
})
it('renders current movie metadata and escapes review text without adding owner controls', () => {
  const metadata = { tmdb_id: 550, title: 'A film', overview: null, poster_path: null, backdrop_path: null, release_date: null, tmdb_rating: 8.4, tmdb_vote_count: 100 }
  const html = render(cache(), <><ActivityCard activity={{ ...rating, movie: metadata, metadata_status: 'available' }} /><ActivityCard activity={{ ...review, review: { ...review.review, contains_spoilers: false, body: '<script>unsafe()</script>' } }} /></>)
  expect(html).toContain('A film')
  expect(html).toContain('Member rating')
  expect(html).toContain('&lt;script&gt;')
  expect(html).not.toContain('<script>unsafe()')
})
it('reads strict sharing booleans without exposing additional account fields', async () => {
  vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { ...privacy, user_id: 5, email: 'private' } } })
  expect(await readActivityPrivacy()).toEqual(privacy)
  expect(() => projectPrivacy({ ...privacy, share_reviews: 1 } as never)).toThrow()
})
it('writes one strict field after CSRF and checks the captured account again', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({})
  const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: { data: privacy } })
  expect(await changeActivityPrivacy('share_reviews', false, () => true)).toEqual(privacy)
  expect(get).toHaveBeenCalledExactlyOnceWith('/sanctum/csrf-cookie')
  expect(patch).toHaveBeenCalledExactlyOnceWith('/api/v1/me/activity-privacy', { share_reviews: false })
  patch.mockClear()
  let current = true
  get.mockImplementationOnce(async () => { current = false; return {} })
  await expect(changeActivityPrivacy('share_reviews', true, () => current)).rejects.toThrow('account changed')
  expect(patch).not.toHaveBeenCalled()
})
it('isolates private owners, public subjects and cursor pages without persistence or retries', () => {
  const a = activityOptions(5, null, null), b = activityOptions(6, null, null), pub = activityOptions(0, 7, null)
  expect(a.queryKey).not.toEqual(b.queryKey)
  expect(pub.queryKey).not.toEqual(a.queryKey)
  expect(activityOptions(5, null, cursor).queryKey).not.toEqual(a.queryKey)
  expect(a).toMatchObject({ gcTime: 0, staleTime: 0, retry: false, refetchOnWindowFocus: true, refetchOnReconnect: false })
  expect(activityOptions(0, null, null).enabled).toBe(false)
  expect(isPrivateSessionQuery(pub)).toBe(true)
  expect(privacyOptions(5).queryKey).not.toEqual(privacyOptions(6).queryKey)
})
it('renders member ratings separately from TMDB and public links without write controls', () => {
  const html = render(cache(), <><ActivityCard activity={rating} /><ActivityCard activity={collection} /></>)
  expect(html).toContain('Member rating')
  expect(html).toContain('href="/movies/550"')
  expect(html).toContain('href="/users/7"')
  expect(html).toContain('href="/collections/10"')
  expect(html).not.toMatch(/Edit review|Delete review|Report review|Edit Shared films/)
})
it('reuses spoiler protection without placing unrevealed review text in the DOM', () => {
  const hidden = render(cache(), <ActivityCard activity={review} />)
  expect(hidden).toContain('Reveal review')
  expect(hidden).not.toContain('Secret plot twist')
  const visible = { ...review, review: { ...review.review, contains_spoilers: false } }
  expect(render(cache(), <ActivityCard activity={visible} />)).toContain('Secret plot twist')
})
it('discloses the entire public audience and preserves restricted disable-only capability', () => {
  const client = cache()
  client.setQueryData(activityKeys.privacy(5), { ...privacy, can_enable_sharing: false })
  const html = render(client, <IsRestoringProvider value={true}><ActivityPrivacySettings owner={5} /></IsRestoringProvider>)
  expect(html).toContain('visible to everyone—including signed-out visitors')
  expect(html).toContain('never historical activity')
  expect(html).toContain('does not restore them')
  expect(html).toContain('Original reviews, ratings and collection visibility stay unchanged')
  expect(html).toContain('only to followers’ Circle recommendations')
  expect(html.match(/type="checkbox"/g)).toHaveLength(4)
  expect(html.match(/disabled=""/g)).toHaveLength(3)
  expect(html).toContain('checked=""')
})
it('hides cached cards during revalidation and after authoritative errors', () => {
  const client = cache(), key = activityKeys.public(7, null)
  client.setQueryData(key, page([collection]))
  expect(render(client, <IsRestoringProvider value={true}><ActivitySection subject={7} /></IsRestoringProvider>)).toContain('Shared films')
  client.getQueryCache().find({ queryKey: key })!.setState({ fetchStatus: 'fetching' })
  expect(render(client, <ActivitySection subject={7} />)).not.toContain('Shared films')
  client.getQueryCache().find({ queryKey: key })!.setState({ fetchStatus: 'idle', status: 'error', error: failure(404) as unknown as Error })
  const html = render(client, <ActivitySection subject={7} />)
  expect(html).toContain('Activity unavailable')
  expect(html).not.toContain('Shared films')
})
it('renders empty pages with forward navigation and invalid cursors without fallback data', () => {
  const client = cache()
  client.setQueryData(activityKeys.public(7, null), page([], cursor))
  expect(render(client, <IsRestoringProvider value={true}><ActivitySection subject={7} /></IsRestoringProvider>)).toContain('Older activity')
  expect(render(client, <ActivitySection subject={7} />, '/users/7?activity_cursor=bad')).toContain('Invalid activity link')
  expect(render(client, <FollowingActivityPage />)).toContain('Following Activity')
})
it.each([401, 403, 404, 422, 429, 500])('shows safe feedback for HTTP %s', status => {
  const message = activityFailure(failure(status))
  expect(message.message).not.toContain('Private server diagnostic')
  expect(message.retry).toBe(status === 500)
})
it('cancels late responses and resets active cards before revalidating revocation', async () => {
  const client = cache(), key = activityKeys.public(7, null)
  client.setQueryData(key, page([rating]))
  let finish!: (value: ActivityPage) => void
  let aborted = false
  const pending = client.fetchQuery({ queryKey: key, queryFn: ({ signal }) => { signal.addEventListener('abort', () => { aborted = true }); return new Promise<ActivityPage>(resolve => { finish = resolve }) }, staleTime: 0 }).catch(() => null)
  await refreshActivity(client, () => true, 7)
  finish(page([rating])); await pending
  expect(aborted).toBe(true)
  expect(client.getQueryData(key)).toBeUndefined()
  const observer = new QueryObserver(client, { queryKey: key, queryFn: async () => page([]), initialData: page([rating]), staleTime: Infinity })
  const states: unknown[] = []
  const stop = observer.subscribe(result => states.push(result.data))
  await refreshActivity(client, () => true, 7)
  await vi.waitFor(() => expect(client.getQueryData(key)).toEqual(page([])))
  stop()
  expect(states.length).toBeGreaterThan(0)
})
it('updates privacy only after server confirmation and clears affected activity', async () => {
  const client = cache(), confirmed = vi.fn()
  client.setQueryData(activityKeys.privacy(5), privacy)
  client.setQueryData(activityKeys.public(5, null), page([rating]))
  client.setQueryData(activityKeys.public(8, null), page([collection]))
  vi.spyOn(api, 'get').mockResolvedValue({})
  let finish!: (value: unknown) => void
  vi.spyOn(api, 'patch').mockImplementation(() => new Promise(resolve => { finish = resolve }))
  const observer = new MutationObserver(client, privacyMutationOptions(client, 5, confirmed))
  const pending = observer.mutate({ field: 'share_ratings', value: false, session: client.getQueryData<User>(authKey)! })
  await vi.waitFor(() => expect(api.patch).toHaveBeenCalled())
  expect(client.getQueryData(activityKeys.privacy(5))).toEqual(privacy)
  expect(confirmed).not.toHaveBeenCalled()
  finish({ data: { data: { ...privacy, share_ratings: false } } }); await pending
  expect(client.getQueryData(activityKeys.privacy(5))).toEqual({ ...privacy, share_ratings: false })
  expect(client.getQueryData(activityKeys.public(5, null))).toBeUndefined()
  expect(client.getQueryData(activityKeys.public(8, null))).toEqual(page([collection]))
  expect(confirmed).toHaveBeenCalledOnce()
})
it('does not confirm failed writes or repopulate state after account switches', async () => {
  const client = cache(), confirmed = vi.fn()
  client.setQueryData(activityKeys.privacy(5), privacy)
  vi.spyOn(api, 'get').mockResolvedValue({})
  const patch = vi.spyOn(api, 'patch').mockRejectedValue(failure(500))
  const options = privacyMutationOptions(client, 5, confirmed)
  const observer = new MutationObserver(client, options)
  await expect(observer.mutate({ field: 'share_reviews', value: true, session: client.getQueryData<User>(authKey)! })).rejects.toBeTruthy()
  expect(client.getQueryData(activityKeys.privacy(5))).toEqual(privacy)
  expect(confirmed).not.toHaveBeenCalled()
  const old = client.getQueryData<User>(authKey)!
  patch.mockResolvedValue({ data: { data: privacy } })
  await storeAuthenticatedUser(client, { ...user, id: 6 })
  await options.onSuccess(privacy, { field: 'share_reviews', value: true, session: old })
  expect(client.getQueryData(activityKeys.privacy(5))).toBeUndefined()
  expect(confirmed).not.toHaveBeenCalled()
})
it('refreshes activity for confirmed follow, review, rating and collection mutations', async () => {
  const client = cache(), key = activityKeys.following(5, null)
  for (const synchronize of [() => synchronizeFollows(client, 5, 7, () => true), () => synchronizeReview(client, 5, 550, null), () => synchronizeRating(client, 5, 550, null), () => synchronizeCollections(client, 5, { action: 'delete', id: 10 }, null)]) {
    client.setQueryData(key, page([rating]))
    await synchronize()
    expect(client.getQueryData(key)).toBeUndefined()
  }
})
it.each([
  ['/activity?cursor=' + cursor, 'Back to activity'],
  ['/users/7?activity_cursor=' + cursor, 'Back to profile'],
  ['https://evil.test', 'Back to discovery'], ['//evil.test', 'Back to discovery'],
  ['/activity\\evil', 'Back to discovery'], ['/activity\r\nx', 'Back to discovery'],
])('preserves safe movie return navigation for %s', (from, label) => {
  const client = cache()
  client.setQueryData(detailOptions('550').queryKey, { data: { tmdb_id: 550, title: 'A film', overview: null, poster_path: null, backdrop_path: null, release_date: null, tmdb_rating: 8.4, tmdb_vote_count: 100, original_title: 'A film', runtime: 90, original_language: 'en', genres: [] }, meta: { stale: false } })
  const html = renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter initialEntries={[{ pathname: '/movies/550', state: { from } }]}><Routes><Route path="/movies/:tmdbId" element={<MovieDetailsPage />} /></Routes></MemoryRouter></QueryClientProvider>)
  expect(html).toContain(label)
  const target = label === 'Back to discovery' ? '/discover' : from
  expect(html).toContain(`class="cinematic-back text-link" href="${target}"`)
  expect(html).not.toContain('href="https://evil.test"')
})

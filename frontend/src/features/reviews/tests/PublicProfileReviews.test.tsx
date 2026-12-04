import { IsRestoringProvider, QueryClient, QueryClientProvider, QueryObserver } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import { authKey, isPrivateSessionQuery, storeAuthenticatedUser } from '../../auth/hooks/useAuth'
import { publicProfileReviews, publicReviewFailure } from '../api/publicProfileReviewsApi'
import { publicProfileReviewsOptions } from '../hooks/usePublicProfileReviews'
import { publicReviewKeys, refreshPublicReviews } from '../hooks/publicProfileReviewCache'
import { PublicProfileReviews } from '../components/PublicProfileReviews'
import { synchronizeReview, useReviewMutation } from '../hooks/useReviews'
import { synchronizeProfile } from '../../profile/hooks/useProfile'
import { privacyMutationOptions } from '../../activity/hooks/useActivity'
import { useModerationChange } from '../../moderation/hooks/useModeration'
import { useAdminUserChange } from '../../admin/hooks/useAdminUsers'
import { MovieDetailsPage } from '../../movies/pages/MovieDetailsPage'
import { detailOptions } from '../../movies/hooks/useMovies'
import PublicProfilePage from '../../profile/pages/PublicProfilePage'
import { publicProfileKey } from '../../profile/hooks/profileKeys'
import type { ReviewOperation } from '../types/review.types'
import type { PublicProfileReviewsResponse } from '../types/publicProfileReview.types'

const user = { id: 7, username: 'filmfan', email: 'fixture@example.test', email_verified_at: '2026-01-01', avatar_url: null }
const review = { id: '9007199254740993', tmdb_id: 550, author: { id: 7, username: 'filmfan', avatar_url: null }, body: 'Visible review text', contains_spoilers: false, created_at: '2026-01-01', updated_at: '2026-01-01', movie: null, metadata_status: 'missing' as const }
const page = (data = [review]): PublicProfileReviewsResponse => ({ data, meta: { page: 1, per_page: 20, total_pages: 2, total_results: 21, metadata_unavailable: false } })
const clients: QueryClient[] = []
function cache() { const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: Infinity } } }); clients.push(client); return client }
function render(client: QueryClient, child: React.ReactNode, path = '/users/7') { return renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter initialEntries={[path]}>{child}</MemoryRouter></QueryClientProvider>) }
const failure = (status: number) => ({ isAxiosError: true, response: { status, data: { message: 'Private diagnostic' } } })
afterEach(() => { vi.restoreAllMocks(); clients.splice(0).forEach(client => client.clear()) })

it('uses only Core with cancellation, bounded paging and explicit public projection', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { ...page(), data: [{ ...review, visibility: 'visible', moderator_spoiler: false, author: { ...review.author, email: 'private' } }] } })
  const signal = new AbortController().signal
  expect(await publicProfileReviews(7, 1, signal)).toEqual(page())
  expect(get).toHaveBeenCalledExactlyOnceWith('/api/v1/users/7/reviews', { params: { page: 1, per_page: 20 }, signal })
  expect(JSON.stringify(await publicProfileReviews(7, 1))).not.toContain('private')
})
it.each([[0, 1], [7, 0], [7, 10001], [1.5, 1]])('rejects invalid target/page %s %s without a request', async (id, number) => {
  const get = vi.spyOn(api, 'get')
  expect(publicProfileReviewsOptions(id, number).enabled).toBe(false)
  await expect(publicProfileReviews(id, number)).rejects.toThrow('Invalid review link.')
  expect(get).not.toHaveBeenCalled()
})
it('rejects wrong authors and mismatched movie references', async () => {
  const get = vi.spyOn(api, 'get')
  for (const changed of [{ ...review, author: { ...review.author, id: 8 } }, { ...review, movie: { tmdb_id: 99 } }, { ...review, id: 123 }]) {
    get.mockResolvedValueOnce({ data: { ...page(), data: [changed] } })
    await expect(publicProfileReviews(7, 1)).rejects.toThrow('Public reviews response is unavailable.')
  }
})
it('renders guest read-only cards with fallback movie links and timestamps', () => {
  const client = cache(); client.setQueryData(publicReviewKeys.page(7, 1), page())
  const html = render(client, <IsRestoringProvider value={true}><PublicProfileReviews id={7} /></IsRestoringProvider>)
  expect(html).toContain('Public reviews'); expect(html).toContain('Visible review text')
  expect(html).toContain('href="/movies/550"'); expect(html).toContain('dateTime="2026-01-01"')
  expect(html).not.toContain('Edit review'); expect(html).not.toContain('Delete review'); expect(html).not.toContain('Report review')
})
it('conceals spoiler text using the existing accessible reveal control', () => {
  const client = cache(); client.setQueryData(publicReviewKeys.page(7, 1), page([{ ...review, contains_spoilers: true }]))
  const html = render(client, <IsRestoringProvider value={true}><PublicProfileReviews id={7} /></IsRestoringProvider>)
  expect(html).not.toContain(review.body); expect(html).toContain('Reveal review'); expect(html).toContain('aria-expanded="false"')
})
it('renders actual movie metadata and degraded availability notice', () => {
  const client = cache()
  client.setQueryData(publicReviewKeys.page(7, 1), { ...page(), data: [{ ...review, movie: { tmdb_id: 550, title: 'A fixture film', poster_path: '/poster.jpg', backdrop_path: null, overview: null, release_date: null, tmdb_rating: null, tmdb_vote_count: null }, metadata_status: 'available' }], meta: { ...page().meta, metadata_unavailable: true } })
  const html = render(client, <IsRestoringProvider value={true}><PublicProfileReviews id={7} /></IsRestoringProvider>)
  expect(html).toContain('A fixture film'); expect(html).toContain('/poster.jpg'); expect(html).toContain('Movie information is temporarily unavailable')
})
it('keeps review pagination independent from collections and activity', () => {
  const client = cache(); client.setQueryData(publicReviewKeys.page(7, 1), page())
  const html = render(client, <IsRestoringProvider value={true}><PublicProfileReviews id={7} /></IsRestoringProvider>, '/users/7?page=3&activity_cursor=opaque')
  expect(html).toContain('href="/users/7?page=3&amp;activity_cursor=opaque&amp;reviews_page=2"')
  expect(html).toContain('aria-label="Public review pages"')
})
it('handles invalid, loading and empty states independently', () => {
  const client = cache()
  expect(render(client, <PublicProfileReviews id={7} />, '/users/7?reviews_page=bad')).toContain('Invalid review page')
  expect(render(client, <PublicProfileReviews id={7} />)).toContain('Loading public reviews')
  client.setQueryData(publicReviewKeys.page(7, 1), page([]))
  expect(render(client, <IsRestoringProvider value={true}><PublicProfileReviews id={7} /></IsRestoringProvider>)).toContain('No public reviews yet.')
})
it.each([404, 422, 429, 500])('replaces stale results with safe errors for %s', async status => {
  const client = cache(); client.setQueryData(publicReviewKeys.page(7, 1), page())
  await client.fetchQuery({ queryKey: publicReviewKeys.page(7, 1), queryFn: () => Promise.reject(failure(status)), staleTime: 0 }).catch(() => {})
  const html = render(client, <PublicProfileReviews id={7} />)
  expect(html).toContain(publicReviewFailure(failure(status)).title); expect(html).not.toContain(review.body); expect(html).not.toContain('Private diagnostic')
  expect(publicReviewFailure(failure(status)).retry).toBe(status === 500)
})
it('isolates target/page keys and uses nonpersistent public read policy', () => {
  const options = publicProfileReviewsOptions(7, 1)
  expect(options.queryKey).not.toEqual(publicProfileReviewsOptions(8, 1).queryKey)
  expect(options.queryKey).not.toEqual(publicProfileReviewsOptions(7, 2).queryKey)
  expect(options).toMatchObject({ staleTime: 0, gcTime: 0, retry: false, retryOnMount: false, refetchOnMount: 'always', refetchOnWindowFocus: true, refetchOnReconnect: false })
  expect(isPrivateSessionQuery({ queryKey: options.queryKey })).toBe(true)
})
it('cancels late revoked responses and preserves unrelated subjects/caches', async () => {
  const client = cache(), key = publicReviewKeys.page(7, 1)
  let finish!: (value: PublicProfileReviewsResponse) => void
  let signal: AbortSignal | undefined
  const pending = client.fetchQuery({ queryKey: key, queryFn: context => { signal = context.signal; return new Promise<PublicProfileReviewsResponse>(resolve => { finish = resolve }) } }).catch(() => {})
  client.setQueryData(publicReviewKeys.page(8, 1), page()); client.setQueryData(['movies', 'detail', 550], 'unrelated')
  await refreshPublicReviews(client, () => true, 7)
  expect(signal?.aborted).toBe(true); finish(page()); await pending
  expect(client.getQueryData(key)).toBeUndefined(); expect(client.getQueryData(publicReviewKeys.page(8, 1))).toEqual(page())
  expect(client.getQueryData(['movies', 'detail', 550])).toBe('unrelated')
})
it('resets active observers so hidden content disappears on revalidation', async () => {
  const client = cache(), key = publicReviewKeys.page(7, 1)
  client.setQueryData(key, page())
  const observer = new QueryObserver(client, { queryKey: key, queryFn: async () => page([]), staleTime: Infinity })
  const stop = observer.subscribe(() => {})
  await refreshPublicReviews(client, () => true, 7)
  await vi.waitFor(() => expect(client.getQueryData(key)).toEqual(page([]))); stop()
})
it('synchronizes confirmed review and profile identity changes only for their author', async () => {
  const client = cache(); client.setQueryData(authKey, user)
  client.setQueryData(publicReviewKeys.page(7, 1), page()); client.setQueryData(publicReviewKeys.page(8, 1), page())
  await synchronizeReview(client, 7, 550, null)
  expect(client.getQueryData(publicReviewKeys.page(7, 1))).toBeUndefined(); expect(client.getQueryData(publicReviewKeys.page(8, 1))).toEqual(page())
  client.setQueryData(publicReviewKeys.page(7, 1), page())
  await synchronizeProfile(client, 7, { user, bio: null, member_since: null, statistics: { watched_count: 0, watchlist_count: 0, review_count: 0 } })
  expect(client.getQueryData(publicReviewKeys.page(7, 1))).toBeUndefined()
})
it('does not clear public reviews when activity review sharing changes', async () => {
  const client = cache(); client.setQueryData(authKey, user); client.setQueryData(publicReviewKeys.page(7, 1), page())
  await privacyMutationOptions(client, 7, vi.fn()).onSuccess({ share_reviews: false, share_ratings: false, share_collections: false, share_watched: false, can_enable_sharing: true }, { field: 'share_reviews', value: false, session: user })
  expect(client.getQueryData(publicReviewKeys.page(7, 1))).toEqual(page())
})
it('mounts public reviews only after successful public identity retrieval', async () => {
  const client = cache()
  const child = <Routes><Route path="/users/:id" element={<PublicProfilePage />} /></Routes>
  expect(render(client, child)).not.toContain('Public reviews')
  client.setQueryData(publicProfileKey(7), review.author)
  const html = render(client, <IsRestoringProvider value={true}>{child}</IsRestoringProvider>)
  expect(html).toContain('Public reviews'); expect(html).toContain('Public collections'); expect(html).toContain('Shared activity')
  await client.fetchQuery({ queryKey: publicProfileKey(7), queryFn: () => Promise.reject(failure(404)), staleTime: 0 }).catch(() => {})
  expect(render(client, child)).not.toContain('Public reviews')
})
it('refreshes after confirmed create/edit/delete and leaves cached public reviews intact on failure', async () => {
  const client = cache(); client.setQueryData(authKey, user)
  const capture = vi.fn<(mutation: ReturnType<typeof useReviewMutation>) => void>()
  const confirmed = vi.fn()
  function Hook() { capture(useReviewMutation(7, 550, confirmed)); return null }
  render(client, <Hook />)
  const [mutation] = capture.mock.lastCall!
  vi.spyOn(api, 'get').mockResolvedValue({})
  const post = vi.spyOn(api, 'post').mockRejectedValue(failure(500))
  vi.spyOn(api, 'patch').mockResolvedValue({ data: { data: { ...review, id: 1 } } })
  vi.spyOn(api, 'delete').mockResolvedValue({})
  client.setQueryData(publicReviewKeys.page(7, 1), page())
  const create: ReviewOperation = { action: 'create', values: { body: 'Fixture', contains_spoilers: false } }
  await expect(mutation.mutateAsync(create)).rejects.toBeTruthy()
  expect(client.getQueryData(publicReviewKeys.page(7, 1))).toEqual(page()); expect(confirmed).not.toHaveBeenCalled()
  post.mockResolvedValue({ data: { data: { ...review, id: 1 } } })
  for (const operation of [create, { action: 'edit', id: 1, values: { body: 'Edited' } }, { action: 'delete', id: 1 }] satisfies ReviewOperation[]) {
    client.setQueryData(publicReviewKeys.page(7, 1), page())
    await mutation.mutateAsync(operation)
    expect(client.getQueryData(publicReviewKeys.page(7, 1))).toBeUndefined()
  }
  expect(confirmed).toHaveBeenCalledTimes(3)
})
it('clears public review data on account switch and ignores obsolete completions', async () => {
  const client = cache(); client.setQueryData(authKey, user); client.setQueryData(publicReviewKeys.page(7, 1), page())
  await storeAuthenticatedUser(client, { ...user, id: 8 })
  expect(client.getQueryData(publicReviewKeys.page(7, 1))).toBeUndefined()
  expect(await synchronizeReview(client, 7, 550, null)).toBe(false)
})
it('cancels public review reads after moderator visibility/spoiler changes and actor eligibility changes', async () => {
  const client = cache(); client.setQueryData(authKey, user)
  const capture = vi.fn<(moderate: ReturnType<typeof useModerationChange>, admin: ReturnType<typeof useAdminUserChange>) => void>()
  function Hooks() { capture(useModerationChange(7), useAdminUserChange(7)); return null }
  render(client, <Hooks />)
  const [moderate, admin] = capture.mock.lastCall!
  vi.spyOn(api, 'get').mockResolvedValue({})
  vi.spyOn(api, 'put').mockResolvedValue({})
  vi.spyOn(api, 'patch').mockResolvedValue({ data: { data: { ...user, id: 8 } } })
  for (const kind of ['visibility', 'spoiler'] as const) {
    client.setQueryData(publicReviewKeys.page(8, 1), page())
    await moderate.mutateAsync(kind === 'visibility' ? { kind, id: 1, movie: 550, values: { visibility: 'hidden' } } : { kind, id: 1, movie: 550, values: { moderator_spoiler: true } })
    expect(client.getQueryData(publicReviewKeys.page(8, 1))).toBeUndefined()
  }
  client.setQueryData(publicReviewKeys.page(8, 1), page())
  vi.mocked(api.put).mockResolvedValueOnce({ data: { data: { ...user, id: 8 } } })
  await admin.mutateAsync({ kind: 'status', id: 8, values: { account_status: 'banned', reason: 'Fixture' } })
  expect(client.getQueryData(publicReviewKeys.page(8, 1))).toBeUndefined()
})
it('returns from movie details to the originating review pagination', () => {
  const client = cache(), from = '/users/7?reviews_page=2'
  client.setQueryData(detailOptions('550').queryKey, { data: { tmdb_id: 550, title: 'Fixture', overview: null, poster_path: null, backdrop_path: null, release_date: null, tmdb_rating: null, tmdb_vote_count: null, original_title: null, runtime: null, original_language: null, genres: [] }, meta: { stale: false } })
  const html = renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter initialEntries={[{ pathname: '/movies/550', state: { from } }]}><Routes><Route path="/movies/:tmdbId" element={<MovieDetailsPage />} /></Routes></MemoryRouter></QueryClientProvider>)
  expect(html).toContain('Back to profile'); expect(html).toContain(`href="${from}"`)
})

import { renderToStaticMarkup } from 'react-dom/server'
import { IsRestoringProvider, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, expect, it, vi } from 'vitest'
import { api } from '../../lib/api/client'
import { authKey, isPrivateSessionQuery } from '../auth/hooks/useAuth'
import ForYouPage from './ForYouPage'
import { recommendationKey, recommendationOptions, refreshRecommendations, type RecommendationFeed } from './recommendations'
import { socialKey } from './social'
import { chooseSurprise } from './surprise'

const movie = { tmdb_id: 1, title: 'Fixture film', overview: null, poster_path: null, backdrop_path: null, release_date: null, tmdb_rating: 8, tmdb_vote_count: 500 }
const feed: RecommendationFeed = { data: { sections: [{ id: 'top', title: 'Top Picks for You', explanation: 'Selected from your movie interests.', movies: [movie] }] }, meta: { personalized: true, partial: false } }
const cache = () => new QueryClient({ defaultOptions: { queries: { retry: false, retryOnMount: false, gcTime: Infinity } } })
const render = (client: QueryClient) => renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter><ForYouPage /></MemoryRouter></QueryClientProvider>)
beforeEach(() => vi.restoreAllMocks())
it('selects only eligible feed movies, deduplicates sections, and avoids repeats across picks', () => {
  const second = { ...movie, tmdb_id: 2, title: 'Second fixture' }
  const results = { ...feed, data: { sections: [
    feed.data.sections[0], { ...feed.data.sections[0], id: 'related', movies: [movie, second] },
  ] } }
  const seen = new Set<number>()
  expect(chooseSurprise(results, seen, () => 0)?.movie).toBe(movie)
  expect(chooseSurprise(results, seen, () => 0)?.movie).toBe(second)
  expect(chooseSurprise(results, seen, () => 0)?.movie).toBe(movie)
  expect(chooseSurprise({ ...results, data: { sections: [] } }, seen)).toBeNull()
  const general = chooseSurprise({ ...results, meta: { personalized: false, partial: false } }, new Set(), () => 0)
  expect(general?.personalized).toBe(false)
  expect(general?.explanation).toContain('discovery')
})
it('renders owner-scoped Circle counts and keeps the main feed when Circle metadata fails', () => {
  const client = cache()
  const rendered = () => renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter><IsRestoringProvider value={true}><ForYouPage /></IsRestoringProvider></MemoryRouter></QueryClientProvider>)
  client.setQueryData(authKey, { id: 1, email_verified_at: '2026-01-01' })
  client.setQueryData(recommendationKey(1), feed)
  client.setQueryData(socialKey(2), { data: [{ movie, watched_by: 19 }], meta: { metadata_unavailable: false } })
  expect(rendered()).not.toContain('Watched by 19')
  client.setQueryData(socialKey(1), { data: [{ movie, watched_by: 3 }], meta: { metadata_unavailable: false } })
  expect(rendered()).toContain('Watched by 3 people you follow')
  client.setQueryData(socialKey(1), { data: [], meta: { metadata_unavailable: true } })
  expect(rendered()).toContain('Circle picks are temporarily unavailable')
  expect(rendered()).toContain('Top Picks for You')
})
it('uses an authenticated private owner query, cancellation, and bounded timeout', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: feed })
  const client = cache()
  await client.fetchQuery(recommendationOptions(1))
  await client.fetchQuery(recommendationOptions(1))
  expect(get).toHaveBeenCalledTimes(1)
  expect(get).toHaveBeenCalledWith('/api/v1/me/recommendations', expect.objectContaining({ timeout: 30_000, signal: expect.any(AbortSignal) }))
  expect(recommendationKey(1)).not.toEqual(recommendationKey(2))
  expect(isPrivateSessionQuery({ queryKey: recommendationKey(1) })).toBe(true)
  expect(recommendationOptions(0).enabled).toBe(false)
})
it('removes confirmed saved films from every section without touching other owners', async () => {
  const client = cache()
  client.setQueryData(recommendationKey(1), { ...feed, data: { sections: [...feed.data.sections, { ...feed.data.sections[0], id: 'genre' }] } })
  client.setQueryData(recommendationKey(2), feed)
  await refreshRecommendations(client, 1, 1)
  expect(client.getQueryData<RecommendationFeed>(recommendationKey(1))?.data.sections.every(section => section.movies.length === 0)).toBe(true)
  expect(client.getQueryData(recommendationKey(2))).toEqual(feed)
})
it('renders skeletons, honest cold start, sections and empty state', () => {
  const client = cache()
  client.setQueryData(authKey, { id: 1, username: 'fixture', email_verified_at: '2026-01-01' })
  expect(render(client)).toContain('Finding your next films')
  client.setQueryData(recommendationKey(1), feed)
  const html = render(client)
  expect(html).toContain('Top Picks for You')
  expect(html).toContain('Fixture film')
  expect(html).toContain('Mark Fixture film watched')
  client.setQueryData(recommendationKey(1), { ...feed, meta: { personalized: false, partial: false }, data: { sections: [{ ...feed.data.sections[0], title: 'Worth discovering' }] } })
  expect(render(client)).toContain('Start exploring')
  client.setQueryData(recommendationKey(1), { ...feed, data: { sections: [] } })
  expect(render(client)).toContain('No eligible films')
})
it('offers retry after failure instead of an endless skeleton', async () => {
  const client = cache()
  client.setQueryData(authKey, { id: 1, email_verified_at: '2026-01-01' })
  vi.spyOn(api, 'get').mockRejectedValue(new Error('offline'))
  await client.fetchQuery(recommendationOptions(1)).catch(() => {})
  expect(render(client)).toContain('Try again')
})

it('orders personal recommendation sections ahead of Circle and caps each reel', () => {
  const client = cache()
  client.setQueryData(authKey, { id: 1, email_verified_at: '2026-01-01' })
  const sections = ['watchlist', 'genre', 'creators', 'top', 'actor', 'loved'].map(id => ({
    ...feed.data.sections[0], id, title: id,
    movies: Array.from({ length: 13 }, (_, index) => ({ ...movie, tmdb_id: index + 1, title: id + '-' + index })),
  }))
  client.setQueryData(recommendationKey(1), { ...feed, data: { sections } })
  client.setQueryData(socialKey(1), { data: [{ movie, watched_by: 3 }], meta: { metadata_unavailable: false } })
  const html = render(client)
  const ids = ['recommendation-top', 'recommendation-loved', 'recommendation-genre', 'recommendation-actor', 'recommendation-creators', 'recommendation-watchlist', 'circle-title']
  expect(html).not.toContain('weather-picker-title')
  const positions = ids.map(id => html.indexOf('id="' + id + '"'))
  expect(positions.every(position => position >= 0)).toBe(true)
  expect(positions).toEqual([...positions].sort((a, b) => a - b))
  expect(html).toContain('View top-11')
  expect(html).not.toContain('View top-12')
  expect(html).toContain('View watchlist-11')
  expect(html).not.toContain('View watchlist-12')
})

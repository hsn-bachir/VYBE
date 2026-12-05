import { renderToStaticMarkup } from 'react-dom/server'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { expect, it, vi } from 'vitest'
import { api } from '../../lib/api/client'
import { authKey, isPrivateSessionQuery } from '../auth/hooks/useAuth'
import { WeatherSection, WeatherSuggestionResults } from './WeatherSection'
import { cityOptions, refreshWeatherSuggestions, weatherKey, weatherOptions, type WeatherSuggestions } from './weather'

const movie = { tmdb_id: 1, title: 'Rainy film', overview: null, poster_path: '/poster.jpg', backdrop_path: null, release_date: null, tmdb_rating: 7, tmdb_vote_count: 50 }
const suggestions: WeatherSuggestions = { data: { city: { id: 10, name: 'Beirut', label: 'Beirut, Lebanon' },
  weather: { condition: 'Rain', observed_at: '2026-11-26T12:15:00Z', reason: 'Drama and romance for a rainy day.', genres: [18, 10749] }, movies: [movie] },
meta: { attribution: 'Weather and geocoding: Open-Meteo; locations: GeoNames.' } }
const cache = () => new QueryClient({ defaultOptions: { queries: { retry: false, retryOnMount: false, gcTime: Infinity } } })
const render = (node: React.ReactNode) => renderToStaticMarkup(<QueryClientProvider client={cache()}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>)

it('scopes city and suggestion queries to the authenticated owner and sends only manual selection', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValueOnce({ data: { data: [{ id: 10, name: 'Beirut' }] } }).mockResolvedValueOnce({ data: suggestions })
  const client = cache()
  await client.fetchQuery(cityOptions(1, 'Beirut'))
  await client.fetchQuery(weatherOptions(1, 10))
  expect(get).toHaveBeenNthCalledWith(1, '/api/v1/me/weather/cities', expect.objectContaining({ params: { query: 'Beirut' }, signal: expect.any(AbortSignal) }))
  expect(get).toHaveBeenNthCalledWith(2, '/api/v1/me/weather/suggestions', expect.objectContaining({ params: { city_id: 10 }, signal: expect.any(AbortSignal) }))
  expect(weatherOptions(0, 10).enabled).toBe(false)
  expect(cityOptions(1, 'x').enabled).toBe(false)
  expect(weatherKey(1)).not.toEqual(weatherKey(2))
  expect(isPrivateSessionQuery({ queryKey: weatherKey(1) })).toBe(true)
  vi.restoreAllMocks()
})

it('removes saved movies from the owner weather section without touching other users', async () => {
  const client = cache()
  client.setQueryData(weatherOptions(1, 10).queryKey, suggestions)
  client.setQueryData(weatherOptions(2, 10).queryKey, suggestions)
  await refreshWeatherSuggestions(client, 1, 1)
  expect(client.getQueryData<WeatherSuggestions>(weatherOptions(1, 10).queryKey)?.data.movies).toEqual([])
  expect(client.getQueryData<WeatherSuggestions>(weatherOptions(2, 10).queryKey)?.data.movies).toEqual([movie])
})

it('shows manual city control, loading, error with retry, empty and populated weather states', () => {
  const client = cache()
  client.setQueryData(authKey, { id: 1, email_verified_at: '2026-01-01' })
  const picker = renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter><WeatherSection owner={1} /></MemoryRouter></QueryClientProvider>)
  expect(picker).toContain('Find cities')
  expect(picker).toContain('City')
  expect(picker).toContain('Use My Location')
  expect(picker).toContain('location is held for this session')
  expect(render(<WeatherSuggestionResults pending error={false} retry={() => {}} />)).toContain('Checking the weather for movie ideas')
  expect(render(<WeatherSuggestionResults pending={false} error retry={() => {}} />)).toContain('Try again')
  expect(render(<WeatherSuggestionResults pending={false} error={false} data={{ ...suggestions, data: { ...suggestions.data, movies: [] } }} retry={() => {}} />)).toContain('No weather picks this time')
  const populated = render(<WeatherSuggestionResults pending={false} error={false} data={suggestions} retry={() => {}} />)
  expect(populated).toContain('Inspired by the weather in Beirut')
  expect(populated).toContain('Rainy film')
  expect(populated).toContain('Open-Meteo')
  expect(populated).toContain('GeoNames')
  expect(populated).toContain('UTC')
})

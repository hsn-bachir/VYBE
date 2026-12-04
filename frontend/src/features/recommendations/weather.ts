import { queryOptions, type QueryClient } from '@tanstack/react-query'
import { api } from '../../lib/api/client'
import type { MovieSummary } from '../movies/types/movie.types'
import { requestDeviceResults, type DeviceCoordinates } from '../places/location'

export interface WeatherCity { id: number; name: string; country: string; region: string | null; label: string }
export interface WeatherSuggestions {
  data: { city: Pick<WeatherCity, 'name' | 'label'> & { id: number | null }; weather: { condition: string; observed_at: string; reason: string; genres: number[] }; movies: MovieSummary[] }
  meta: { attribution: string }
}
export const weatherKey = (owner: number) => ['library', owner, 'weather'] as const
export const cityOptions = (owner: number, query: string) => queryOptions({
  queryKey: [...weatherKey(owner), 'cities', query] as const,
  enabled: owner > 0 && query.length >= 2,
  staleTime: 60_000,
  retry: false,
  queryFn: async ({ signal }) => (await api.get<{ data: WeatherCity[] }>('/api/v1/me/weather/cities', { params: { query }, signal, timeout: 8_000 })).data.data,
})
export const weatherOptions = (owner: number, cityId: number, device?: DeviceCoordinates) => queryOptions({
  queryKey: [...weatherKey(owner), 'suggestions', device ?? cityId] as const,
  enabled: owner > 0 && (cityId > 0 || !!device),
  ...(device ? { gcTime: 0 } : {}),
  staleTime: 60_000,
  retry: false,
  queryFn: async ({ signal }) => device
    ? requestDeviceResults<WeatherSuggestions>('/api/v1/me/weather/suggestions', device, signal, 20_000)
    : (await api.get<WeatherSuggestions>('/api/v1/me/weather/suggestions', { params: { city_id: cityId }, signal, timeout: 20_000 })).data,
})
export async function refreshWeatherSuggestions(client: QueryClient, owner: number, exclude?: number) {
  const queryKey = weatherKey(owner)
  const suggestionsKey = [...queryKey, 'suggestions'] as const
  if (!client.getQueriesData({ queryKey: suggestionsKey }).length) return
  await client.cancelQueries({ queryKey })
  if (exclude) client.setQueriesData<WeatherSuggestions>({ queryKey: suggestionsKey }, old => old ? {
    ...old, data: { ...old.data, movies: old.data.movies.filter(movie => movie.tmdb_id !== exclude) },
  } : undefined)
  void client.invalidateQueries({ queryKey: suggestionsKey })
}

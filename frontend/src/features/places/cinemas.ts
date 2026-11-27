import { queryOptions } from '@tanstack/react-query'
import { api } from '../../lib/api/client'

export interface Cinema {
  id: string | null
  name: string
  address: string | null
  latitude: number
  longitude: number
  distance_m: number
}
export interface CinemaResponse {
  data: { city: { id: number; name: string; label: string }; cinemas: Cinema[] }
  meta: { radius_m: number; attribution: string }
}
export const cinemaSelectionKey = (cinema: Cinema): string =>
  cinema.id ?? `${cinema.name}:${cinema.latitude}:${cinema.longitude}`
export const cinemaKey = (owner: number, cityId: number) => ['library', owner, 'cinemas', cityId] as const
export const cinemaOptions = (owner: number, cityId: number) => queryOptions({
  queryKey: cinemaKey(owner, cityId),
  enabled: owner > 0 && cityId > 0,
  staleTime: 60_000,
  retry: false,
  queryFn: async ({ signal }) => (await api.get<CinemaResponse>('/api/v1/me/cinemas', {
    params: { city_id: cityId }, signal, timeout: 15_000,
  })).data,
})
export const cinemaMapOptions = (owner: number, cityId: number, enabled: boolean) => queryOptions({
  queryKey: [...cinemaKey(owner, cityId), 'map'] as const,
  enabled: owner > 0 && cityId > 0 && enabled,
  staleTime: 3600_000,
  retry: false,
  queryFn: async ({ signal }) => (await api.get<Blob>('/api/v1/me/cinemas/map', {
    params: { city_id: cityId }, responseType: 'blob', signal, timeout: 20_000,
  })).data,
})

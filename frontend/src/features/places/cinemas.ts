import { queryOptions } from '@tanstack/react-query'
import { api } from '../../lib/api/client'
import { requestDeviceResults, type DeviceCoordinates } from './location'

export interface Cinema {
  id: string | null
  name: string
  address: string | null
  latitude: number
  longitude: number
  distance_m: number
}
export interface CinemaResponse {
  data: { city: { id: number | null; name: string; label: string }; cinemas: Cinema[] }
  meta: { radius_m: number; attribution: string }
}
export const cinemaSelectionKey = (cinema: Cinema): string =>
  cinema.id ?? `${cinema.name}:${cinema.latitude}:${cinema.longitude}`
export const cinemaKey = (owner: number, location: number | DeviceCoordinates) => ['library', owner, 'cinemas', location] as const
export const cinemaOptions = (owner: number, cityId: number, device?: DeviceCoordinates) => queryOptions({
  queryKey: cinemaKey(owner, device ?? cityId),
  enabled: owner > 0 && (cityId > 0 || !!device),
  ...(device ? { gcTime: 0 } : {}),
  staleTime: 60_000,
  retry: false,
  queryFn: async ({ signal }) => device
    ? requestDeviceResults<CinemaResponse>('/api/v1/me/cinemas', device, signal, 15_000)
    : (await api.get<CinemaResponse>('/api/v1/me/cinemas', {
    params: { city_id: cityId }, signal, timeout: 15_000,
  })).data,
})
export const cinemaMapOptions = (owner: number, cityId: number, enabled: boolean, device?: DeviceCoordinates) => queryOptions({
  queryKey: [...cinemaKey(owner, device ?? cityId), 'map'] as const,
  enabled: owner > 0 && (cityId > 0 || !!device) && enabled,
  ...(device ? { gcTime: 0 } : {}),
  staleTime: 3600_000,
  retry: false,
  queryFn: async ({ signal }) => device
    ? requestDeviceResults<Blob>('/api/v1/me/cinemas/map', device, signal, 20_000, true)
    : (await api.get<Blob>('/api/v1/me/cinemas/map', {
    params: { city_id: cityId }, responseType: 'blob', signal, timeout: 20_000,
  })).data,
})

import type { Cinema } from './cinemas'

export function googleMapsUrls(cinema: Pick<Cinema, 'latitude' | 'longitude'>): { place: string; directions: string } | null {
  const { latitude, longitude } = cinema
  if (!Number.isFinite(latitude) || !Number.isFinite(longitude)
    || Math.abs(latitude) > 90 || Math.abs(longitude) > 180) return null

  const coordinates = `${latitude.toFixed(6)},${longitude.toFixed(6)}`
  const place = new URL('https://www.google.com/maps/search/')
  place.searchParams.set('api', '1')
  place.searchParams.set('query', coordinates)
  const directions = new URL('https://www.google.com/maps/dir/')
  directions.searchParams.set('api', '1')
  directions.searchParams.set('destination', coordinates)
  return { place: place.toString(), directions: directions.toString() }
}

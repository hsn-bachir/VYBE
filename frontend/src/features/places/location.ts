import { api } from '../../lib/api/client'
import type { WeatherCity } from '../recommendations/weather'

export type DeviceCoordinates = { latitude: number; longitude: number }
export type LocationSelection = { city: WeatherCity; device?: never } | { city?: never; device: DeviceCoordinates }
export type LocationStatus = 'idle' | 'pending' | 'denied' | 'unavailable'

export async function deviceLocation() {
  if (!window.isSecureContext || !navigator.geolocation) return { status: 'unavailable' } as const
  const permission = await navigator.permissions?.query({ name: 'geolocation' }).catch(() => undefined)
  if (permission?.state === 'denied') return { status: 'denied' } as const

  return new Promise<{ status: 'idle'; device: DeviceCoordinates } | { status: 'denied' | 'unavailable' }>(resolve => {
    const timeout = window.setTimeout(() => resolve({ status: 'unavailable' }), 8_000)
    navigator.geolocation.getCurrentPosition(({ coords }) => {
      window.clearTimeout(timeout)
      resolve({ status: 'idle', device: {
        latitude: Math.round(coords.latitude * 1000) / 1000,
        longitude: Math.round(coords.longitude * 1000) / 1000,
      } })
    }, error => {
      window.clearTimeout(timeout)
      resolve({ status: error.code === 1 ? 'denied' : 'unavailable' })
    }, { maximumAge: 300_000, timeout: 7_000 })
  })
}

export async function requestDeviceResults<T>(path: string, device: DeviceCoordinates, signal: AbortSignal, timeout: number, blob = false) {
  await api.get('/sanctum/csrf-cookie', { signal, timeout: 8_000 })
  return (await api.post<T>(path, device, { signal, timeout, ...(blob ? { responseType: 'blob' } : {}) })).data
}

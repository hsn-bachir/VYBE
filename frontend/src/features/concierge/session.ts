import { createContext, useContext } from 'react'
import type { WeatherCity } from '../recommendations/weather'
import type { LocationSelection, LocationStatus } from '../places/location'
import type { SurprisePick } from '../recommendations/surprise'

export const ConciergeSession = createContext<{
  selection: LocationSelection | null
  selectCity: (city: WeatherCity) => void
  requestDevice: (manual?: boolean) => void
  locationStatus: LocationStatus
  openConcierge: () => void
  canUseConcierge: boolean
  pickSurprise: () => Promise<SurprisePick | null>
}>({ selection: null, selectCity: () => {}, requestDevice: () => {}, locationStatus: 'idle', openConcierge: () => {}, canUseConcierge: false, pickSurprise: async () => null })

export function useConciergeSession() {
  return useContext(ConciergeSession)
}

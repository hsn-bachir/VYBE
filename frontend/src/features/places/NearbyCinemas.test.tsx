import { renderToStaticMarkup } from 'react-dom/server'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { expect, it, vi } from 'vitest'
import { api } from '../../lib/api/client'
import { isPrivateSessionQuery } from '../auth/hooks/useAuth'
import { CinemaChoiceList, CinemaMapView, CinemaResults, SelectedCinemaDetails } from './NearbyCinemasPage'
import { cinemaKey, cinemaMapOptions, cinemaOptions, cinemaSelectionKey, type CinemaResponse } from './cinemas'
import { googleMapsUrls } from './googleMapsUrls'

const result: CinemaResponse = { data: { city: { id: 12, name: 'Beirut', label: 'Beirut, Lebanon' }, cinemas: [
  { id: 'one', name: 'Cinema One', address: 'Beirut, Lebanon', latitude: 33.9, longitude: 35.5, distance_m: 1200 },
  { id: 'two', name: 'Cinema Two', address: null, latitude: 33.92, longitude: 35.51, distance_m: 3100 },
] }, meta: { radius_m: 12000, attribution: 'Geoapify and OpenStreetMap' } }
const client = () => new QueryClient({ defaultOptions: { queries: { retry: false, retryOnMount: false } } })
const render = (node: React.ReactNode) => renderToStaticMarkup(<QueryClientProvider client={client()}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>)

it('uses only Core with a selected city ID and owner scoped cache keys', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValueOnce({ data: result }).mockResolvedValueOnce({ data: new Blob(['image']) })
  const queryClient = client()
  await queryClient.fetchQuery(cinemaOptions(1, 12))
  await queryClient.fetchQuery(cinemaMapOptions(1, 12, true))
  expect(get).toHaveBeenNthCalledWith(1, '/api/v1/me/cinemas', expect.objectContaining({ params: { city_id: 12 }, signal: expect.any(AbortSignal) }))
  expect(get).toHaveBeenNthCalledWith(2, '/api/v1/me/cinemas/map', expect.objectContaining({ params: { city_id: 12 }, responseType: 'blob', signal: expect.any(AbortSignal) }))
  expect(cinemaOptions(0, 12).enabled).toBe(false)
  expect(cinemaMapOptions(1, 12, false).enabled).toBe(false)
  expect(cinemaKey(1, 12)).not.toEqual(cinemaKey(2, 12))
  expect(isPrivateSessionQuery({ queryKey: cinemaKey(1, 12) })).toBe(true)
  vi.restoreAllMocks()
})

it('renders a usable list independent of the map and required attribution', () => {
  const populated = render(<CinemaResults result={result} pending={false} error={false} invalid={false} retry={() => {}} owner={1} cityId={12} />)
  expect(populated).toContain('Cinemas near Beirut')
  expect(populated).toContain('Cinema One')
  expect(populated).toContain('1.2 km')
  expect(populated).not.toContain('cinema-selected-details')
  expect(populated).toContain('Geoapify')
  expect(populated).toContain('OpenStreetMap')
  expect(populated).not.toContain('geolocation')
  expect(render(<CinemaResults pending error={false} invalid={false} retry={() => {}} owner={1} cityId={12} />)).toContain('Finding cinemas')
  expect(render(<CinemaResults result={{ ...result, data: { ...result.data, cinemas: [] } }} pending={false} error={false} invalid={false} retry={() => {}} owner={1} cityId={12} />)).toContain('No cinemas found nearby')
  expect(render(<CinemaResults pending={false} error invalid={false} retry={() => {}} owner={1} cityId={12} />)).toContain('Try again')
  expect(render(<CinemaResults pending={false} error invalid={false} rateLimited retry={() => {}} owner={1} cityId={12} />)).toContain('rate limited')
  expect(render(<CinemaResults pending={false} error invalid retry={() => {}} owner={1} cityId={12} />)).toContain('City not found')
})

it('expands details directly below only the selected keyboard button and switches cinemas', () => {
  const cinemas = result.data.cinemas
  const firstKey = cinemaSelectionKey(cinemas[0])
  const secondKey = cinemaSelectionKey(cinemas[1])
  const choices: string[] = []
  const get = vi.spyOn(api, 'get')
  const element = CinemaChoiceList({ cinemas, selectedKey: firstKey, onSelect: key => choices.push(key) })
  const buttons = element.props.children.map((item: React.ReactElement<{ children: React.ReactElement[] }>) => item.props.children[0])
  buttons[1].props.onClick()
  expect(choices).toEqual([secondKey])
  buttons[0].props.onClick()
  expect(choices).toEqual([secondKey, firstKey])
  expect(get).not.toHaveBeenCalled()
  get.mockRestore()
  const firstSelected = render(<CinemaChoiceList cinemas={cinemas} selectedKey={firstKey} onSelect={() => {}} />)
  const secondSelected = render(<CinemaChoiceList cinemas={cinemas} selectedKey={secondKey} onSelect={() => {}} />)
  expect(firstSelected).toContain('type="button"')
  expect(firstSelected).toContain('aria-pressed="true"')
  expect(firstSelected).toContain('aria-expanded="true"')
  expect(firstSelected).toContain('aria-expanded="false"')
  expect(firstSelected).toContain('aria-controls="cinema-details-0"')
  expect(firstSelected).toContain('is-selected')
  expect(firstSelected).toContain('href="https://www.google.com/maps/search/')
  expect(firstSelected).toContain('href="https://www.google.com/maps/dir/')
  expect(firstSelected.indexOf('id="cinema-details-0"')).toBeGreaterThan(firstSelected.indexOf('Cinema One'))
  expect(firstSelected.indexOf('id="cinema-details-0"')).toBeLessThan(firstSelected.indexOf('Cinema Two'))
  expect(firstSelected).not.toContain('id="cinema-details-1"')
  expect(secondSelected).toContain('Cinema Two')
  expect(secondSelected).toContain('aria-pressed="true"')
  expect(secondSelected).toContain('aria-controls="cinema-details-1"')
  expect(secondSelected).toContain('destination=33.920000%2C35.510000')
  expect(secondSelected.indexOf('id="cinema-details-1"')).toBeGreaterThan(secondSelected.indexOf('Cinema Two'))
  expect(secondSelected).not.toContain('id="cinema-details-0"')
  expect((secondSelected.match(/aria-pressed="true"/g) ?? [])).toHaveLength(1)
  expect((secondSelected.match(/class="cinema-selected-details"/g) ?? [])).toHaveLength(1)
  expect(secondSelected).toContain('aria-labelledby="cinema-details-1-title"')
})

it('builds separate coordinate-only Google Maps actions for the selected venue', () => {
  const [first, second] = result.data.cinemas
  const firstUrls = googleMapsUrls(first)
  const secondUrls = googleMapsUrls(second)
  expect(firstUrls).not.toBeNull()
  expect(secondUrls).not.toBeNull()
  expect(firstUrls?.place).not.toBe(secondUrls?.place)
  expect(firstUrls?.directions).not.toBe(secondUrls?.directions)
  const place = new URL(firstUrls!.place)
  const directions = new URL(secondUrls!.directions)
  expect(place.origin).toBe('https://www.google.com')
  expect(place.pathname).toBe('/maps/search/')
  expect(place.search).toContain('query=33.900000%2C35.500000')
  expect(place.searchParams.get('api')).toBe('1')
  expect(place.searchParams.get('query')).toBe('33.900000,35.500000')
  expect(directions.pathname).toBe('/maps/dir/')
  expect(directions.searchParams.get('destination')).toBe('33.920000,35.510000')
  expect(directions.searchParams.has('origin')).toBe(false)
  expect(firstUrls!.place).not.toContain('apiKey')
  const selected = render(<SelectedCinemaDetails cinema={second} id="selected-test" />)
  expect(selected).toContain('Cinema Two')
  expect(selected).toContain('Address unavailable')
  expect(selected).toContain('3.1 km')
  expect(selected).toContain('Open in Google Maps')
  expect(selected).toContain('Get directions')
  expect(selected).toContain('target="_blank"')
  expect(selected).toContain('rel="noopener noreferrer"')
  expect(selected).toContain('new tab')
  expect(selected).toContain('destination=33.920000%2C35.510000')
})

it('suppresses external actions when venue coordinates are invalid', () => {
  for (const coordinates of [{ latitude: NaN, longitude: 35.5 }, { latitude: 91, longitude: 35.5 },
    { latitude: 33.9, longitude: Infinity }, { latitude: 33.9, longitude: -181 }]) {
    expect(googleMapsUrls(coordinates)).toBeNull()
  }
  const invalid = { ...result.data.cinemas[0], latitude: 91 }
  const selected = render(<SelectedCinemaDetails cinema={invalid} id="invalid-test" />)
  expect(selected).toContain('Map links are unavailable')
  expect(selected).not.toContain('href="https://www.google.com')
})

it('shows map loading, image, failure and retry without hiding list content', () => {
  expect(render(<CinemaMapView pending error={false} url={null} retry={() => {}} onImageError={() => {}} />)).toContain('Loading the map')
  const image = render(<CinemaMapView pending={false} error={false} url="blob:test" retry={() => {}} onImageError={() => {}} />)
  expect(image).toContain('Static overview map showing the listed cinema locations')
  expect(image).toContain('OpenMapTiles')
  const failed = render(<CinemaMapView pending={false} error url={null} retry={() => {}} onImageError={() => {}} />)
  expect(failed).toContain('cinema list is still ready')
  expect(failed).toContain('Retry map')
})

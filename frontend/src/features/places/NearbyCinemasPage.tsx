import { useEffect, useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { AxiosError } from 'axios'
import { useAuth } from '../auth/hooks/useAuth'
import { useLibraryAccessError } from '../library/hooks/useLibrary'
import { Button } from '../../components/ui/Button'
import { MovieState } from '../movies/components/MovieState'
import { LocationPicker } from './LocationPicker'
import type { DeviceCoordinates } from './location'
import { cinemaMapOptions, cinemaOptions, cinemaSelectionKey, type Cinema, type CinemaResponse } from './cinemas'
import { useConciergeSession } from '../concierge/session'
import { googleMapsUrls } from './googleMapsUrls'
import './nearbyCinemas.css'
import { DiscoverTabs } from '../../layouts/DiscoveryHubs'

export function CinemaMapView({ pending, error, url, retry, onImageError }: {
  pending: boolean; error: boolean; url: string | null; retry: () => void; onImageError: () => void
}) {
  return <section className="cinema-map" aria-labelledby="cinema-map-title">
    <h2 id="cinema-map-title">Cinema map</h2>
    {pending ? <p role="status">Loading the map…</p>
      : error ? <div role="status"><p>The map is unavailable. The cinema list is still ready to use.</p><Button className="ghost" onClick={retry}>Retry map</Button></div>
        : url ? <img src={url} alt="Static overview map showing the listed cinema locations" onError={onImageError} /> : null}
    <p className="cinema-map-note">This map is a static overview. Select a cinema in the list to see its details and map links.</p>
    <p className="cinema-credits">Powered by <a href="https://www.geoapify.com/" target="_blank" rel="noreferrer">Geoapify</a> · <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer">© OpenStreetMap contributors</a> · <a href="https://openmaptiles.org/" target="_blank" rel="noreferrer">© OpenMapTiles</a></p>
  </section>
}

export function CinemaChoiceList({ cinemas, selectedKey, onSelect, origin = 'the city centre' }: {
  cinemas: Cinema[]; selectedKey: string | null; onSelect: (key: string) => void; origin?: string
}) {
  return <ol className="cinema-list" aria-label="Nearby cinema choices">{cinemas.map((cinema, index) => {
    const key = cinemaSelectionKey(cinema)
    const selected = key === selectedKey
    const detailsId = `cinema-details-${index}`
    return <li key={key}><button type="button" className={`cinema-card${selected ? ' is-selected' : ''}`}
      aria-pressed={selected} aria-expanded={selected} aria-controls={selected ? detailsId : undefined} onClick={() => onSelect(key)}>
      <span className="cinema-card-copy"><strong>{cinema.name}</strong>
        {cinema.address && <span>{cinema.address}</span>}
        <span>{(cinema.distance_m / 1000).toFixed(1)} km from {origin}</span></span>
      <span className="cinema-card-action" aria-hidden="true">{selected ? 'Selected' : 'View details'}</span>
    </button>{selected && <SelectedCinemaDetails cinema={cinema} id={detailsId} origin={origin} />}</li>
  })}</ol>
}

export function SelectedCinemaDetails({ cinema, id, origin = 'the city centre' }: { cinema: Cinema; id: string; origin?: string }) {
  const urls = googleMapsUrls(cinema)
  return <section id={id} className="cinema-selected-details" aria-labelledby={`${id}-title`}>
    <p className="eyebrow">Selected cinema</p>
    <h3 id={`${id}-title`}>{cinema.name}</h3>
    <p>{cinema.address ?? 'Address unavailable'}</p>
    <p>{(cinema.distance_m / 1000).toFixed(1)} km from {origin}</p>
    {urls ? <div className="cinema-external-actions">
      <a className="button" href={urls.place} target="_blank" rel="noopener noreferrer" aria-label={`Open ${cinema.name} in Google Maps (new tab)`}>Open in Google Maps ↗</a>
      <a className="button ghost" href={urls.directions} target="_blank" rel="noopener noreferrer" aria-label={`Get directions to ${cinema.name} in Google Maps (new tab)`}>Get directions ↗</a>
    </div> : <p role="status">Map links are unavailable for this venue.</p>}
    <p className="cinema-location-note">VYBE sends only the venue coordinates. Google Maps may offer to use your location for directions.</p>
  </section>
}

function CinemaMap({ owner, cityId, device }: { owner: number; cityId: number; device?: DeviceCoordinates }) {
  const map = useQuery(cinemaMapOptions(owner, cityId, true, device))
  const url = useMemo(() => map.data && typeof URL.createObjectURL === 'function' ? URL.createObjectURL(map.data) : null, [map.data])
  const [failedUrl, setFailedUrl] = useState<string | null>(null)
  useEffect(() => () => { if (url) URL.revokeObjectURL(url) }, [url])
  return <CinemaMapView pending={map.isPending} error={map.isError || !!url && failedUrl === url} url={url}
    retry={() => { setFailedUrl(null); void map.refetch() }} onImageError={() => setFailedUrl(url)} />
}

export function CinemaResults({ result, pending, error, invalid, rateLimited, retry, owner, cityId, device }: {
  result?: CinemaResponse; pending: boolean; error: boolean; invalid: boolean; rateLimited?: boolean
  retry: () => void; owner: number; cityId: number; device?: DeviceCoordinates
}) {
  const [selectedKey, setSelectedKey] = useState<string | null>(null)
  if (pending) return <p role="status">Finding cinemas nearby…</p>
  if (error) return <MovieState title={invalid ? 'City not found.' : 'Cinema search is unavailable.'} retry={retry}>
    {invalid ? 'Choose another city from the search results.' : rateLimited ? 'The places provider is rate limited. Please try again later.' : 'The places provider may be unavailable. Please try again later.'}
  </MovieState>
  if (!result) return null
  const { city, cinemas } = result.data
  const origin = city.id === null ? 'your approximate device location' : 'the city centre'
  return <section className="cinema-results" aria-labelledby="cinema-results-title">
    <div className="section-heading"><div><p className="eyebrow">Nearby places</p><h2 id="cinema-results-title">Cinemas near {city.name}<span className="accent-period">.</span></h2>
      <p>Within {Math.round(result.meta.radius_m / 1000)} km of {origin}. Check with the venue before visiting.</p></div></div>
    {cinemas.length ? <div className="cinema-results-grid"><div className="cinema-list-column">
      <CinemaChoiceList cinemas={cinemas} selectedKey={selectedKey} onSelect={setSelectedKey} origin={origin} />
    </div><CinemaMap owner={owner} cityId={cityId} device={device} /></div>
      : <MovieState title="No cinemas found nearby.">Try a different city. Some venues may not yet be in the places data.</MovieState>}
    <p className="cinema-credits">Cinema data: <a href="https://www.geoapify.com/" target="_blank" rel="noreferrer">Geoapify</a> and <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer">© OpenStreetMap contributors</a>.</p>
  </section>
}

function NearbyCinemasContent({ owner }: { owner: number }) {
  const { selection } = useConciergeSession()
  const cityId = selection?.city?.id ?? 0
  const device = selection?.device
  const cinemas = useQuery(cinemaOptions(owner, cityId, device))
  useLibraryAccessError(cinemas.error, owner)
  const invalid = cinemas.error instanceof AxiosError && cinemas.error.response?.status === 404
  const rateLimited = cinemas.error instanceof AxiosError && cinemas.error.response?.status === 429
  return <div className="nearby-cinemas-page">
    <header className="hub-heading cinema-intro"><h1>Nearby Cinemas<span className="accent-period">.</span></h1>
      <p>Find a cinema near you or explore venues in another city.</p></header>
    <DiscoverTabs />
    <LocationPicker owner={owner} />
    <p className="cinema-credits">City search: <a href="https://open-meteo.com/" target="_blank" rel="noreferrer">Open-Meteo</a> and <a href="https://www.geonames.org/" target="_blank" rel="noreferrer">GeoNames</a>.</p>
    {selection && <CinemaResults key={device ? JSON.stringify(device) : cityId} result={cinemas.data} pending={cinemas.isPending}
      error={cinemas.isError} invalid={invalid} rateLimited={rateLimited} retry={() => void cinemas.refetch()} owner={owner} cityId={cityId} device={device} />}
  </div>
}

export default function NearbyCinemasPage() {
  const auth = useAuth()
  const owner = auth.data?.id ?? 0
  return <NearbyCinemasContent key={owner} owner={owner} />
}

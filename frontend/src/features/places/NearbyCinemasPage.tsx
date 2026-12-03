import { useEffect, useMemo, useState, type FormEvent } from 'react'
import { useQuery } from '@tanstack/react-query'
import { AxiosError } from 'axios'
import { useAuth } from '../auth/hooks/useAuth'
import { useLibraryAccessError } from '../library/hooks/useLibrary'
import { Button } from '../../components/ui/Button'
import { Input } from '../../components/ui/Input'
import { MovieState } from '../movies/components/MovieState'
import { cityOptions, type WeatherCity } from '../recommendations/weather'
import { cinemaMapOptions, cinemaOptions, cinemaSelectionKey, type Cinema, type CinemaResponse } from './cinemas'
import { googleMapsUrls } from './googleMapsUrls'
import './nearbyCinemas.css'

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

export function CinemaChoiceList({ cinemas, selectedKey, onSelect }: {
  cinemas: Cinema[]; selectedKey: string | null; onSelect: (key: string) => void
}) {
  return <ol className="cinema-list" aria-label="Nearby cinema choices">{cinemas.map((cinema, index) => {
    const key = cinemaSelectionKey(cinema)
    const selected = key === selectedKey
    const detailsId = `cinema-details-${index}`
    return <li key={key}><button type="button" className={`cinema-card${selected ? ' is-selected' : ''}`}
      aria-pressed={selected} aria-expanded={selected} aria-controls={selected ? detailsId : undefined} onClick={() => onSelect(key)}>
      <span className="cinema-number" aria-hidden="true">{String(index + 1).padStart(2, '0')}</span>
      <span className="cinema-card-copy"><strong>{cinema.name}</strong>
        {cinema.address && <span>{cinema.address}</span>}
        <span>{(cinema.distance_m / 1000).toFixed(1)} km from the city centre</span></span>
      <span className="cinema-card-action" aria-hidden="true">{selected ? 'Selected' : 'View details'}</span>
    </button>{selected && <SelectedCinemaDetails cinema={cinema} id={detailsId} />}</li>
  })}</ol>
}

export function SelectedCinemaDetails({ cinema, id }: { cinema: Cinema; id: string }) {
  const urls = googleMapsUrls(cinema)
  return <section id={id} className="cinema-selected-details" aria-labelledby={`${id}-title`}>
    <p className="eyebrow">Selected cinema</p>
    <h3 id={`${id}-title`}>{cinema.name}</h3>
    <p>{cinema.address ?? 'Address unavailable'}</p>
    <p>{(cinema.distance_m / 1000).toFixed(1)} km from the city centre</p>
    {urls ? <div className="cinema-external-actions">
      <a className="button" href={urls.place} target="_blank" rel="noopener noreferrer" aria-label={`Open ${cinema.name} in Google Maps (new tab)`}>Open in Google Maps ↗</a>
      <a className="button ghost" href={urls.directions} target="_blank" rel="noopener noreferrer" aria-label={`Get directions to ${cinema.name} in Google Maps (new tab)`}>Get directions ↗</a>
    </div> : <p role="status">Map links are unavailable for this venue.</p>}
    <p className="cinema-location-note">VYBE sends only the venue coordinates. Google Maps may offer to use your location for directions.</p>
  </section>
}

function CinemaMap({ owner, cityId }: { owner: number; cityId: number }) {
  const map = useQuery(cinemaMapOptions(owner, cityId, true))
  const url = useMemo(() => map.data && typeof URL.createObjectURL === 'function' ? URL.createObjectURL(map.data) : null, [map.data])
  const [failedUrl, setFailedUrl] = useState<string | null>(null)
  useEffect(() => () => { if (url) URL.revokeObjectURL(url) }, [url])
  return <CinemaMapView pending={map.isPending} error={map.isError || !!url && failedUrl === url} url={url}
    retry={() => { setFailedUrl(null); void map.refetch() }} onImageError={() => setFailedUrl(url)} />
}

export function CinemaResults({ result, pending, error, invalid, rateLimited, retry, owner, cityId }: {
  result?: CinemaResponse; pending: boolean; error: boolean; invalid: boolean; rateLimited?: boolean
  retry: () => void; owner: number; cityId: number
}) {
  const [selectedKey, setSelectedKey] = useState<string | null>(null)
  if (pending) return <p role="status">Finding cinemas near your selected city…</p>
  if (error) return <MovieState title={invalid ? 'City not found.' : 'Cinema search is unavailable.'} retry={retry}>
    {invalid ? 'Choose another city from the search results.' : rateLimited ? 'The places provider is rate limited. Please try again later.' : 'The places provider may be unavailable. Please try again later.'}
  </MovieState>
  if (!result) return null
  const { city, cinemas } = result.data
  return <section className="cinema-results" aria-labelledby="cinema-results-title">
    <div className="section-heading"><div><p className="eyebrow">Nearby places</p><h2 id="cinema-results-title">Cinemas near {city.name}<span className="accent-period">.</span></h2>
      <p>Within {Math.round(result.meta.radius_m / 1000)} km of the city centre. Listings may be incomplete; check with a venue before visiting.</p></div></div>
    {cinemas.length ? <div className="cinema-results-grid"><div className="cinema-list-column">
      <CinemaChoiceList cinemas={cinemas} selectedKey={selectedKey} onSelect={setSelectedKey} />
    </div><CinemaMap owner={owner} cityId={cityId} /></div>
      : <MovieState title="No cinemas found nearby.">Try a different city. Some venues may not yet be in the places data.</MovieState>}
    <p className="cinema-credits">Cinema data: <a href="https://www.geoapify.com/" target="_blank" rel="noreferrer">Geoapify</a> and <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer">© OpenStreetMap contributors</a>.</p>
  </section>
}

function NearbyCinemasContent({ owner }: { owner: number }) {
  const [input, setInput] = useState('')
  const [submitted, setSubmitted] = useState('')
  const [city, setCity] = useState<WeatherCity | null>(null)
  const cities = useQuery(cityOptions(owner, submitted))
  const cinemas = useQuery(cinemaOptions(owner, city?.id ?? 0))
  useLibraryAccessError(cinemas.error, owner)
  function search(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const query = input.trim()
    if (query.length < 2 || query.length > 80) return
    setCity(null)
    setSubmitted(query)
  }
  const invalid = cinemas.error instanceof AxiosError && cinemas.error.response?.status === 404
  const rateLimited = cinemas.error instanceof AxiosError && cinemas.error.response?.status === 429
  return <div className="nearby-cinemas-page">
    <header className="cinema-intro"><p className="eyebrow">Around town</p><h1>Nearby Cinemas<span className="accent-period">.</span></h1>
      <p>Choose a city to discover places to watch a film. Search is manual, and your city is not saved to your profile.</p></header>
    <form className="cinema-search" onSubmit={search} role="search"><Input id="cinema-city" label="City" value={input} onChange={event => setInput(event.target.value)} minLength={2} maxLength={80} autoComplete="off" placeholder="e.g. Beirut" />
      <Button type="submit" disabled={owner === 0 || input.trim().length < 2}>Find cities</Button></form>
    {submitted && !city && <div className="cinema-city-results" aria-live="polite">
      {cities.isPending ? <p role="status">Finding cities…</p> : cities.isError ? <MovieState title="City search is unavailable." retry={() => void cities.refetch()}>Please try again in a moment.</MovieState>
        : cities.data?.length ? <><p>Choose a city:</p><ul>{cities.data.map(option => <li key={option.id}><button type="button" onClick={() => setCity(option)}>{option.label}</button></li>)}</ul></>
          : <p role="status">No matching cities found. Try a fuller name.</p>}
    </div>}
    <p className="cinema-credits">City search: <a href="https://open-meteo.com/" target="_blank" rel="noreferrer">Open-Meteo</a> and <a href="https://www.geonames.org/" target="_blank" rel="noreferrer">GeoNames</a>.</p>
    {city && <CinemaResults key={city.id} result={cinemas.data} pending={cinemas.isPending} error={cinemas.isError} invalid={invalid} rateLimited={rateLimited} retry={() => void cinemas.refetch()} owner={owner} cityId={city.id} />}
  </div>
}

export default function NearbyCinemasPage() {
  const auth = useAuth()
  const owner = auth.data?.id ?? 0
  return <NearbyCinemasContent key={owner} owner={owner} />
}

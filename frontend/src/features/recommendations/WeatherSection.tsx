import { useQuery } from '@tanstack/react-query'
import { Button } from '../../components/ui/Button'
import { useAuth } from '../auth/hooks/useAuth'
import { useLibraryAccessError } from '../library/hooks/useLibrary'
import { MovieCarousel, MovieCarouselSkeleton } from '../movies/components/MovieCarousel'
import { MovieState } from '../movies/components/MovieState'
import { useConciergeSession } from '../concierge/session'
import { LocationPicker } from '../places/LocationPicker'
import { weatherOptions, type WeatherSuggestions } from './weather'
import './recommendations.css'
import { DiscoverTabs } from '../../layouts/DiscoveryHubs'

export function WeatherSuggestionResults({ data, pending, error, retry }: {
  data?: WeatherSuggestions; pending: boolean; error: boolean; retry: () => void
}) {
  if (pending) return <MovieCarouselSkeleton label="Checking the weather for movie ideas" />
  if (error) return <MovieState title="The weather picks are taking a moment." retry={retry}>Try again or choose another location.</MovieState>
  if (!data) return null
  const { city, weather, movies } = data.data
  const observed = new Date(weather.observed_at)
  return <section className="movie-section recommendation-section weather-results" aria-labelledby="weather-title">
    <div className="section-heading"><div><h2 id="weather-title">{city.id === null ? 'Inspired by the weather near you' : 'Inspired by the weather in ' + city.name}<span className="accent-period">.</span></h2>
      <p>{weather.condition} · {weather.reason} Observed {Number.isNaN(observed.valueOf()) ? weather.observed_at : `${observed.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' })} UTC`}.</p>
      <p className="weather-attribution">Weather: <a href="https://open-meteo.com/" target="_blank" rel="noreferrer">Open-Meteo</a> · Location data: <a href="https://www.geonames.org/" target="_blank" rel="noreferrer">GeoNames</a>. Genre pairing is VYBE editorial.</p>
    </div></div>
    {movies.length ? <MovieCarousel movies={movies.slice(0, 6)} label={'Weather picks for ' + city.name} /> : <MovieState title="No weather picks this time.">All matching films may already be in your library. Try another city later.</MovieState>}
  </section>
}

export function WeatherSection({ owner }: { owner: number }) {
  const shared = useConciergeSession()
  const { selection } = shared
  const suggestions = useQuery(weatherOptions(owner, selection?.city?.id ?? 0, selection?.device))
  useLibraryAccessError(suggestions.error, owner)
  return <section className="weather-picker" aria-labelledby="weather-picker-title">
    <header className="hub-heading"><h1 id="weather-picker-title">Weather Picks<span className="accent-period">.</span></h1>
      <p>Find a film for the forecast. Your location is held for this session.</p></header>
    <DiscoverTabs />
    <LocationPicker owner={owner} />
    {selection && <WeatherSuggestionResults data={suggestions.data} pending={suggestions.isPending} error={suggestions.isError} retry={() => void suggestions.refetch()} />}
    {selection && shared.canUseConcierge && <Button type="button" className="compact ghost" onClick={shared.openConcierge}>Ask Concierge about the weather</Button>}
  </section>
}

export default function WeatherPicksPage() {
  const owner = useAuth().data?.id ?? 0
  return <WeatherSection key={owner} owner={owner} />
}

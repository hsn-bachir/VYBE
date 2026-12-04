import { useState, type FormEvent } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Button } from '../../components/ui/Button'
import { Input } from '../../components/ui/Input'
import { MovieGrid, MovieGridSkeleton } from '../movies/components/MovieGrid'
import { MovieState } from '../movies/components/MovieState'
import { cityOptions, weatherOptions, type WeatherCity, type WeatherSuggestions } from './weather'

export function WeatherSuggestionResults({ data, pending, error, retry }: {
  data?: WeatherSuggestions; pending: boolean; error: boolean; retry: () => void
}) {
  if (pending) return <MovieGridSkeleton count={6} label="Checking the weather for movie ideas" />
  if (error) return <MovieState title="The weather picks are taking a moment." retry={retry}>Could not load these picks. Your other recommendations are still available.</MovieState>
  if (!data) return null
  const { city, weather, movies } = data.data
  const observed = new Date(weather.observed_at)
  return <section className="movie-section recommendation-section weather-results" aria-labelledby="weather-title">
    <div className="section-heading"><div><p className="eyebrow">An optional change of scene</p><h2 id="weather-title">Inspired by the weather in {city.name}<span className="accent-period">.</span></h2>
      <p>{weather.condition} · {weather.reason} Observed {Number.isNaN(observed.valueOf()) ? weather.observed_at : `${observed.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' })} UTC`}.</p>
      <p className="weather-attribution">Weather: <a href="https://open-meteo.com/" target="_blank" rel="noreferrer">Open-Meteo</a> · Location data: <a href="https://www.geonames.org/" target="_blank" rel="noreferrer">GeoNames</a>. Genre pairing is VYBE editorial.</p>
    </div></div>
    {movies.length ? <MovieGrid movies={movies} /> : <MovieState title="No weather picks this time.">All matching films may already be in your library. Try another city later.</MovieState>}
  </section>
}

export function WeatherSection({ owner }: { owner: number }) {
  const [input, setInput] = useState('')
  const [submitted, setSubmitted] = useState('')
  const [city, setCity] = useState<WeatherCity | null>(null)
  const cities = useQuery(cityOptions(owner, submitted))
  const suggestions = useQuery(weatherOptions(owner, city?.id ?? 0))
  function search(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const query = input.trim()
    if (query.length < 2 || query.length > 80) return
    setCity(null)
    setSubmitted(query)
  }
  return <section className="weather-picker" aria-labelledby="weather-picker-title">
    <div className="section-heading"><div><p className="eyebrow">Weather and movies</p><h2 id="weather-picker-title">Find a film for the forecast<span className="accent-period">.</span></h2>
      <p>Search for a city to see optional movie ideas inspired by its current weather. Your location is not saved to your profile.</p></div></div>
    <form className="weather-search" onSubmit={search} role="search">
      <Input id="weather-city" label="City" value={input} onChange={event => setInput(event.target.value)} minLength={2} maxLength={80} autoComplete="off" placeholder="e.g. Beirut" />
      <Button type="submit" disabled={owner === 0 || input.trim().length < 2}>Find cities</Button>
    </form>
    {submitted && !city && <div className="weather-city-results" aria-live="polite">
      {cities.isPending ? <p role="status">Finding cities…</p> : cities.isError ? <MovieState title="City search is unavailable." retry={() => void cities.refetch()}>Please try again in a moment.</MovieState>
        : cities.data?.length ? <><p>Choose a city:</p><ul>{cities.data.map(option => <li key={option.id}><button type="button" onClick={() => setCity(option)}>{option.label}</button></li>)}</ul></>
          : <p role="status">No matching cities found. Try a fuller name.</p>}
    </div>}
    {city && <WeatherSuggestionResults data={suggestions.data} pending={suggestions.isPending} error={suggestions.isError} retry={() => void suggestions.refetch()} />}
    {city && suggestions.data && <Link className="text-link" to="/concierge" state={{ conciergeCity: { owner, id: city.id, name: city.name } }}>Use this weather in AI Concierge ↗</Link>}
  </section>
}

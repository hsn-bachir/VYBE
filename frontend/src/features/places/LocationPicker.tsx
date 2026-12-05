import { useEffect, useId, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Button } from '../../components/ui/Button'
import { Input } from '../../components/ui/Input'
import { useConciergeSession } from '../concierge/session'
import { MovieState } from '../movies/components/MovieState'
import { cityOptions } from '../recommendations/weather'
import { DiscoverSearchPanel } from '../movies/components/DiscoverSearchPanel'

export function LocationPicker({ owner, description }: { owner: number; description?: string }) {
  const id = useId()
  const [input, setInput] = useState('')
  const [submitted, setSubmitted] = useState('')
  const { selection, selectCity, requestDevice, locationStatus } = useConciergeSession()
  const cities = useQuery(cityOptions(owner, submitted))
  useEffect(() => {
    if (owner > 0 && !selection) requestDevice()
  }, [owner, requestDevice, selection])

  return <section className="discover-intro" aria-label="Choose a location">
    <DiscoverSearchPanel className="location-picker" caption="SET THE SCENE" label="City search">
    <form className="location-search" aria-label="Find a location" role="search" onSubmit={event => {
      event.preventDefault()
      const query = input.trim()
      if (query.length >= 2 && query.length <= 80) setSubmitted(query)
    }}>
      <Input id={id} label="City" value={input} onChange={event => setInput(event.target.value)}
        minLength={2} maxLength={80} autoComplete="off" placeholder="e.g. Beirut" />
      <Button type="submit" disabled={!owner || input.trim().length < 2}>Find cities</Button>
      <Button type="button" className="ghost" disabled={!owner || locationStatus === 'pending' || locationStatus === 'denied'}
        onClick={() => { setSubmitted(''); requestDevice(true) }}>Use My Location</Button>
    </form>
    <p className="location-status" role="status">
      {locationStatus === 'pending' ? 'Checking your location… You can also search for a city.'
        : locationStatus === 'denied' ? 'Location permission is blocked. Search for a city instead.'
          : locationStatus === 'unavailable' ? 'Your location is unavailable. You can search for a city.'
            : selection?.device ? 'Using your approximate device location.'
              : selection?.city ? 'Using the city centre of ' + selection.city.label + '.'
                : 'Use your device location or search for a city.'}
    </p>
    {description && <p className="search-hint">{description}</p>}
    {submitted && <div className="location-choices" aria-live="polite">
      {cities.isPending ? <p>Finding cities…</p>
        : cities.isError ? <MovieState title="City search is unavailable." retry={() => void cities.refetch()}>Please try again in a moment.</MovieState>
          : cities.data?.length ? <ul aria-label="Matching cities">{cities.data.map(city =>
            <li key={city.id}><Button type="button" className="ghost" onClick={() => { setSubmitted(''); selectCity(city) }}>{city.label}</Button></li>
          )}</ul> : <p>No matching cities found. Try a fuller name.</p>}
    </div>}
    </DiscoverSearchPanel>
  </section>
}

import { lazy, Suspense, useCallback, useEffect, useRef, useState, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { Navigate, useLocation } from 'react-router-dom'
import { useQueryClient } from '@tanstack/react-query'
import symbol from '../../assets/symbol.svg'
import type { WeatherCity } from '../recommendations/weather'
import { deviceLocation, type LocationSelection, type LocationStatus } from '../places/location'
import { ConciergeSession } from './session'
import { authKey } from '../auth/hooks/useAuth'
import type { User } from '../auth/types/auth.types'
import { recommendationOptions } from '../recommendations/recommendations'
import { chooseSurprise } from '../recommendations/surprise'
import { validMovieId } from '../movies/hooks/useMovies'
import './concierge.css'

const Conversation = lazy(() => import('./ConciergePage'))

export function ConciergeDock({ owner, eligible, children }: { owner: number; eligible: boolean; children: ReactNode }) {
  const [selection, setSelection] = useState<LocationSelection | null>(null)
  const [locationStatus, setLocationStatus] = useState<LocationStatus>('idle')
  const locationAttempt = useRef({ attempted: false, id: 0, status: 'idle' as LocationStatus })
  const selectCity = useCallback((city: WeatherCity) => {
    const attempt = locationAttempt.current
    attempt.id++
    if (attempt.status === 'pending') {
      attempt.status = 'idle'
      setLocationStatus('idle')
    }
    setSelection({ city })
  }, [])
  const requestDevice = useCallback((manual = false) => {
    const attempt = locationAttempt.current
    if (!eligible || attempt.status === 'pending' || attempt.status === 'denied' || (!manual && attempt.attempted)) return
    attempt.attempted = true
    const id = ++attempt.id
    attempt.status = 'pending'
    setLocationStatus('pending')
    void deviceLocation().then(result => {
      if (attempt.id !== id) return
      attempt.status = result.status
      setLocationStatus(result.status)
      if (result.status === 'idle') setSelection({ device: result.device })
    }).catch(() => {
      if (attempt.id !== id) return
      attempt.status = 'unavailable'
      setLocationStatus('unavailable')
    })
  }, [eligible])
  const [open, setOpen] = useState(false)
  const [started, setStarted] = useState(false)
  const launcher = useRef<HTMLButtonElement>(null)
  const dock = useRef<HTMLDivElement>(null)
  const cancelVoice = useRef<(() => void) | null>(null)
  const location = useLocation()
  const client = useQueryClient()
  const previousSurprises = useRef(new Set<number>())
  const activeMovie = /^\/movies\/([1-9]\d*)\/?$/.exec(location.pathname)?.[1] ?? ''
  async function pickSurprise() {
    if (!eligible || client.getQueryData<User | null>(authKey)?.id !== owner) return null
    const feed = await client.fetchQuery(recommendationOptions(owner))
    if (client.getQueryData<User | null>(authKey)?.id !== owner) return null
    return chooseSurprise(feed, previousSurprises.current)
  }
  const deepLink = location.state?.openConcierge === true
  const consumed = useRef<string | null>(null)
  function openConcierge() {
    if (!eligible) return
    setStarted(true)
    setOpen(true)
  }
  function close() {
    cancelVoice.current?.()
    setOpen(false)
    dock.current?.removeAttribute('data-keyboard')
    launcher.current?.focus()
  }
  useEffect(() => {
    if (eligible && deepLink && consumed.current !== location.key) {
      consumed.current = location.key
      setStarted(true)
      setOpen(true)
    }
  }, [eligible, deepLink, location.key])
  useEffect(() => {
    const viewport = window.visualViewport
    const element = dock.current
    if (!open || !viewport || !element) return
    const update = () => {
      const keyboard = Math.max(0, window.innerHeight - viewport.height - viewport.offsetTop)
      element.style.setProperty('--concierge-viewport', viewport.height + 'px')
      element.style.setProperty('--concierge-keyboard', keyboard + 'px')
      element.toggleAttribute('data-keyboard', keyboard > 100)
    }
    update()
    viewport.addEventListener('resize', update)
    viewport.addEventListener('scroll', update)
    return () => {
      viewport.removeEventListener('resize', update)
      viewport.removeEventListener('scroll', update)
      element.style.removeProperty('--concierge-viewport')
      element.style.removeProperty('--concierge-keyboard')
      element.removeAttribute('data-keyboard')
    }
  }, [open])

  return <ConciergeSession.Provider value={{ selection, selectCity, requestDevice, locationStatus, openConcierge, canUseConcierge: eligible, pickSurprise }}>
    {children}
    {eligible && typeof document !== 'undefined' && createPortal(<div ref={dock} className="concierge-dock">
      {started && <section id="concierge-panel" className="concierge-panel" role="dialog" aria-label="VYBE Concierge" hidden={!open}
        onKeyDown={event => { if (event.key === 'Escape') { event.stopPropagation(); close() } }}>
        <Suspense fallback={<p role="status">Opening Concierge…</p>}>
          <Conversation owner={owner} selection={selection} open={open} onClose={close} cancelVoice={cancelVoice} movieId={validMovieId(activeMovie) ? activeMovie : ''} />
        </Suspense>
      </section>}
      <button ref={launcher} type="button" className="concierge-launcher" title={open ? 'Minimize VYBE Concierge' : 'Open VYBE Concierge'}
        aria-label={open ? 'Minimize VYBE Concierge' : 'Open VYBE Concierge'} aria-expanded={open} aria-controls={started ? 'concierge-panel' : undefined}
        onClick={open ? close : openConcierge}><img src={symbol} alt="" /></button>
    </div>, document.body)}
  </ConciergeSession.Provider>
}

export function LegacyConcierge() {
  return <Navigate to="/for-you" replace state={{ openConcierge: true }} />
}

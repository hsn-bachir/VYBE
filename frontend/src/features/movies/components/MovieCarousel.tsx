import { useId, useLayoutEffect, useRef, useState, type ReactNode } from 'react'
import { useReducedMotion } from '../hooks/useMotionPreference'
import { MovieCard } from './MovieCard'
import type { MovieSummary } from '../types/movie.types'
import './movie-carousel.css'

export function MovieCarousel({ movies, label, actions }: {
  movies: MovieSummary[]; label: string; actions?: (movie: MovieSummary) => ReactNode
}) {
  const id = useId()
  const track = useRef<HTMLUListElement>(null)
  const reduced = useReducedMotion()
  const [edges, setEdges] = useState({ previous: false, next: false })
  function measure() {
    const element = track.current
    if (!element) return
    const previous = element.scrollLeft > 2
    const next = element.scrollWidth - element.clientWidth - element.scrollLeft > 2
    setEdges(current => current.previous === previous && current.next === next ? current : { previous, next })
  }
  useLayoutEffect(() => {
    measure()
    if (!track.current || typeof ResizeObserver === 'undefined') return
    const observer = new ResizeObserver(measure)
    observer.observe(track.current)
    return () => observer.disconnect()
  }, [movies.length])
  function move(direction: number) {
    const element = track.current
    const first = element?.children[0]
    const second = element?.children[1]
    if (!element || !first || !second) return
    const step = second.getBoundingClientRect().left - first.getBoundingClientRect().left
    if (step <= 0) return
    const page = Math.max(1, Math.round(element.clientWidth / step))
    const target = Math.max(0, Math.min(element.scrollWidth - element.clientWidth, element.scrollLeft + direction * step * page))
    element.scrollTo({ left: target < 2 ? 0 : target, behavior: reduced ? 'instant' : 'smooth' })
  }
  return <div className="movie-carousel" data-previous={edges.previous} data-next={edges.next}>
    {(edges.previous || edges.next) && <div className="movie-carousel-controls">
      <button type="button" aria-label={'Previous ' + label} aria-controls={id} disabled={!edges.previous} onClick={() => move(-1)}>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 6-6 6 6 6" /></svg>
      </button>
      <button type="button" aria-label={'Next ' + label} aria-controls={id} disabled={!edges.next} onClick={() => move(1)}>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m10 6 6 6-6 6" /></svg>
      </button>
    </div>}
    <div className="movie-carousel-window">
      <ul id={id} ref={track} className="movie-carousel-track" aria-label={label} tabIndex={edges.previous || edges.next ? 0 : undefined} onScroll={measure}
      onKeyDown={event => {
        if (event.target !== event.currentTarget || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return
        event.preventDefault()
        move(event.key === 'ArrowLeft' ? -1 : 1)
      }}>
      {movies.map(movie => <MovieCard key={movie.tmdb_id} movie={movie}>{actions?.(movie)}</MovieCard>)}
      </ul>
    </div>
  </div>
}

export function MovieCarouselSkeleton({ label }: { label: string }) {
  return <div role="status" aria-label={label} className="movie-carousel-loading">
    <span className="sr-only">{label}</span>
    <ul aria-hidden="true" className="movie-carousel-track">{Array.from({ length: 6 }, (_, index) =>
      <li className="movie-skeleton" key={index}><div className="skeleton skeleton-poster" /><div className="skeleton skeleton-title" /></li>)}</ul>
  </div>
}

import type { MovieSummary } from '../movies/types/movie.types'
import type { RecommendationFeed } from './recommendations'

export type SurprisePick = { movie: MovieSummary; explanation: string; personalized: boolean }

export function chooseSurprise(feed: RecommendationFeed, seen: Set<number>, random = Math.random): SurprisePick | null {
  const choices = new Map<number, SurprisePick & { preferred: boolean }>()
  for (const section of feed.data.sections) {
    const preferred = feed.meta.personalized && section.id !== 'top'
    for (const movie of section.movies) {
      const known = choices.get(movie.tmdb_id)
      if (!known || preferred && !known.preferred) choices.set(movie.tmdb_id, {
        movie,
        explanation: feed.meta.personalized ? section.explanation ?? 'From your For You recommendations.' : 'From the popular, well-rated films in your discovery picks.',
        personalized: feed.meta.personalized,
        preferred,
      })
    }
  }
  const pool = [...choices.values()]
  if (!pool.length) return null
  let available = pool.filter(item => !seen.has(item.movie.tmdb_id))
  if (!available.length) {
    const last = [...seen].at(-1)
    seen.clear()
    available = pool.length > 1 ? pool.filter(item => item.movie.tmdb_id !== last) : pool
  }
  const preferred = available.filter(item => item.preferred)
  if (preferred.length) available = preferred
  const selected = available[Math.floor(random() * available.length)]
  seen.add(selected.movie.tmdb_id)
  return selected
}

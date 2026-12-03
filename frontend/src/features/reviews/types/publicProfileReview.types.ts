import type { Review } from './review.types'
import type { MovieSummary } from '../../movies/types/movie.types'

export interface PublicProfileReview extends Omit<Review, 'id' | 'visibility' | 'author_contains_spoilers' | 'moderator_spoiler'> {
  id: string
  movie: MovieSummary | null
  metadata_status: 'available' | 'missing' | 'unavailable'
}
export interface PublicProfileReviewsResponse {
  data: PublicProfileReview[]
  meta: { page: number; per_page: number; total_pages: number; total_results: number; metadata_unavailable: boolean }
}

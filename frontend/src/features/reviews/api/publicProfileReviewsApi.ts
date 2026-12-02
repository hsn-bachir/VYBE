import axios from 'axios'
import { api } from '../../../lib/api/client'
import { publicProfileId } from '../../profile/api/publicProfileApi'
import { publicPage } from '../../collections/api/publicCollectionsApi'
import type { PublicProfileReviewsResponse } from '../types/publicProfileReview.types'

const timestamp = (value: unknown) => value === null || typeof value === 'string' && Number.isFinite(Date.parse(value))
const text = (value: unknown) => value === null || typeof value === 'string'

export async function publicProfileReviews(id: number, page: number, signal?: AbortSignal): Promise<PublicProfileReviewsResponse> {
  if (publicProfileId(String(id)) !== id || publicPage(String(page)) !== page) throw new Error('Invalid review link.')
  const response = (await api.get<PublicProfileReviewsResponse>(`/api/v1/users/${id}/reviews`, { params: { page, per_page: 20 }, signal })).data
  const { meta } = response
  if (!meta || meta.page !== page || meta.per_page !== 20 || !Number.isSafeInteger(meta.total_pages) || meta.total_pages < 0 || !Number.isSafeInteger(meta.total_results) || meta.total_results < 0 || typeof meta.metadata_unavailable !== 'boolean' || !Array.isArray(response.data) || response.data.length > 20) throw new Error('Public reviews response is unavailable.')
  const data = response.data.map(review => {
    if (!review || typeof review.id !== 'string' || !/^[1-9][0-9]{0,19}$/.test(review.id) || BigInt(review.id) > 18446744073709551615n || review.author?.id !== id || typeof review.author.username !== 'string' || !text(review.author.avatar_url) || !Number.isSafeInteger(review.tmdb_id) || review.tmdb_id < 1 || typeof review.body !== 'string' || typeof review.contains_spoilers !== 'boolean' || !timestamp(review.created_at) || !timestamp(review.updated_at) || !['available', 'missing', 'unavailable'].includes(review.metadata_status) || (review.movie !== null && review.movie?.tmdb_id !== review.tmdb_id)) throw new Error('Public reviews response is unavailable.')
    const movie = review.movie
    if (movie !== null && (typeof movie.title !== 'string' || ![movie.poster_path, movie.backdrop_path, movie.overview, movie.release_date].every(text) || !(movie.tmdb_rating === null || typeof movie.tmdb_rating === 'number' && Number.isFinite(movie.tmdb_rating)) || !(movie.tmdb_vote_count === null || Number.isSafeInteger(movie.tmdb_vote_count)))) throw new Error('Public reviews response is unavailable.')
    return { id: review.id, tmdb_id: review.tmdb_id, author: { id, username: review.author.username, avatar_url: review.author.avatar_url }, body: review.body, contains_spoilers: review.contains_spoilers, created_at: review.created_at, updated_at: review.updated_at,
      movie: movie === null ? null : { tmdb_id: movie.tmdb_id, title: movie.title, poster_path: movie.poster_path, backdrop_path: movie.backdrop_path, overview: movie.overview, release_date: movie.release_date, tmdb_rating: movie.tmdb_rating, tmdb_vote_count: movie.tmdb_vote_count }, metadata_status: review.metadata_status }
  })
  return { data, meta: { page, per_page: meta.per_page, total_pages: meta.total_pages, total_results: meta.total_results, metadata_unavailable: meta.metadata_unavailable } }
}
export function publicReviewFailure(error: unknown) {
  const status = axios.isAxiosError(error) ? error.response?.status : undefined
  if (status === 404) return { title: 'Profile unavailable', message: 'This member is not available to view.', retry: false }
  if (status === 422) return { title: 'Invalid review page', message: 'Check the link or choose another page.', retry: false }
  if (status === 429) return { title: 'A moment between scenes', message: 'Too many requests. Please wait a minute before trying again.', retry: false }
  return { title: 'Reviews couldn’t load', message: 'Please try again when your connection is ready.', retry: true }
}

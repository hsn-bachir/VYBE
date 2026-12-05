import axios from 'axios'
import { api } from '../../../lib/api/client'
import { publicProfileId } from '../../profile/api/publicProfileApi'
import type { PublicProfile } from '../../profile/types/publicProfile.types'
import type { MovieSummary } from '../../movies/types/movie.types'
import type { Activity, ActivityPage, ActivityPrivacy, SharingField, ActivityKind } from '../types/activity.types'

const id = (value: unknown): value is number => typeof value === 'number' && Number.isSafeInteger(value) && value > 0
const text = (value: unknown): value is string | null => value === null || typeof value === 'string'
const stamp = (value: unknown): value is string => typeof value === 'string' && Number.isFinite(Date.parse(value))
const bigint = (value: unknown): value is string => typeof value === 'string' && /^[1-9][0-9]{0,19}$/.test(value) && BigInt(value) <= 18446744073709551615n
function unavailable(): never { throw new Error('Activity response is unavailable.') }
export function validActivityCursor(value: string | null, everyone = false): boolean {
  if (value === null) return true
  if (!/^[A-Za-z0-9_-]{6,31}$/.test(value)) return false
  try {
    const decoded = atob(value.replace(/-/g, '+').replace(/_/g, '/'))
    return decoded.startsWith(everyone ? 'e1:' : 'v1:') && bigint(decoded.slice(3)) && btoa(decoded).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '') === value
  } catch { return false }
}
function identity(value: PublicProfile): PublicProfile {
  if (!value || !id(value.id) || typeof value.username !== 'string' || !text(value.avatar_url)) return unavailable()
  return { id: value.id, username: value.username, avatar_url: value.avatar_url }
}
function movie(value: MovieSummary | null, expected: number): MovieSummary | null {
  if (value === null) return null
  if (!value || value.tmdb_id !== expected || typeof value.title !== 'string' || ![value.poster_path, value.backdrop_path, value.overview, value.release_date].every(text)
    || !(value.tmdb_rating === null || typeof value.tmdb_rating === 'number' && Number.isFinite(value.tmdb_rating)) || !(value.tmdb_vote_count === null || Number.isSafeInteger(value.tmdb_vote_count))) return unavailable()
  return { tmdb_id: expected, title: value.title, poster_path: value.poster_path, backdrop_path: value.backdrop_path, overview: value.overview,
    release_date: value.release_date, tmdb_rating: value.tmdb_rating, tmdb_vote_count: value.tmdb_vote_count }
}
function entry(value: Activity): Activity {
  if (!value || !bigint(value.id) || !stamp(value.occurred_at)) return unavailable()
  const common = { id: value.id, occurred_at: value.occurred_at, actor: identity(value.actor) }
  if (value.kind === 'collection') {
    const c = value.collection
    if (!c || !id(c.id) || typeof c.name !== 'string' || !text(c.description) || !Number.isSafeInteger(c.movie_count) || c.movie_count < 0 || !Array.isArray(c.preview_movies) || c.preview_movies.length > 3) return unavailable()
    const creator = identity(c.creator)
    if (creator.id !== common.actor.id) return unavailable()
    return { ...common, kind: 'collection', collection: { id: c.id, name: c.name, description: c.description, movie_count: c.movie_count, creator,
      preview_movies: c.preview_movies.map(p => { if (!id(p.tmdb_id) || !text(p.title) || !text(p.poster_path)) return unavailable(); return { tmdb_id: p.tmdb_id, title: p.title, poster_path: p.poster_path } }) } }
  }
  if (!['review', 'rating'].includes(value.kind) || !['available', 'missing', 'unavailable'].includes(value.metadata_status)) return unavailable()
  if (value.kind === 'review') {
    const r = value.review
    if (!r || !bigint(r.id) || !id(r.tmdb_id) || typeof r.body !== 'string' || typeof r.contains_spoilers !== 'boolean' || !(r.created_at === null || stamp(r.created_at)) || !(r.updated_at === null || stamp(r.updated_at))) return unavailable()
    return { ...common, kind: 'review', review: { id: r.id, tmdb_id: r.tmdb_id, body: r.body, contains_spoilers: r.contains_spoilers, created_at: r.created_at, updated_at: r.updated_at }, movie: movie(value.movie, r.tmdb_id), metadata_status: value.metadata_status }
  }
  if (value.kind !== 'rating' || !value.rating || !id(value.rating.tmdb_id) || !Number.isInteger(value.rating.rating) || value.rating.rating < 1 || value.rating.rating > 5) return unavailable()
  return { ...common, kind: 'rating', rating: { tmdb_id: value.rating.tmdb_id, rating: value.rating.rating }, movie: movie(value.movie, value.rating.tmdb_id), metadata_status: value.metadata_status }
}
export const validActivityKind = (value: string | null): value is ActivityKind | null => value === null || ['review', 'rating', 'collection'].includes(value)
export async function readActivity(subject: number | null, cursor: string | null, signal?: AbortSignal, kind: ActivityKind | null = null, everyone = false): Promise<ActivityPage> {
  if (!validActivityKind(kind) || !validActivityCursor(cursor, everyone) || subject !== null && publicProfileId(String(subject)) !== subject) throw new Error('Invalid activity link.')
  const path = everyone ? '/api/v1/community/activity' : subject === null ? '/api/v1/me/activity' : `/api/v1/users/${subject}/activity`
  const payload = (await api.get<ActivityPage>(path, { params: { per_page: 20, ...(cursor === null ? {} : { cursor }), ...(kind === null ? {} : { kind }) }, signal })).data
  if (!payload || !Array.isArray(payload.data) || payload.data.length > 20 || payload.meta?.per_page !== 20 || typeof payload.meta.metadata_unavailable !== 'boolean'
    || !(payload.meta.next_cursor === null || typeof payload.meta.next_cursor === 'string') || !validActivityCursor(payload.meta.next_cursor, everyone) || payload.meta.next_cursor !== null && payload.meta.next_cursor === cursor) return unavailable()
  const entries = payload.data.map(entry)
  if (kind !== null && entries.some(item => item.kind !== kind)) return unavailable()
  if (subject !== null && entries.some(item => item.actor.id !== subject)) return unavailable()
  return { data: entries, meta: { per_page: 20, next_cursor: payload.meta.next_cursor, metadata_unavailable: payload.meta.metadata_unavailable } }
}
export function projectPrivacy(value: ActivityPrivacy): ActivityPrivacy {
  if (!value || [value.share_reviews, value.share_ratings, value.share_collections, value.can_enable_sharing].some(v => typeof v !== 'boolean')
    || (value.share_watched !== undefined && typeof value.share_watched !== 'boolean')) return unavailable()
  return { share_reviews: value.share_reviews, share_ratings: value.share_ratings, share_collections: value.share_collections, share_watched: value.share_watched ?? false, can_enable_sharing: value.can_enable_sharing }
}
export async function readActivityPrivacy(signal?: AbortSignal) { return projectPrivacy((await api.get<{ data: ActivityPrivacy }>('/api/v1/me/activity-privacy', { signal })).data.data) }
export async function changeActivityPrivacy(field: SharingField, value: boolean, current: () => boolean) {
  if (!['share_reviews', 'share_ratings', 'share_collections', 'share_watched'].includes(field) || typeof value !== 'boolean') throw new Error('Invalid sharing preference.')
  if (!current()) throw new Error('The signed-in account changed.')
  await api.get('/sanctum/csrf-cookie')
  if (!current()) throw new Error('The signed-in account changed.')
  return projectPrivacy((await api.patch<{ data: ActivityPrivacy }>('/api/v1/me/activity-privacy', { [field]: value })).data.data)
}
export function activityFailure(error: unknown) {
  const status = axios.isAxiosError(error) ? error.response?.status : undefined
  if (status === 404) return { title: 'Activity unavailable', message: 'This member’s shared activity is not available.', retry: false }
  if (status === 422) return { title: 'Invalid activity link', message: 'Open the newest activity and try again.', retry: false }
  if (status === 401 || status === 403) return { title: 'Activity access changed', message: 'Your session or account permissions changed. Refresh your session before continuing.', retry: false }
  if (status === 429) return { title: 'A moment between scenes', message: 'Too many requests. Please wait before trying again.', retry: false }
  return { title: 'Activity couldn’t load', message: 'Please check your connection and try again.', retry: true }
}

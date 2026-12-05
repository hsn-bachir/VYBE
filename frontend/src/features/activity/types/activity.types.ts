import type { MovieSummary } from '../../movies/types/movie.types'
import type { PublicProfile } from '../../profile/types/publicProfile.types'
export type ActivityKind = 'review' | 'rating' | 'collection'
import type { PublicCollection } from '../../collections/types/publicCollection.types'

interface ActivityIdentity { id: string; occurred_at: string; actor: PublicProfile }
interface MovieMetadata { movie: MovieSummary | null; metadata_status: 'available' | 'missing' | 'unavailable' }
export type Activity = ActivityIdentity & (
  | ({ kind: 'review'; review: { id: string; tmdb_id: number; body: string; contains_spoilers: boolean; created_at: string | null; updated_at: string | null } } & MovieMetadata)
  | ({ kind: 'rating'; rating: { tmdb_id: number; rating: number } } & MovieMetadata)
  | { kind: 'collection'; collection: PublicCollection }
)
export interface ActivityPage { data: Activity[]; meta: { per_page: number; next_cursor: string | null; metadata_unavailable: boolean } }
export interface ActivityPrivacy { share_reviews: boolean; share_ratings: boolean; share_collections: boolean; share_watched: boolean; can_enable_sharing: boolean }
export type SharingField = Exclude<keyof ActivityPrivacy, 'can_enable_sharing'>

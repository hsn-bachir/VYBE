import type { PublicProfile } from '../../profile/types/publicProfile.types'

export interface FollowCounts { followers_count: number; following_count: number }
export interface FollowRelationship { target_id: number; is_following: boolean; can_follow: boolean; can_unfollow: boolean }
export interface DiscoveredPerson { member: PublicProfile; relationship: FollowRelationship }
export interface PeoplePage { data: DiscoveredPerson[]; meta: FollowPage['meta'] }
export type FollowDirection = 'followers' | 'following'
export interface FollowPage {
  data: PublicProfile[]
  meta: { page: number; per_page: number; total_pages: number; total_results: number }
}

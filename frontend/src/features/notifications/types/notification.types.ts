import type { PublicProfile } from '../../profile/types/publicProfile.types'

export type Notification = { id: string; kind: 'follow'; actor: PublicProfile; created_at: string; read_at: string | null }
export type NotificationPage = { data: Notification[]; meta: { per_page: number; next_before_id: string | null; read_through_id: string | null } }
export type UnreadNotifications = { unread_count: number; read_through_id: string | null }

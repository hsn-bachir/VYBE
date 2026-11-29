import type { PublicProfile } from '../../profile/types/publicProfile.types'

type NotificationBase = { id: string; created_at: string; read_at: string | null }
export type Notification = NotificationBase & ({ kind: 'follow'; actor: PublicProfile } | { kind: 'report_reviewed' })
export type NotificationCategory = 'all' | 'social' | 'system'
export type NotificationPage = { data: Notification[]; meta: { per_page: number; next_before_id: string | null; read_through_id: string | null; unsupported_kinds?: boolean } }
export type UnreadNotifications = { unread_count: number; read_through_id: string | null }

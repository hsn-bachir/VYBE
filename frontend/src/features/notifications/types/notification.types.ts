import type { PublicProfile } from '../../profile/types/publicProfile.types'

type NotificationBase = { id: string; created_at: string; read_at: string | null }
export const movieNightNotificationKinds = ['movie_night_invitation', 'movie_night_invitation_accepted', 'movie_night_invitation_declined',
  'movie_night_winner_selected', 'movie_night_cancelled', 'movie_night_rescheduled'] as const
export type MovieNightNotificationKind = typeof movieNightNotificationKinds[number]
export const isMovieNightNotificationKind = (value: unknown): value is MovieNightNotificationKind => movieNightNotificationKinds.some(kind => kind === value)
export type NotificationMovieNight = { id: number; title: string; starts_at: string; timezone: string; status: 'scheduled' | 'finalized' | 'cancelled'; can_view_details: boolean }
export type MovieNightNotification = NotificationBase & { kind: MovieNightNotificationKind; movie_night: NotificationMovieNight }
export type Notification = NotificationBase & ({ kind: 'follow'; actor: PublicProfile } | { kind: 'report_reviewed' } | { kind: MovieNightNotificationKind; movie_night: NotificationMovieNight })
export type NotificationCategory = 'all' | 'social' | 'system'
export type NotificationPage = { data: Notification[]; meta: { per_page: number; next_before_id: string | null; read_through_id: string | null; unsupported_kinds?: boolean } }
export type UnreadNotifications = { unread_count: number; read_through_id: string | null }

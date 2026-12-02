import axios from 'axios'
import { api } from '../../../lib/api/client'
import { publicProfileId } from '../../profile/api/publicProfileApi'
import type { Notification, NotificationCategory, NotificationPage, UnreadNotifications } from '../types/notification.types'
import { isMovieNightNotificationKind, type NotificationMovieNight } from '../types/notification.types'

const root = '/api/v1/me/notifications'
export const notificationId = (value: unknown): value is string => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value) && (value.length < 19 || value <= '9223372036854775807')
const boundary = (value: unknown): value is string | null => value === null || notificationId(value)
const older = (a: string, b: string) => a.length < b.length || a.length === b.length && a < b
const timestamp = (value: unknown): value is string => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T/.test(value) && Number.isFinite(Date.parse(value))
function unavailable(): never { throw new Error('Notifications are unavailable.') }
export const notificationCategory = (value: unknown): value is NotificationCategory => value === 'all' || value === 'social' || value === 'system'
type WireNotification = { id: unknown; kind: unknown; created_at: unknown; read_at: unknown; actor?: { id: unknown; username: unknown; avatar_url: unknown }; movie_night?: unknown }
function projectMovieNight(value: unknown): NotificationMovieNight {
  if (!value || typeof value !== 'object') return unavailable()
  const night = value as Record<string, unknown>
  if (typeof night.id !== 'number' || !Number.isSafeInteger(night.id) || night.id < 1
    || typeof night.title !== 'string' || !night.title.trim() || Array.from(night.title).length > 150
    || !timestamp(night.starts_at) || typeof night.timezone !== 'string' || !night.timezone.trim() || night.timezone.length > 64
    || (night.status !== 'scheduled' && night.status !== 'finalized' && night.status !== 'cancelled') || typeof night.can_view_details !== 'boolean') return unavailable()
  return { id: night.id, title: night.title, starts_at: night.starts_at, timezone: night.timezone, status: night.status, can_view_details: night.can_view_details }
}
function project(item: WireNotification): Notification | null {
  if (!item || !notificationId(item.id) || typeof item.kind !== 'string' || !item.kind || !timestamp(item.created_at) || !(item.read_at === null || timestamp(item.read_at))) return unavailable()
  if (item.kind === 'report_reviewed') return { id: item.id, kind: 'report_reviewed', created_at: item.created_at, read_at: item.read_at }
  if (isMovieNightNotificationKind(item.kind)) return { id: item.id, kind: item.kind, created_at: item.created_at, read_at: item.read_at, movie_night: projectMovieNight(item.movie_night) }
  // Keep valid rows/pagination, but explicitly warn that an unknown server kind needs a newer client.
  if (item.kind !== 'follow') return null
  if (!item.actor || publicProfileId(String(item.actor.id)) !== item.actor.id || typeof item.actor.username !== 'string' || !item.actor.username
    || !(item.actor.avatar_url === null || typeof item.actor.avatar_url === 'string')) return unavailable()
  return { id: item.id, kind: 'follow', actor: { id: item.actor.id as number, username: item.actor.username, avatar_url: item.actor.avatar_url }, created_at: item.created_at, read_at: item.read_at }
}
export async function readNotifications(perPage: number, before: string | null, signal?: AbortSignal, category: NotificationCategory = 'all'): Promise<NotificationPage> {
  if (!Number.isInteger(perPage) || perPage < 1 || perPage > 50 || !boundary(before) || !notificationCategory(category)) throw new Error('Invalid notification link.')
  const page = (await api.get<NotificationPage>(root, { params: { per_page: perPage, ...(before === null ? {} : { before_id: before }), ...(category === 'all' ? {} : { category }) }, signal })).data
  if (!page || !Array.isArray(page.data) || page.data.length > perPage || page.meta?.per_page !== perPage || !boundary(page.meta.next_before_id) || !boundary(page.meta.read_through_id)) return unavailable()
  const projected = page.data.map(project)
  if (page.data.some((entry, index) => before !== null && !older(entry.id, before) || page.meta.read_through_id === null || older(page.meta.read_through_id, entry.id) || index > 0 && !older(entry.id, page.data[index - 1].id))
    || page.meta.next_before_id !== null && (page.data.length !== perPage || page.meta.next_before_id !== page.data.at(-1)?.id)) return unavailable()
  const entries = projected.filter((item): item is Notification => item !== null)
  if (entries.some(item => category === 'social' && item.kind !== 'follow' || category === 'system' && item.kind === 'follow')) return unavailable()
  return { data: entries, meta: { per_page: perPage, next_before_id: page.meta.next_before_id, read_through_id: page.meta.read_through_id, ...(projected.includes(null) ? { unsupported_kinds: true } : {}) } }
}
export async function readUnreadNotifications(signal?: AbortSignal): Promise<UnreadNotifications> {
  const result = (await api.get<{ data: UnreadNotifications }>(root + '/unread-count', { signal })).data.data
  if (!result || !Number.isSafeInteger(result.unread_count) || result.unread_count < 0 || !boundary(result.read_through_id) || result.unread_count > 0 && result.read_through_id === null) return unavailable()
  return { unread_count: result.unread_count, read_through_id: result.read_through_id }
}
export async function markNotificationsRead(id: string, all: boolean, current: () => boolean) {
  if (!notificationId(id)) throw new Error('Invalid notification link.')
  if (!current()) throw new Error('The signed-in account changed.')
  await api.get('/sanctum/csrf-cookie')
  if (!current()) throw new Error('The signed-in account changed.')
  const response = all ? await api.patch(root + '/read-all', { through_id: id }) : await api.patch(`${root}/${id}/read`)
  if (response.status !== 204) throw new Error('The read operation could not be confirmed.')
}
export class NotificationRateLimit extends Error {
  readonly until: number
  constructor(until: number) { super('Too many notification requests.'); this.until = until }
}
export const notificationStatus = (error: unknown) => error instanceof NotificationRateLimit ? 429 : axios.isAxiosError(error) ? error.response?.status : undefined
export function notificationRetryAt(error: unknown, updatedAt: number) {
  if (error instanceof NotificationRateLimit) return error.until
  if (!axios.isAxiosError(error) || error.response?.status !== 429) return 0
  const header = error.response.headers?.['retry-after'] ?? error.response.headers?.['Retry-After']
  const seconds = typeof header === 'number' || typeof header === 'string' && /^\d+$/.test(header) ? Number(header) : NaN
  const deadline = Number.isFinite(seconds) ? updatedAt + Math.max(1, seconds) * 1000 : typeof header === 'string' ? Date.parse(header) : NaN
  return Number.isFinite(deadline) ? Math.max(updatedAt + 1000, deadline) : updatedAt + 60_000
}
export function notificationFailure(error: unknown) {
  const status = notificationStatus(error)
  if (status === 401 || status === 403) return 'Notification access changed. Check your account access before continuing.'
  if (status === 404) return 'This notification is no longer available. Refresh your notifications.'
  if (status === 429) return 'Too many requests. Please wait before trying again.'
  if (status === 422) return 'This notification link is invalid. Open the newest notifications.'
  return 'Notifications could not be updated. Check your connection and try again.'
}

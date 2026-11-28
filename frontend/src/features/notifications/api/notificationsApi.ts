import axios from 'axios'
import { api } from '../../../lib/api/client'
import { publicProfileId } from '../../profile/api/publicProfileApi'
import type { Notification, NotificationPage, UnreadNotifications } from '../types/notification.types'

const root = '/api/v1/me/notifications'
export const notificationId = (value: unknown): value is string => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value) && (value.length < 19 || value <= '9223372036854775807')
const boundary = (value: unknown): value is string | null => value === null || notificationId(value)
const older = (a: string, b: string) => a.length < b.length || a.length === b.length && a < b
const timestamp = (value: unknown): value is string => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T/.test(value) && Number.isFinite(Date.parse(value))
function unavailable(): never { throw new Error('Notifications are unavailable.') }
function project(item: Notification): Notification {
  if (!item || !notificationId(item.id) || item.kind !== 'follow' || !timestamp(item.created_at) || !(item.read_at === null || timestamp(item.read_at))
    || !item.actor || publicProfileId(String(item.actor.id)) !== item.actor.id || typeof item.actor.username !== 'string' || !item.actor.username
    || !(item.actor.avatar_url === null || typeof item.actor.avatar_url === 'string')) return unavailable()
  return { id: item.id, kind: 'follow', actor: { id: item.actor.id, username: item.actor.username, avatar_url: item.actor.avatar_url }, created_at: item.created_at, read_at: item.read_at }
}
export async function readNotifications(perPage: number, before: string | null, signal?: AbortSignal): Promise<NotificationPage> {
  if (!Number.isInteger(perPage) || perPage < 1 || perPage > 50 || !boundary(before)) throw new Error('Invalid notification link.')
  const page = (await api.get<NotificationPage>(root, { params: { per_page: perPage, ...(before === null ? {} : { before_id: before }) }, signal })).data
  if (!page || !Array.isArray(page.data) || page.data.length > perPage || page.meta?.per_page !== perPage || !boundary(page.meta.next_before_id) || !boundary(page.meta.read_through_id)) return unavailable()
  const entries = page.data.map(project)
  if (entries.some((entry, index) => before !== null && !older(entry.id, before) || page.meta.read_through_id === null || older(page.meta.read_through_id, entry.id) || index > 0 && !older(entry.id, entries[index - 1].id))
    || page.meta.next_before_id !== null && (entries.length !== perPage || page.meta.next_before_id !== entries.at(-1)?.id)) return unavailable()
  return { data: entries, meta: { per_page: perPage, next_before_id: page.meta.next_before_id, read_through_id: page.meta.read_through_id } }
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

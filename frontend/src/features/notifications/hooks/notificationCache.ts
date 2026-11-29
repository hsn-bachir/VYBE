import type { QueryClient } from '@tanstack/react-query'
import type { NotificationCategory, NotificationPage } from '../types/notification.types'

export const notificationKeys = {
  root: (viewer: number) => ['me', viewer, 'notifications'] as const,
  unread: (viewer: number) => ['me', viewer, 'notifications', 'unread'] as const,
  list: (viewer: number, perPage: number, before: string | null, category: NotificationCategory = 'all') => ['me', viewer, 'notifications', 'list', perPage, before, category] as const,
  write: (viewer: number) => ['me', viewer, 'notification-read'] as const,
  cooldown: (viewer: number) => ['me', viewer, 'notification-cooldown'] as const,
}
export async function refreshNotifications(client: QueryClient, current: () => boolean, actor?: number, eligibility = false, viewer?: number) {
  if (!current()) return false
  const filter = { predicate: (query: { queryKey: readonly unknown[]; state: { data: unknown; fetchStatus?: string } }) => query.queryKey[0] === 'me' && query.queryKey[2] === 'notifications'
    && (viewer === undefined || query.queryKey[1] === viewer)
    && (actor === undefined || eligibility || query.queryKey[3] === 'list' && (!query.state.data || query.state.fetchStatus === 'fetching' || (query.state.data as NotificationPage).data.some(item => item.kind === 'follow' && item.actor.id === actor))) }
  await client.cancelQueries(filter)
  if (!current()) return false
  client.removeQueries({ ...filter, type: 'inactive' })
  // Confirmed writes remain successful even when a subsequent read fails.
  void client.resetQueries({ ...filter, type: 'active' }).catch(() => undefined)
  return current()
}

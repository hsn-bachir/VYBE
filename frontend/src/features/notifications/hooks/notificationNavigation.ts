import { notificationCategory, notificationId } from '../api/notificationsApi'
import type { NotificationCategory } from '../types/notification.types'
import type { MovieNightNotification } from '../types/notification.types'
import type { QueryClient } from '@tanstack/react-query'
import { authKey } from '../../auth/hooks/useAuth'
import { accessKey, type Access } from '../../auth/hooks/useAccess'
import type { User } from '../../auth/types/auth.types'
import { nightRouteId } from '../../movie-nights/lib/eventForm'
import { purgeNight } from '../../movie-nights/hooks/cache'
import { notificationEligible } from './useNotifications'

export function movieNightNotificationTarget(item: MovieNightNotification): string | null {
  if (!notificationId(item.id) || !item.movie_night || typeof item.movie_night.id !== 'number'
    || nightRouteId(String(item.movie_night.id)) !== item.movie_night.id || typeof item.movie_night.can_view_details !== 'boolean') return null
  return item.movie_night.can_view_details ? `/movie-nights/${item.movie_night.id}` : '/movie-nights?view=invitations'
}
export function prepareMovieNightNotificationNavigation(client: QueryClient, viewer: number, item: MovieNightNotification, session: User | null | undefined): string | null {
  const target = movieNightNotificationTarget(item)
  if (!target || !session || session.id !== viewer || client.getQueryData(authKey) !== session
    || !notificationEligible(session, client.getQueryData<Access>(accessKey(viewer)))) return null
  // Advance existing access generations before cancelling/removing viewer-scoped
  // event + mixed list/inbox projections, including reads ignoring AbortSignal.
  purgeNight(client, viewer, item.movie_night.id)
  return client.getQueryData(authKey) === session ? target : null
}

export function notificationHistoryState(params: URLSearchParams) {
  const before = params.get('before_id'), category = params.get('category') ?? 'all'
  const valid = (before === null || notificationId(before)) && notificationCategory(category)
    && [...params.keys()].every(key => ['before_id', 'category'].includes(key)) && params.getAll('before_id').length <= 1 && params.getAll('category').length <= 1
  return { before, category: notificationCategory(category) ? category : 'all', valid }
}
export function notificationHistoryParams(category: NotificationCategory, before: string | null = null) {
  return new URLSearchParams({ ...(category === 'all' ? {} : { category }), ...(before === null ? {} : { before_id: before }) })
}

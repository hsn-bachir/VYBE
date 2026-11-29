import { notificationCategory, notificationId } from '../api/notificationsApi'
import type { NotificationCategory } from '../types/notification.types'

export function notificationHistoryState(params: URLSearchParams) {
  const before = params.get('before_id'), category = params.get('category') ?? 'all'
  const valid = (before === null || notificationId(before)) && notificationCategory(category)
    && [...params.keys()].every(key => ['before_id', 'category'].includes(key)) && params.getAll('before_id').length <= 1 && params.getAll('category').length <= 1
  return { before, category: notificationCategory(category) ? category : 'all', valid }
}
export function notificationHistoryParams(category: NotificationCategory, before: string | null = null) {
  return new URLSearchParams({ ...(category === 'all' ? {} : { category }), ...(before === null ? {} : { before_id: before }) })
}

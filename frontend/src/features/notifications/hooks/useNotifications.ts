import { useEffect, useState } from 'react'
import { queryOptions, useIsMutating, useMutation, useQueryClient, type QueryClient } from '@tanstack/react-query'
import { authKey, useAuth } from '../../auth/hooks/useAuth'
import { accessKey, useAccess, type Access } from '../../auth/hooks/useAccess'
import type { User } from '../../auth/types/auth.types'
import { markNotificationsRead, notificationId, notificationRetryAt, notificationStatus, NotificationRateLimit, readNotifications, readUnreadNotifications } from '../api/notificationsApi'
import { notificationKeys, refreshNotifications } from './notificationCache'
import type { NotificationCategory } from '../types/notification.types'

const policy = { staleTime: 0, gcTime: 0, retry: false, retryOnMount: false, networkMode: 'online', refetchOnMount: 'always' } as const
export const notificationEligible = (user: User | null | undefined, access: Access | undefined) => !!user?.email_verified_at && access?.can_read_notifications === true && ['active', 'restricted'].includes(access.account_status)
export function useNotificationSession() {
  const auth = useAuth()
  const access = useAccess(auth.data?.id, !!auth.data?.email_verified_at)
  return { auth, access, viewer: auth.data?.id ?? 0, allowed: auth.isSuccess && access.isSuccess && notificationEligible(auth.data, access.data) }
}
const currentSession = (client: QueryClient, viewer: number, session: User | null | undefined) => !!session && session.id === viewer && client.getQueryData(authKey) === session && notificationEligible(session, client.getQueryData<Access>(accessKey(viewer)))
async function deny(client: QueryClient, viewer: number, session: User, error: unknown) {
  if (![401, 403].includes(notificationStatus(error) ?? 0) || client.getQueryData(authKey) !== session) return
  client.setQueryData<Access>(accessKey(viewer), previous => previous ? { ...previous, can_read_notifications: false } : previous)
  if (notificationStatus(error) === 401) client.setQueryData(authKey, null)
  const revokedSession = client.getQueryData(authKey)
  await client.cancelQueries({ queryKey: notificationKeys.root(viewer) })
  if (client.getQueryData(authKey) !== revokedSession) return
  client.removeQueries({ queryKey: notificationKeys.root(viewer) })
}
async function guarded<T>(client: QueryClient, viewer: number, request: () => Promise<T>): Promise<T> {
  const session = client.getQueryData<User | null>(authKey)
  if (!currentSession(client, viewer, session)) throw new Error('Notification access changed.')
  const cooldown = client.getQueryData<NotificationRateLimit>(notificationKeys.cooldown(viewer))
  if (cooldown && cooldown.until > Date.now()) throw cooldown
  try {
    const value = await request()
    if (!currentSession(client, viewer, session)) throw new Error('The signed-in account changed.')
    return value
  } catch (error) {
    if (session) void deny(client, viewer, session, error)
    if (notificationStatus(error) === 429 && currentSession(client, viewer, session)) {
      const limit = new NotificationRateLimit(notificationRetryAt(error, Date.now()))
      client.setQueryDefaults(notificationKeys.cooldown(viewer), { gcTime: Infinity })
      client.setQueryData(notificationKeys.cooldown(viewer), limit)
      throw limit
    }
    throw error
  }
}
export const notificationCanRefetch = (query: { state: { error: unknown; errorUpdatedAt: number } }) => ![401, 403].includes(notificationStatus(query.state.error) ?? 0) && Date.now() >= notificationRetryAt(query.state.error, query.state.errorUpdatedAt)
export function unreadOptions(client: QueryClient, viewer: number, polling = false) {
  return queryOptions({ ...policy, queryKey: notificationKeys.unread(viewer), queryFn: ({ signal }) => guarded(client, viewer, () => readUnreadNotifications(signal)),
    refetchOnWindowFocus: notificationCanRefetch, refetchOnReconnect: notificationCanRefetch,
    refetchIntervalInBackground: false,
    refetchInterval: polling ? query => !notificationEligible(client.getQueryData<User>(authKey), client.getQueryData<Access>(accessKey(viewer))) || client.getQueryData<User>(authKey)?.id !== viewer || [401, 403].includes(notificationStatus(query.state.error) ?? 0) ? false : Math.max(30_000, notificationRetryAt(query.state.error, query.state.errorUpdatedAt) - Date.now()) : false,
  })
}
export const notificationListOptions = (client: QueryClient, viewer: number, perPage: number, before: string | null, category: NotificationCategory = 'all') => queryOptions({ ...policy,
  queryKey: notificationKeys.list(viewer, perPage, before, category), queryFn: ({ signal }) => guarded(client, viewer, () => readNotifications(perPage, before, signal, category)),
  refetchOnWindowFocus: notificationCanRefetch, refetchOnReconnect: notificationCanRefetch,
})
export type ReadNotification = { id: string; all: boolean; session: User }
export function notificationMutationOptions(client: QueryClient, viewer: number, confirmed: (all: boolean) => void) {
  return { mutationKey: notificationKeys.write(viewer), retry: false as const,
    mutationFn: (operation: ReadNotification) => guarded(client, viewer, () => markNotificationsRead(operation.id, operation.all, () => currentSession(client, viewer, operation.session))),
    onSuccess: (_: unknown, operation: ReadNotification) => {
      if (!currentSession(client, viewer, operation.session)) return
      confirmed(operation.all)
      void refreshNotifications(client, () => currentSession(client, viewer, operation.session), undefined, false, viewer)
    },
    onError: (error: unknown, operation: ReadNotification) => {
      void deny(client, viewer, operation.session, error)
      if (notificationStatus(error) === 404) void refreshNotifications(client, () => currentSession(client, viewer, operation.session), undefined, false, viewer)
    },
  }
}
export function submitNotificationRead(client: QueryClient, viewer: number, id: string, all: boolean, submit: (operation: ReadNotification) => void) {
  const session = client.getQueryData<User | null>(authKey)
  if (!notificationId(id) || !session || !currentSession(client, viewer, session) || client.isMutating({ mutationKey: notificationKeys.write(viewer) })) return false
  submit({ id, all, session })
  return true
}
export function useNotificationRead(viewer: number, confirmed: (all: boolean) => void) {
  const client = useQueryClient()
  const mutation = useMutation(notificationMutationOptions(client, viewer, confirmed))
  const busy = useIsMutating({ mutationKey: notificationKeys.write(viewer) }) > 0
  return { ...mutation, busy, read: (id: string, all = false) => submitNotificationRead(client, viewer, id, all, operation => mutation.mutate(operation)) }
}
export function useNotificationCooldown(error: unknown, updatedAt: number) {
  const deadline = notificationRetryAt(error, updatedAt)
  const [now, setNow] = useState(Date.now)
  useEffect(() => { if (deadline > now) { const timer = window.setTimeout(() => setNow(Date.now()), Math.max(0, Math.min(deadline - Date.now(), 2147483647))); return () => window.clearTimeout(timer) } }, [deadline, now])
  return deadline > now
}

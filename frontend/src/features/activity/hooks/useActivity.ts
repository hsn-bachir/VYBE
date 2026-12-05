import { queryOptions, useMutation, useQueryClient, type QueryClient } from '@tanstack/react-query'
import { authKey } from '../../auth/hooks/useAuth'
import type { User } from '../../auth/types/auth.types'
import { changeActivityPrivacy, readActivity, readActivityPrivacy, validActivityCursor, validActivityKind } from '../api/activityApi'
import { activityKeys, refreshActivity } from './activityCache'
import type { SharingField, ActivityKind } from '../types/activity.types'
import { useLibraryAccessError } from '../../library/hooks/useLibrary'
import axios from 'axios'

const policy = { staleTime: 0, gcTime: 0, retry: false, retryOnMount: false, refetchOnMount: 'always', refetchOnWindowFocus: true, refetchOnReconnect: false } as const
export const activityOptions = (owner: number, subject: number | null, cursor: string | null, kind: ActivityKind | null = null, everyone = false) => queryOptions({ ...policy,
  queryKey: everyone ? activityKeys.everyone(cursor, kind) : subject === null ? activityKeys.following(owner, cursor, kind) : activityKeys.public(subject, cursor, kind),
  queryFn: ({ signal }) => readActivity(subject, cursor, signal, kind, everyone),
  enabled: (everyone || (subject === null ? owner > 0 : subject > 0)) && validActivityCursor(cursor, everyone) && validActivityKind(kind),
})
export const privacyOptions = (owner: number) => queryOptions({ ...policy, queryKey: activityKeys.privacy(owner), queryFn: ({ signal }) => readActivityPrivacy(signal), enabled: owner > 0 })
export interface PrivacyChange { field: SharingField; value: boolean; session: User }
export function privacyMutationOptions(client: QueryClient, owner: number, confirmed: (operation: PrivacyChange) => void) {
  const current = (operation: PrivacyChange) => client.getQueryData(authKey) === operation.session && operation.session.id === owner && Boolean(operation.session.email_verified_at)
  return { mutationKey: activityKeys.write(owner), retry: false as const,
    mutationFn: (operation: PrivacyChange) => changeActivityPrivacy(operation.field, operation.value, () => current(operation)),
    onSuccess: async (result: Awaited<ReturnType<typeof changeActivityPrivacy>>, operation: PrivacyChange) => {
      if (!current(operation)) return
      await client.cancelQueries({ queryKey: activityKeys.privacy(owner), exact: true })
      if (!current(operation)) return
      client.setQueryData(activityKeys.privacy(owner), result)
      if (await refreshActivity(client, () => current(operation), owner) && current(operation)) confirmed(operation)
    },
    onError: async (error: unknown, operation: PrivacyChange) => {
      if (!current(operation) || !axios.isAxiosError(error) || ![401, 403].includes(error.response?.status ?? 0)) return
      await refreshActivity(client, () => current(operation), owner)
      if (current(operation)) void client.resetQueries({ queryKey: activityKeys.privacy(owner), exact: true })
    },
  }
}
export function usePrivacyMutation(owner: number, confirmed: (operation: PrivacyChange) => void) {
  const client = useQueryClient()
  const mutation = useMutation(privacyMutationOptions(client, owner, confirmed))
  useLibraryAccessError(mutation.error, owner)
  return { ...mutation, change: (field: SharingField, value: boolean) => {
    const session = client.getQueryData<User | null>(authKey)
    if (!session?.email_verified_at || session.id !== owner || client.isMutating({ mutationKey: activityKeys.write(owner) })) return false
    mutation.mutate({ field, value, session }); return true
  } }
}

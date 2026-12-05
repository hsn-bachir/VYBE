import { queryOptions, useMutation, useQueryClient, type QueryClient } from '@tanstack/react-query'
import axios from 'axios'
import { authKey } from '../../auth/hooks/useAuth'
import type { User } from '../../auth/types/auth.types'
import { publicProfileId } from '../../profile/api/publicProfileApi'
import { publicPage, publicPerPage } from '../../collections/api/publicCollectionsApi'
import { changeFollow, readFollowCounts, readFollowPage, readFollowRelationship } from '../api/followsApi'
import type { FollowDirection, FollowPage } from '../types/follow.types'
import { refreshActivity } from '../../activity/hooks/activityCache'
import { refreshPeople } from './peopleCache'
import { refreshSocial } from '../../recommendations/social'

export const followKeys = {
  counts: (id: number) => ['public-follows', 'counts', id] as const,
  list: (id: number, direction: FollowDirection, page: number, perPage: number) => ['public-follows', direction, id, page, perPage] as const,
  relationship: (viewer: number, id: number) => ['me', viewer, 'following', id] as const,
  mutation: (viewer: number, id: number) => ['me', viewer, 'follow-write', id] as const,
}
const validId = (id: number) => publicProfileId(String(id)) === id
const policy = { staleTime: 0, gcTime: 0, retry: false, retryOnMount: false, refetchOnMount: 'always', refetchOnWindowFocus: true } as const
export const followCountsOptions = (id: number) => queryOptions({ ...policy, queryKey: followKeys.counts(id), queryFn: ({ signal }) => readFollowCounts(id, signal), enabled: validId(id) })
export const followListOptions = (id: number, direction: FollowDirection, page: number, perPage = 20) => queryOptions({ ...policy,
  queryKey: followKeys.list(id, direction, page, perPage), queryFn: ({ signal }) => readFollowPage(id, direction, page, perPage, signal),
  enabled: validId(id) && publicPage(String(page)) === page && publicPerPage(String(perPage)) === perPage,
})
export const followRelationshipOptions = (viewer: number, id: number) => queryOptions({ ...policy,
  queryKey: followKeys.relationship(viewer, id), queryFn: ({ signal }) => readFollowRelationship(id, signal), enabled: validId(viewer) && validId(id) && viewer !== id,
})
type Filter = { predicate: (query: { queryKey: readonly unknown[] }) => boolean }
async function reset(client: QueryClient, filter: Filter, current: () => boolean) {
  if (!current()) return false
  await client.cancelQueries(filter)
  if (!current()) return false
  client.removeQueries({ ...filter, type: 'inactive' })
  await client.resetQueries({ ...filter, type: 'active' })
  return current()
}
export const followIdentityFilter = (id: number) => ({ predicate: (query: { queryKey: readonly unknown[]; state: { data: unknown; fetchStatus?: string } }) => query.queryKey[0] === 'public-follows'
  && ['followers', 'following'].includes(String(query.queryKey[1])) && (!query.state.data || query.state.fetchStatus === 'fetching' || (query.state.data as FollowPage).data.some(member => member.id === id)) })
export function refreshFollowEligibility(client: QueryClient, current: () => boolean) {
  // A hidden/restored member can affect totals and page boundaries even if absent from cached rows.
  return reset(client, { predicate: query => query.queryKey[0] === 'public-follows' || query.queryKey[0] === 'me' && query.queryKey[2] === 'following' }, current)
}
export async function synchronizeFollows(client: QueryClient, viewer: number, id: number, current: () => boolean) {
  void refreshSocial(client, viewer, current)
  if (!await refreshActivity(client, current)) return false
  if (!await refreshPeople(client, current)) return false
  return reset(client, { predicate: ({ queryKey: key }) => key[0] === 'public-follows' && (key[1] === 'counts' && [viewer, id].includes(Number(key[2]))
    || key[1] === 'followers' && key[2] === id || key[1] === 'following' && key[2] === viewer)
    || key[0] === 'me' && key[1] === viewer && key[2] === 'following' && key[3] === id }, current)
}
export interface FollowChange { follow: boolean; session: User }
export function followMutationOptions(client: QueryClient, viewer: number, id: number, confirmed: (follow: boolean) => void) {
  const current = (operation: FollowChange) => client.getQueryData<User | null>(authKey) === operation.session && operation.session.id === viewer && Boolean(operation.session.email_verified_at)
  return { mutationKey: followKeys.mutation(viewer, id), retry: false as const,
    mutationFn: (operation: FollowChange) => changeFollow(id, operation.follow, () => current(operation)),
    onSuccess: async (_result: unknown, operation: FollowChange) => {
      if (!current(operation)) return
      if (await synchronizeFollows(client, viewer, id, () => current(operation)) && current(operation)) confirmed(operation.follow)
    },
    onError: async (error: unknown, operation: FollowChange) => {
      if (current(operation) && axios.isAxiosError(error) && [401, 403, 404].includes(error.response?.status ?? 0)) {
        await refreshPeople(client, () => current(operation))
        if (!current(operation)) return
        await client.invalidateQueries({ queryKey: followKeys.relationship(viewer, id), exact: true })
      }
    },
  }
}
export function submitFollow(client: QueryClient, viewer: number, id: number, follow: boolean, mutate: (operation: FollowChange) => void) {
  const session = client.getQueryData<User | null>(authKey)
  if (!session?.email_verified_at || session.id !== viewer || !validId(id) || viewer === id || client.isMutating({ mutationKey: followKeys.mutation(viewer, id) })) return false
  mutate({ follow, session })
  return true
}
export function useFollowMutation(viewer: number, id: number, confirmed: (follow: boolean) => void) {
  const client = useQueryClient()
  const mutation = useMutation(followMutationOptions(client, viewer, id, confirmed))
  return { ...mutation, change: (follow: boolean) => submitFollow(client, viewer, id, follow, operation => mutation.mutate(operation)) }
}

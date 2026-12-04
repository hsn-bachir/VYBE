import { queryOptions, type QueryClient } from '@tanstack/react-query'
import { api } from '../../lib/api/client'
import type { MovieSummary } from '../movies/types/movie.types'

export interface SocialFeed {
  data: { movie: MovieSummary; watched_by: number }[]
  meta: { metadata_unavailable: boolean }
}
export const socialKey = (owner: number) => ['library', owner, 'social-recommendations'] as const
export const socialOptions = (owner: number) => queryOptions({
  queryKey: socialKey(owner), enabled: owner > 0, retry: false, staleTime: 0, gcTime: 0,
  refetchOnMount: 'always', refetchOnWindowFocus: true,
  queryFn: async ({ signal }) => (await api.get<SocialFeed>('/api/v1/me/recommendations/social', { signal })).data,
})
export async function refreshSocial(client: QueryClient, owner: number, current = () => true) {
  const queryKey = socialKey(owner)
  if (!current() || !client.getQueryState(queryKey)) return
  await client.cancelQueries({ queryKey, exact: true })
  if (!current()) return
  await client.resetQueries({ queryKey, exact: true })
}

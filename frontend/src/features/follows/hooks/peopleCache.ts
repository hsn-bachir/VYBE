import { queryOptions, type QueryClient } from '@tanstack/react-query'
import { publicPage } from '../../collections/api/publicCollectionsApi'
import { readPeople, validPeopleQuery } from '../api/followsApi'

export const peopleKeys = { page: (viewer: number, query: string | null, page: number) => ['me', viewer, 'people', query, page, 20] as const }
const filter = { predicate: ({ queryKey: key }: { queryKey: readonly unknown[] }) => key[0] === 'me' && key[2] === 'people' }
export const peopleOptions = (viewer: number, query: string | null, page: number) => queryOptions({
  queryKey: peopleKeys.page(viewer, query, page), queryFn: ({ signal }) => readPeople(query, page, signal),
  enabled: viewer > 0 && validPeopleQuery(query) && publicPage(String(page)) === page,
  staleTime: 0, gcTime: 0, retry: false, retryOnMount: false, refetchOnMount: 'always', refetchOnWindowFocus: true, refetchOnReconnect: false,
})
export async function refreshPeople(client: QueryClient, current: () => boolean) {
  if (!current()) return false
  await client.cancelQueries(filter)
  if (!current()) return false
  client.removeQueries({ ...filter, type: 'inactive' })
  void client.resetQueries({ ...filter, type: 'active' })
  return current()
}

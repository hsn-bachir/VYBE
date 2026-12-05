import { queryOptions, type QueryClient } from '@tanstack/react-query'
import { publicProfileId } from '../../profile/api/publicProfileApi'
import { discoverPublicCollections, publicCollection, publicCollectionMovies, publicCollections, publicPage, publicPerPage } from '../api/publicCollectionsApi'
import type { PublicCollection, PublicCollectionsResponse } from '../types/publicCollection.types'

export const publicCollectionKeys = {
  discovery: (page: number, perPage: number) => ['public-collections', 'discovery', page, perPage] as const,
  author: (id: number) => ['public-collections', 'author', id] as const,
  detail: (id: number) => ['public-collections', 'collection', id] as const,
  movies: (id: number, page: number) => ['public-collections', 'collection', id, 'movies', page] as const,
}
const policy = { staleTime: 0, gcTime: 0, retry: false, retryOnMount: false, refetchOnMount: 'always', refetchOnWindowFocus: true } as const
const valid = (id: number, page = 1) => publicProfileId(String(id)) === id && publicPage(String(page)) === page
export const publicCollectionDiscoveryOptions = (page: number, perPage = 20) => queryOptions({ ...policy,
  queryKey: publicCollectionKeys.discovery(page, perPage), queryFn: ({ signal }) => discoverPublicCollections(page, perPage, signal),
  enabled: publicPage(String(page)) === page && publicPerPage(String(perPage)) === perPage,
})
export const publicCollectionsOptions = (id: number, page: number) => queryOptions({ ...policy,
  queryKey: [...publicCollectionKeys.author(id), page], queryFn: ({ signal }) => publicCollections(id, page, signal), enabled: valid(id, page),
})
export const publicCollectionOptions = (id: number) => queryOptions({ ...policy,
  queryKey: publicCollectionKeys.detail(id), queryFn: ({ signal }) => publicCollection(id, signal), enabled: valid(id),
})
export const publicCollectionMoviesOptions = (id: number, page: number) => queryOptions({ ...policy,
  queryKey: publicCollectionKeys.movies(id, page), queryFn: ({ signal }) => publicCollectionMovies(id, page, signal), enabled: valid(id, page),
})

export const publicCreatorFilter = (owner: number) => ({ predicate: (query: { queryKey: readonly unknown[]; state: { data: unknown; fetchStatus?: string } }) =>
  query.queryKey[0] === 'public-collections' && (query.queryKey[1] === 'discovery' && (!query.state.data || query.state.fetchStatus === 'fetching' || (query.state.data as PublicCollectionsResponse).data.some(collection => collection.creator.id === owner))
    || query.queryKey[1] === 'author' && query.queryKey[2] === owner
    || query.queryKey[1] === 'collection' && query.queryKey.length === 3 && (query.state.data as PublicCollection | undefined)?.creator?.id === owner),
})

export async function refreshPublicCreator(client: QueryClient, owner: number, current: () => boolean, eligibility: boolean) {
  if (!current()) return false
  const filter = { predicate: (query: { queryKey: readonly unknown[]; state: { data: unknown; fetchStatus?: string } }) => {
    if (query.queryKey[0] !== 'public-collections') return false
    if (query.queryKey[1] === 'discovery') return eligibility || publicCreatorFilter(owner).predicate(query)
    if (query.queryKey[1] === 'author') return query.queryKey[2] === owner
    if (query.queryKey[1] !== 'collection') return false
    const detail = client.getQueryData<PublicCollection>(publicCollectionKeys.detail(Number(query.queryKey[2])))
    // Movie and not-yet-resolved detail reads carry no creator identity themselves.
    return !detail || detail.creator.id === owner
  } }
  await client.cancelQueries(filter)
  if (!current()) return false
  // Compute matches before removing detail data needed to identify movie-page owners.
  const affected = client.getQueryCache().findAll(filter).map(query => query.queryHash)
  const exact = { predicate: (query: { queryHash: string }) => affected.includes(query.queryHash) }
  client.removeQueries({ ...exact, type: 'inactive' })
  void client.resetQueries({ ...exact, type: 'active' })
  return true
}

// Reset active observers as well as evicting inactive entries: removal alone can leave
// an observer rendering its old result. Cancellation prevents late responses restoring it.
export async function refreshPublicCollections(client: QueryClient, owner: number, id: number | undefined, isCurrent: () => boolean) {
  const filter = { predicate: (query: { queryKey: readonly unknown[] }) => query.queryKey[0] === 'public-collections'
    && (query.queryKey[1] === 'discovery' || query.queryKey[1] === 'author' && query.queryKey[2] === owner || id !== undefined && query.queryKey[1] === 'collection' && query.queryKey[2] === id) }
  await client.cancelQueries(filter)
  if (!isCurrent()) return false
  client.removeQueries({ ...filter, type: 'inactive' })
  void client.resetQueries({ ...filter, type: 'active' })
  return true
}

import { useQuery } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { MoviePagination } from '../../movies/components/MoviePagination'
import { MovieState } from '../../movies/components/MovieState'
import { publicCollectionFailure, publicPage, publicPerPage } from '../api/publicCollectionsApi'
import { CollectionCard, CollectionCardSkeleton } from '../components/CollectionCard'
import { publicCollectionDiscoveryOptions } from '../hooks/usePublicCollections'
import '../collections.css'

export default function PublicCollectionsDiscoveryPage() {
  const [params] = useSearchParams()
  const page = publicPage(params.get('page'))
  const perPage = publicPerPage(params.get('per_page'))
  const valid = page !== null && perPage !== null && [...params.keys()].every(key => ['page', 'per_page'].includes(key))
    && params.getAll('page').length <= 1 && params.getAll('per_page').length <= 1
  const result = useQuery({ ...publicCollectionDiscoveryOptions(page ?? 1, perPage ?? 20), enabled: valid })
  const failure = result.isError ? publicCollectionFailure(result.error) : null
  return <section className="public-collection-page collection-discovery-page" aria-labelledby="collection-discovery-title">
    <header className="collection-detail-heading"><p className="eyebrow">Curated by the community</p><h1 id="collection-discovery-title" tabIndex={-1}>Public collections<span className="accent-period">.</span></h1><p className="collection-description">Explore movie collections from VYBE members. Newest collections first.</p></header>
    {!valid ? <MovieState title="Invalid discovery page">Use a page from 1 to 10000 and 1 to 50 collections per page. <Link to="/collections">Reset collection discovery</Link></MovieState>
      : failure ? <MovieState title={failure.title} retry={failure.retry ? () => void result.refetch() : undefined}>{failure.message}</MovieState>
        : result.isPending ? <ul className="collection-grid" aria-label="Loading public collections">{[1, 2, 3, 4, 5, 6].map(i => <CollectionCardSkeleton key={i} />)}</ul>
          : result.data && <>
            <p className="collection-count" role="status">{result.data.meta.total_results} public {result.data.meta.total_results === 1 ? 'collection' : 'collections'}</p>
            {result.data.meta.preview_metadata_unavailable && <p className="collection-public-notice" role="status">Poster information is temporarily unavailable. Collections are still available.</p>}
            {result.data.data.length ? <ul className="collection-grid">{result.data.data.map(collection => <CollectionCard key={collection.id} collection={collection} creator={collection.creator} publicView />)}</ul>
              : <MovieState title={page > 1 ? 'No collections on this page.' : 'No public collections yet.'}>{page > 1 ? <Link to="/collections">Go to the first page</Link> : 'Published collections from VYBE members will appear here.'}</MovieState>}
            <MoviePagination page={page} totalPages={Math.min(result.data.meta.total_pages, 10000)} />
          </>}
  </section>
}

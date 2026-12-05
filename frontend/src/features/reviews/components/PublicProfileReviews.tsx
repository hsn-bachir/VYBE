import { useQuery } from '@tanstack/react-query'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import { publicPage } from '../../collections/api/publicCollectionsApi'
import { MovieCard } from '../../movies/components/MovieCard'
import { MoviePagination } from '../../movies/components/MoviePagination'
import { MovieState } from '../../movies/components/MovieState'
import { publicReviewFailure } from '../api/publicProfileReviewsApi'
import { publicProfileReviewsOptions } from '../hooks/usePublicProfileReviews'
import { ReviewCard } from './ReviewCard'
import '../reviews.css'
import './public-profile-reviews.css'

export function PublicProfileReviews({ id }: { id: number }) {
  const location = useLocation()
  const [params] = useSearchParams()
  const page = publicPage(params.get('reviews_page'))
  const result = useQuery({ ...publicProfileReviewsOptions(id, page ?? 1), enabled: page !== null })
  const failure = result.isError ? publicReviewFailure(result.error) : null
  const firstPage = new URLSearchParams(params); firstPage.delete('reviews_page')
  return <section className="public-profile-reviews" aria-labelledby="public-reviews-title">
    <div className="section-heading"><h2 id="public-reviews-title">Public reviews<span className="accent-period">.</span></h2></div>
    {page === null ? <MovieState title="Invalid review page"><Link to={`${location.pathname}?${firstPage}`} state={location.state}>Go to the first review page</Link></MovieState>
      : failure ? <MovieState title={failure.title} retry={failure.retry ? () => void result.refetch() : undefined}>{failure.message}</MovieState>
        : result.isPending || result.isFetching ? <MovieState title="Loading public reviews…">Gathering this member’s reviews.</MovieState>
          : result.data && <>
            {result.data.meta.metadata_unavailable && <p role="status">Movie information is temporarily unavailable. Reviews are still available.</p>}
            {result.data.data.length ? <div className="public-review-list">{result.data.data.map(review => <div className="public-review-entry" key={review.id}>
              <ul className="public-review-movie"><MovieCard movie={review.movie ?? { tmdb_id: review.tmdb_id, title: `Movie ${review.tmdb_id}`, poster_path: null, backdrop_path: null, overview: null, release_date: null, tmdb_rating: null, tmdb_vote_count: null }} /></ul>
              <ReviewCard review={review} />
            </div>)}</div> : <MovieState title={page > 1 ? 'No reviews on this page.' : 'No public reviews yet.'}>Public reviews are independent of recent activity sharing.</MovieState>}
            <MoviePagination page={page} totalPages={result.data.meta.total_pages} preserveState pageParam="reviews_page" label="Public review pages" />
          </>}
  </section>
}

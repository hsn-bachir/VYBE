import { lazy, Suspense, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import AnimatedContent from '../../components/react-bits/AnimatedContent'
import { Button } from '../../components/ui/Button'
import { useAuth } from '../auth/hooks/useAuth'
import { useLibraryAccessError, useMembership } from '../library/hooks/useLibrary'
import { MovieCarousel, MovieCarouselSkeleton } from '../movies/components/MovieCarousel'
import { MovieState } from '../movies/components/MovieState'
import { movieError } from '../movies/api/moviesApi'
import { recommendationOptions } from './recommendations'
import { socialOptions } from './social'
import { SurpriseSpotlight } from './SurpriseSpotlight'
import './recommendations.css'

const SaveCollectionDialog = lazy(() => import('../collections/components/SaveCollectionDialog'))
const sectionOrder = ['top', 'loved', 'genre', 'actor', 'creators', 'watchlist']

function CardActions({ owner, id, title }: { owner: number; id: number; title: string }) {
  return <details className="recommendation-film-actions">
    <summary aria-label={'Actions for ' + title}>
      <svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="4" cy="10" r="1.4" /><circle cx="10" cy="10" r="1.4" /><circle cx="16" cy="10" r="1.4" /></svg>
      Actions
    </summary>
    <RecommendationActions owner={owner} id={id} title={title} />
  </details>
}
function RecommendationActions({ owner, id, title }: { owner: number; id: number; title: string }) {
  const watched = useMembership(owner, 'watched', id)
  const watchlist = useMembership(owner, 'watchlist', id)
  const [save, setSave] = useState(false)
  return <div className="recommendation-actions">
    <Button className="compact ghost" aria-label={`Watchlist ${title}`} disabled={watchlist.isPending} onClick={() => watchlist.mutate(true)}>Add to watchlist</Button>
    <Button className="compact ghost" aria-label={`Mark ${title} watched`} disabled={watched.isPending} onClick={() => watched.mutate(true)}>Mark watched</Button>
    <Button className="compact ghost" aria-label={`Save ${title} to a collection`} onClick={() => setSave(true)}>Save to collection</Button>
    {(watched.isError || watchlist.isError) && <p role="alert">Could not save. Try again.</p>}
    {save && <Suspense fallback={<span role="status">Opening collections…</span>}><SaveCollectionDialog owner={owner} movie={id} title={title} onClose={() => setSave(false)} /></Suspense>}
  </div>
}
function CircleSection({ owner }: { owner: number }) {
  const result = useQuery(socialOptions(owner))
  useLibraryAccessError(result.error, owner)
  if (!owner || (result.data?.data.length === 0 && !result.data.meta.metadata_unavailable)) return null
  return <section className="movie-section recommendation-section circle-section" aria-labelledby="circle-title">
    <div className="section-heading"><div><h2 id="circle-title">Popular in Your Circle</h2><p>Discover what people you follow have been watching.</p></div></div>
    {result.isError || result.data?.meta.metadata_unavailable
      ? <MovieState title="Circle picks are temporarily unavailable." retry={() => void result.refetch()}>Please try again in a moment.</MovieState>
      : result.isPending ? <MovieCarouselSkeleton label="Loading Circle picks" />
        : <MovieCarousel label="Circle picks" movies={result.data.data.slice(0, 12).map(item => item.movie)} actions={movie => {
          const count = result.data.data.find(item => item.movie.tmdb_id === movie.tmdb_id)?.watched_by ?? 0
          return <><p className="circle-count">Watched by {count} {count === 1 ? 'person' : 'people'} you follow</p>
            <CardActions owner={owner} id={movie.tmdb_id} title={movie.title} /></>
        }} />}
  </section>
}

export default function ForYouPage() {
  const auth = useAuth()
  const owner = auth.data?.email_verified_at ? auth.data.id : 0
  const result = useQuery(recommendationOptions(owner))
  useLibraryAccessError(result.error, owner)
  return <div className="for-you-page">
    <AnimatedContent className="for-you-intro"><p className="eyebrow">Your next great story</p><h1>For You<span className="accent-period">.</span></h1><p>A little of what you love. A little you have yet to discover.</p><Link className="text-link" to="/library">Shape your picks in your library ↗</Link></AnimatedContent>
    {owner > 0 && <SurpriseSpotlight key={owner} />}
    {result.isPending ? <MovieCarouselSkeleton label="Finding your next films" /> : result.isError ? <MovieState title="Your next story is taking a moment." retry={() => void result.refetch()}>{movieError(result.error)}</MovieState>
      : <>{result.data.meta.partial && <p className="freshness-note" role="status">Some movie sources are unavailable. Here are the picks we could find. <button onClick={() => void result.refetch()}>Retry</button></p>}
        {result.data.data.sections.some(section => section.movies.length) ? result.data.data.sections.filter(section => section.movies.length)
          .sort((a, b) => sectionOrder.indexOf(a.id) - sectionOrder.indexOf(b.id)).map(section => <section key={section.id} className="movie-section recommendation-section" aria-labelledby={`recommendation-${section.id}`}>
          <AnimatedContent className="section-heading"><div><p className="eyebrow">{section.id === 'top' ? (result.data.meta.personalized ? 'Picked for your taste' : 'Start exploring') : 'Follow your curiosity'}</p><h2 id={`recommendation-${section.id}`}>{section.title}<span className="accent-period">.</span></h2>{section.explanation && <p>{section.explanation}</p>}</div></AnimatedContent>
          <MovieCarousel label={section.title} movies={section.movies.slice(0, 12)}
            actions={movie => <CardActions owner={owner} id={movie.tmdb_id} title={movie.title} />} />
        </section>) : <MovieState title="A new chapter is on its way.">No eligible films are available right now. <Link to="/discover">Explore Discover</Link> or try again later.</MovieState>}
      </>}
    <CircleSection owner={owner} />
  </div>
}

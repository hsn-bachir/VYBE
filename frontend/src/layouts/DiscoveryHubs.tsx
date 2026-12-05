import { Link, Navigate, Outlet, useLocation } from 'react-router-dom'
import { SecondaryNavigation } from '../components/navigation/SecondaryNavigation'
import { activityView } from '../features/activity/hooks/activityNavigation'
import { useAuth } from '../features/auth/hooks/useAuth'
import symbol from '../assets/symbol.svg'
import AnimatedContent from '../components/react-bits/AnimatedContent'
import { LibraryHeader } from '../features/library/components/LibraryHeader'
import '../features/movies/discover.css'

export function DiscoverHub() {
  const { pathname } = useLocation()
  return <div className="discover-hub discover-page">
    <header className="discover-heading">
      <AnimatedContent className="discover-copy" trigger="mount"><p className="eyebrow">Explore the unexpected</p><h1 id="discover-title">Find your next<br /><span>obsession.</span></h1><p>Every great movie starts with curiosity.</p></AnimatedContent>
    </header>
    <DiscoverTabs />
    <div className="hub-view" key={pathname}><Outlet /></div>
  </div>
}

export function LibraryHub() {
  const { pathname } = useLocation()
  return <div className="library-hub">
    <LibraryHeader />
    <div className="hub-view" key={pathname}><Outlet /></div>
  </div>
}

export function DiscoverTabs() {
  return <SecondaryNavigation label="Discover views" items={[
      { to: '/discover', label: 'Movies' }, { to: '/discover/weather', label: 'Weather Picks' }, { to: '/discover/cinemas', label: 'Nearby Cinemas' },
  ]} />
}

export function DiscoverLocationView({ kind, children }: { kind: 'weather' | 'cinemas'; children: React.ReactNode }) {
  const auth = useAuth()
  const location = useLocation()
  if (auth.data?.email_verified_at) return children
  const weather = kind === 'weather'
  return <>
    {auth.isPending ? <p role="status">Checking your session…</p> : <section className="discover-location-preview">
      <img src={symbol} alt="" />
      <h2>{weather ? 'Movie picks inspired by the weather' : 'Cinemas, maps, and directions'}</h2>
      <p>{weather ? 'See movies inspired by current conditions near you or a city you choose.' : 'Explore cinema venues near you or in another city, then open a map or get directions.'}</p>
      <Link className="button primary" to="/login" state={{ from: location.pathname + location.search }}>Sign in</Link>
    </section>}
  </>
}

export function CommunityHub() {
  const { pathname } = useLocation()
  return <div className="community-hub">
    <header className="hub-heading"><h1>Community<span className="accent-period">.</span></h1>
      <p>Find people, share films, and plan a night together.</p></header>
    <SecondaryNavigation label="Community views" items={[
      { to: '/community/feed', label: 'Feed', includeChildren: true }, { to: '/community/people', label: 'People' },
      { to: '/community/collections', label: 'Collections' }, { to: '/community/movie-nights', label: 'Movie Nights' },
    ]} />
    <div className="hub-view" key={pathname.split('/')[2]}><Outlet /></div>
  </div>
}

export function CommunityIndex() {
  const auth = useAuth()
  if (auth.isPending) return <p role="status">Opening Community…</p>
  return <Navigate replace to={auth.data ? 'feed' : 'collections'} />
}

export function CommunityFeed() {
  const { pathname } = useLocation()
  return <>
    <SecondaryNavigation label="Feed scope" variant="scope" items={[
      { to: '/community/feed', label: 'For Everyone' }, { to: '/community/feed/following', label: 'Following' },
    ]} />
    <div className="hub-view" key={pathname}><Outlet /></div>
  </>
}

export function CommunityMemberView({ children }: { children: React.ReactNode }) {
  const auth = useAuth()
  const location = useLocation()
  if (auth.isPending) return <p role="status">Checking your session…</p>
  return auth.data ? children : <div className="community-signin">
    <h2>Join the conversation</h2>
    <Link className="button primary" to="/login" state={{ from: location.pathname + location.search }}>Sign in</Link>
  </div>
}

export function HubRedirect({ to }: { to: string }) {
  const { search, hash, state } = useLocation()
  return <Navigate replace to={{ pathname: to, search, hash }} state={state} />
}

export function ActivityRedirect() {
  const { search, hash } = useLocation()
  const params = new URLSearchParams(search)
  const view = activityView(params)
  if (view) params.delete('view')
  return <Navigate replace to={{ pathname: view === 'people' ? '/community/people' : '/community/feed/following', search: params.toString(), hash }} />
}

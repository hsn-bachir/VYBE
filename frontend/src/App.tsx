import { lazy, Suspense } from 'react'
import { Route, Routes, Link } from 'react-router-dom'
import { AppLayout } from './layouts/AppLayout'
import { ActivityRedirect, CommunityFeed, CommunityHub, CommunityIndex, CommunityMemberView, DiscoverHub, DiscoverLocationView, HubRedirect, LibraryHub } from './layouts/DiscoveryHubs'
import { LegacyConcierge } from './features/concierge/ConciergeDock'
import { AuthLayout } from './layouts/AuthLayout'
import { LoginPage } from './features/auth/pages/LoginPage'
import { RegisterPage } from './features/auth/pages/RegisterPage'
import { GuestOnly, PublicOrVerified, RequireAuth, RequireAdmin, RequireAdministrator } from './features/auth/guards/AuthGuards'
import { VerificationPage } from './features/auth/pages/VerificationPage'
import { PopularMoviesPage } from './features/movies/pages/PopularMoviesPage'
import { DiscoverPage } from './features/movies/pages/DiscoverPage'
import { MovieState } from './features/movies/components/MovieState'
import { VybeLoader } from './components/branding/VybeLoader'
import { MovieDetailsSkeleton } from './features/movies/components/MovieDetailsSkeleton'
const MovieNightsPage = lazy(() => import('./features/movie-nights/pages/MovieNightsPage'))
const CreateMovieNightPage = lazy(() => import('./features/movie-nights/pages/CreateMovieNightPage'))
const MovieNightDetailPage = lazy(() => import('./features/movie-nights/pages/MovieNightDetailPage'))
const LibraryPage = lazy(() => import('./features/library/pages/LibraryPage'))
const ForYouPage = lazy(() => import('./features/recommendations/ForYouPage'))
const NearbyCinemasPage = lazy(() => import('./features/places/NearbyCinemasPage'))
const WeatherPicksPage = lazy(() => import('./features/recommendations/WeatherSection'))
const FollowingActivityPage = lazy(() => import('./features/activity/pages/FollowingActivityPage'))
const NotificationsPage = lazy(() => import('./features/notifications/pages/NotificationsPage'))
const LibraryOverviewPage = lazy(() => import('./features/library/pages/LibraryOverviewPage'))
const FirebaseVerificationActionPage = lazy(() => import('./features/auth/pages/FirebaseVerificationActionPage').then(module => ({ default: module.FirebaseVerificationActionPage })))
const FirebaseEmailActionPage = lazy(() => import('./features/auth/pages/FirebaseEmailActionPage').then(module => ({ default: module.FirebaseEmailActionPage })))
const ForgotPasswordPage = lazy(() => import('./features/auth/pages/ForgotPasswordPage').then(module => ({ default: module.ForgotPasswordPage })))
const SocialUsernamePage = lazy(() => import('./features/auth/pages/SocialUsernamePage').then(module => ({ default: module.SocialUsernamePage })))
const ProviderConnectionsPage = lazy(() => import('./features/auth/pages/ProviderConnectionsPage').then(module => ({ default: module.ProviderConnectionsPage })))
const InvitationAcceptancePage = lazy(() => import('./features/auth/pages/InvitationAcceptancePage').then(module => ({ default: module.InvitationAcceptancePage })))
const PasswordResetPage = lazy(() => import('./features/auth/pages/PasswordResetPage').then(module => ({ default: module.PasswordResetPage })))
const ProfilePage = lazy(() => import('./features/profile/pages/ProfilePage'))
const PublicProfilePage = lazy(() => import('./features/profile/pages/PublicProfilePage'))
const FollowListPage = lazy(() => import('./features/follows/pages/FollowListPage'))
const PublicCollectionPage = lazy(() => import('./features/collections/pages/PublicCollectionPage'))
const PublicCollectionsDiscoveryPage = lazy(() => import('./features/collections/pages/PublicCollectionsDiscoveryPage'))
const AdminPage = lazy(() => import('./features/admin/pages/AdminPage'))
const AdminMovieInsightsPage = lazy(() => import('./features/admin/pages/AdminMovieInsightsPage'))
const AdminMoviesPage = lazy(() => import('./features/admin/pages/AdminMoviesPage'))
const AdminMovieDetailsPage = lazy(() => import('./features/admin/pages/AdminMovieDetailsPage'))
const AdminActivityAnalyticsPage = lazy(() => import('./features/admin/pages/AdminActivityAnalyticsPage'))
const AdminUsersPage = lazy(() => import('./features/admin/pages/AdminUsersPage'))
const AdminUserDetailsPage = lazy(() => import('./features/admin/pages/AdminUserDetailsPage'))
const ReportsPage = lazy(() => import('./features/moderation/pages/ReportsPage'))
const ReportDetailsPage = lazy(() => import('./features/moderation/pages/ReportDetailsPage'))
const ModerationReviewsPage = lazy(() => import('./features/moderation/pages/ModerationReviewsPage'))
const ModerationActionsPage = lazy(() => import('./features/moderation/pages/ModerationActionsPage'))
const CollectionsPage = lazy(() => import('./features/collections/pages/CollectionsPage'))
const CollectionDetailsPage = lazy(() => import('./features/collections/pages/CollectionDetailsPage'))
const MovieDetailsPage = lazy(() => import('./features/movies/pages/MovieDetailsPage').then(module => ({ default: module.MovieDetailsPage })))
const DiscussionRoomPage = lazy(() => import('./features/discussions/pages/DiscussionRoomPage'))

export default function App() {
  return <Routes>
    <Route element={<PublicOrVerified />}><Route element={<AppLayout />}>
      <Route index element={<PopularMoviesPage />} />
      <Route path="/discover" element={<DiscoverHub />}>
        <Route index element={<DiscoverPage />} />
        <Route path="weather" element={<DiscoverLocationView kind="weather"><Suspense fallback={<VybeLoader label="Opening Weather Picks…" />}><WeatherPicksPage /></Suspense></DiscoverLocationView>} />
        <Route path="cinemas" element={<DiscoverLocationView kind="cinemas"><Suspense fallback={<VybeLoader label="Finding nearby cinemas…" />}><NearbyCinemasPage /></Suspense></DiscoverLocationView>} />
      </Route>
      <Route path="/community" element={<CommunityHub />}>
        <Route index element={<CommunityIndex />} />
        <Route path="activity" element={<ActivityRedirect />} />
        <Route path="feed" element={<CommunityFeed />}>
          <Route index element={<Suspense fallback={<VybeLoader label="Opening activity…" />}><FollowingActivityPage everyone /></Suspense>} />
          <Route path="following" element={<CommunityMemberView><Suspense fallback={<VybeLoader label="Opening activity…" />}><FollowingActivityPage /></Suspense></CommunityMemberView>} />
        </Route>
        <Route path="people" element={<CommunityMemberView><Suspense fallback={<VybeLoader label="Discovering people…" />}><FollowingActivityPage people /></Suspense></CommunityMemberView>} />
        <Route path="collections" element={<Suspense fallback={<VybeLoader label="Discovering collections…" />}><PublicCollectionsDiscoveryPage /></Suspense>} />
        <Route path="movie-nights" element={<CommunityMemberView><Suspense fallback={<VybeLoader label="Opening movie nights…" />}><MovieNightsPage /></Suspense></CommunityMemberView>} />
      </Route>
      <Route path="/users/:id" element={<Suspense fallback={<VybeLoader label="Opening public profile…" />}><PublicProfilePage /></Suspense>} />
      <Route path="/users/:id/followers" element={<Suspense fallback={<VybeLoader label="Opening followers…" />}><FollowListPage /></Suspense>} />
      <Route path="/users/:id/following" element={<Suspense fallback={<VybeLoader label="Opening following…" />}><FollowListPage /></Suspense>} />
      <Route path="/collections" element={<HubRedirect to="/community/collections" />} />
      <Route path="/collections/:id" element={<Suspense fallback={<VybeLoader label="Opening public collection…" />}><PublicCollectionPage /></Suspense>} />
      <Route path="/movies/:tmdbId" element={<Suspense fallback={<MovieDetailsSkeleton />}><MovieDetailsPage /></Suspense>} />
      <Route element={<RequireAuth />}>
        <Route path="/movies/:tmdbId/discussion" element={<Suspense fallback={<VybeLoader label="Opening the discussion…" />}><DiscussionRoomPage /></Suspense>} />
        <Route path="/movie-nights" element={<HubRedirect to="/community/movie-nights" />} />
        <Route path="/movie-nights/new" element={<Suspense fallback={<VybeLoader label="Opening movie nights…" />}><CreateMovieNightPage /></Suspense>} />
        <Route path="/movie-nights/:nightId" element={<Suspense fallback={<VybeLoader label="Opening movie nights…" />}><MovieNightDetailPage /></Suspense>} />
        <Route path="/notifications" element={<Suspense fallback={<VybeLoader label="Opening notifications…" />}><NotificationsPage /></Suspense>} />
        <Route path="/activity" element={<ActivityRedirect />} />
        <Route path="/for-you" element={<Suspense fallback={<VybeLoader label="Finding your next story…" />}><ForYouPage /></Suspense>} />
        <Route path="/concierge" element={<LegacyConcierge />} />
        <Route element={<RequireAdmin />}>
          <Route path="/admin" element={<Suspense fallback={<VybeLoader label="Opening administration…" />}><AdminPage /></Suspense>} />
          <Route path="/admin/reports" element={<Suspense fallback={<VybeLoader label="Opening reports…" />}><ReportsPage /></Suspense>} />
          <Route path="/admin/reports/:id" element={<Suspense fallback={<VybeLoader label="Opening report…" />}><ReportDetailsPage /></Suspense>} />
          <Route path="/admin/reviews" element={<Suspense fallback={<VybeLoader label="Opening reviews…" />}><ModerationReviewsPage /></Suspense>} />
          <Route path="/admin/actions" element={<Suspense fallback={<VybeLoader label="Opening history…" />}><ModerationActionsPage /></Suspense>} />
          <Route element={<RequireAdministrator />}>
            <Route path="/admin/movies" element={<Suspense fallback={<VybeLoader label="Opening movies…" />}><AdminMoviesPage /></Suspense>} />
            <Route path="/admin/movies/:tmdbId" element={<Suspense fallback={<VybeLoader label="Opening metadata…" />}><AdminMovieDetailsPage /></Suspense>} />
            <Route path="/admin/movie-insights" element={<Suspense fallback={<VybeLoader label="Opening movie insights…" />}><AdminMovieInsightsPage /></Suspense>} />
            <Route path="/admin/activity-analytics" element={<Suspense fallback={<VybeLoader label="Opening activity analytics…" />}><AdminActivityAnalyticsPage /></Suspense>} />
            <Route path="/admin/users" element={<Suspense fallback={<VybeLoader label="Opening users…" />}><AdminUsersPage /></Suspense>} />
            <Route path="/admin/users/:id" element={<Suspense fallback={<VybeLoader label="Opening account…" />}><AdminUserDetailsPage /></Suspense>} />
          </Route>
        </Route>
        <Route path="/profile" element={<Suspense fallback={<VybeLoader label="Opening your profile…" />}><ProfilePage /></Suspense>} />
        {import.meta.env.VITE_AUTH_IDENTITY_PROVIDER === 'firebase' && <Route path="/account/connections" element={<Suspense fallback={<VybeLoader label="Opening account connections…" />}><ProviderConnectionsPage /></Suspense>} />}
        <Route path="/library" element={<LibraryHub />}>
          <Route index element={<Suspense fallback={<VybeLoader label="Opening your library…" />}><LibraryOverviewPage /></Suspense>} />
          <Route path="watchlist" element={<Suspense fallback={<VybeLoader label="Opening your library…" />}><LibraryPage key="watchlist" kind="watchlist" /></Suspense>} />
          <Route path="watched" element={<Suspense fallback={<VybeLoader label="Opening your library…" />}><LibraryPage key="watched" kind="watched" /></Suspense>} />
          <Route path="collections" element={<Suspense fallback={<VybeLoader label="Opening collections…" />}><CollectionsPage /></Suspense>} />
          <Route path="collections/:id" element={<Suspense fallback={<VybeLoader label="Opening collection…" />}><CollectionDetailsPage /></Suspense>} />
        </Route>
      </Route>
      <Route path="/cinemas" element={<HubRedirect to="/discover/cinemas" />} />
      <Route path="*" element={<MovieState title="This scene doesn’t exist."><Link to="/">Find your way back to the movies</Link></MovieState>} />
    </Route></Route>
    <Route element={<GuestOnly />}><Route element={<AuthLayout />}>
      <Route path="/login" element={<LoginPage />} />
      <Route path="/register" element={<RegisterPage />} />
      {import.meta.env.VITE_AUTH_IDENTITY_PROVIDER === 'firebase' && <Route path="/auth/social/username" element={<Suspense fallback={<VybeLoader label="Opening account setup…" />}><SocialUsernamePage /></Suspense>} />}
    </Route></Route>
    <Route element={<AuthLayout />}>
      <Route path="/invitation/accept" element={<Suspense fallback={<VybeLoader label="Opening invitation…" />}><InvitationAcceptancePage /></Suspense>} />
      <Route path="/password/reset" element={<Suspense fallback={<VybeLoader label="Opening password reset…" />}><PasswordResetPage /></Suspense>} />
      {import.meta.env.VITE_AUTH_IDENTITY_PROVIDER === 'firebase' && <Route path="/password/forgot" element={<Suspense fallback={<VybeLoader label="Opening password recovery…" />}><ForgotPasswordPage /></Suspense>} />}
      {import.meta.env.VITE_AUTH_IDENTITY_PROVIDER === 'firebase' && <Route path="/verify-email/action" element={<Suspense fallback={<VybeLoader label="Opening email verification…" />}><FirebaseVerificationActionPage /></Suspense>} />}
      {import.meta.env.VITE_AUTH_IDENTITY_PROVIDER === 'firebase' && <Route path="/auth/action" element={<Suspense fallback={<VybeLoader label="Opening email action…" />}><FirebaseEmailActionPage /></Suspense>} />}
      <Route path="/verify-email" element={<VerificationPage state="pending" />} />
      <Route path="/verify-email/success" element={<VerificationPage state="success" />} />
      <Route path="/verify-email/error" element={<VerificationPage state="error" />} />
    </Route>
  </Routes>
}

# React frontend architecture — Milestone 1

**Current social branch (2026-11-27):** implemented routes include public `/collections`, `/collections/:id`, `/users/:id`, `/users/:id/followers`, `/users/:id/following`, authenticated `/activity`, and private-profile activity controls. Public profiles distinguish visible public reviews from opt-in shared activity; collection/review/activity pagination uses separate parameters. Query families remain isolated and cancellable, with confirmed-write synchronization and session cleanup. Admin eligibility changes refresh public identity, collections, reviews, relationships and activity, including unresolved reads. See [social contracts](../api/social-contracts.md) and [integrated audit/manual checklist](../development/m4.7-social-acceptance-audit.md). All 426 frontend tests/lint/type/build pass; browser/responsive/keyboard and developer sign-off remain open. No browser control was used. Historical route/OAuth examples below are not the current full route or implemented Firebase feature inventory; `App.tsx` and current auth contracts are authoritative.

M7.6 adds lazy administrator Movies list and metadata detail routes, using owner-scoped management queries and existing shared UI. Refresh retains the loaded metadata while pending and invalidates affected management and insight queries after success. See the [management contract](../api/admin-movies.md).

**Status:** Authentication and the full movie discovery vertical slice are implemented.

## Boundaries

Authentication is implemented with React Router, Axios, TanStack Query and Tailwind. `src/features/auth` owns API calls, hooks, forms and guards; shared inputs/buttons and layouts live outside the feature. Vitest API/rendering tests run with `npm test`. The movie feature supplies popular, search and detail routes using the public Core API.

`GuestOnly` directs an unverified signed-in user to `/verify-email`, and `PublicOrVerified` allows guests on public pages while redirecting unverified sessions to the verification experience. `RequireAuth` is the reusable guard for future verified-only account pages. Success is shown only after `/auth/me` confirms a verification timestamp; focus refreshes status without polling. The shared `VybeLogo` component uses the supplied full logo in authentication layouts and the symbol in compact navigation. The supplied icon is the favicon.

- Browser calls **only Core Laravel API** (`http://localhost:8000/api/v1`); it never queries Catalog (`:8001`), MySQL, or TMDB directly. The Core façade owns the public movie routes.
- Axios client in `src/lib/api/` handles common base URL, JSON headers, credentials, CSRF support and normalized error extraction.
- TanStack Query caches **remote API response state**; local UI state remains in components/hooks. React Router handles navigation.
- Auth state must be resolved from `GET /api/v1/auth/me`, not a local storage token.
- Shared layouts/navigation and design tokens live outside domain modules.

## Feature-Based Organization

Every substantial feature starts under `src/features/<feature-name>/` and groups files by responsibility. Use `api/`, `components/`, `hooks/`, `pages/`, `types/`, and `guards/` where they contain real code. Keep route-level screens in `pages/`; place shared UI in `src/components/`, shared layouts in `src/layouts/`, and shared HTTP infrastructure in `src/lib/`. Avoid root-level feature-file piles, empty folders, and abstractions without a concrete use. Follow existing naming and relative import conventions.

## Representative source tree

```text
frontend/src/
  components/
    branding/VybeLogo.tsx
    ui/                 # shared Button and Input
  layouts/              # AppLayout and AuthLayout
  features/
    auth/
      api/authApi.ts
      components/AuthForm.tsx
      guards/AuthGuards.tsx
      hooks/useAuth.ts
      pages/            # LoginPage, RegisterPage, VerificationPage
      types/auth.types.ts
      tests/Auth.test.tsx
  lib/api/client.ts      # single Axios instance and error normalization
```

Avoid turning every primitive into an abstract component. No global Redux store without concrete justification.

## Routes

| Path | Screen | Auth |
| --- | --- | --- |
| `/` | Movie home / popular | Public |
| `/discover` | Search and results | Public |
| `/movies/:tmdbId` | Details | Public |
| `/login` | Email/password sign in | Guest-friendly |
| `/register` | Email/password registration | Guest-friendly |
| `*` | Not found | Public |

Display disabled OAuth options labelled **Coming soon**; they must not initiate fake login.

## Data flow

`screen → feature hook (useQuery/useMutation) → typed API function → shared Axios → Laravel JSON`. Use query keys with parameters: `['movies','popular',page]`, `['movies','search',query,page]`, `['movies','detail',tmdbId]` (exact keys may evolve). Debounce user typing; reset page to 1 when query changes; ignore stale responses rather than allowing them to overwrite newer queries.

Client-side stale-time improves UX but is not a replacement for server metadata and provider ranking caches. Local UI may render stale results with appropriate refetch behavior.

### SPA authentication

Initialize `/sanctum/csrf-cookie` before registration/login/logout state-changing requests. Axios `withCredentials: true` and `withXSRFToken: true` with matching domain/CORS setup. Recheck `/auth/me` on initial load. Clear relevant cached auth query on logout and handle 401/419 respectfully; do not cause endless redirect/refetch loops. No session bearer tokens in localStorage.

## UI foundation

`AppLayout` provides consistent responsive navigation, content width and footer/About credits. `AuthLayout` provides consistent registration/login flow. `MovieCard`, posters, section titles, forms, feedback, loading skeletons, empty/error/retry states share tokens from [design system](../design/design-system.md). Accessible labels, semantic roles, visible keyboard focus, meaningful poster alt text and reduced-motion behavior are required.

## Quality gates

### Cinematic homepage refinement

Home uses `BrandHero` with the supplied `hero.png` artwork via a full-resolution WebP derivative, `Spotlight` with up to five suitable movies from the first popular response, an independently loaded Coming Soon section, and the existing Popular Load More feed. Upcoming reuses Discover's cached first page and shows six eligible movies with release dates. The headline, description and title-only search remain HTML. Enter and the search button navigate to Discover with the query encoded in the URL. No movie metadata request is made to construct the brand hero. See the [advanced discovery contract](../api/movie-discovery.md) for categories, filters, sorting, URL state, cache sharing and limitations.

`popularFeedOptions` uses TanStack `useInfiniteQuery`, starts at page 1, stops at the provider's last page/500-page boundary or an empty response, and deduplicates appended IDs without reordering movies. It can reuse an existing page-one query. Loaded pages remain cached for ten minutes after leaving; remounting does not refetch the whole feed. Next-page errors retain existing cards and expose a retry. Appending preserves the current viewport, and detail return navigation restores the cached feed and its browsing position.

The sticky navigation retains the supplied logo and only available destinations. `MovieNavigation` measures link positions and moves a single underline with transform/scale rather than mounting a new indicator. Resize measurement snaps; route changes tween over the shared 550ms navigation token. Discover page changes preserve the query and scroll/focus the results region below the sticky header, including browser back/forward; typing does not move focus.

Spotlight uses no detail requests. It prefers valid backdrops, titles, ratings and overviews, with graceful sparse-data fallback. Playback advances at the current 10-second interval with a 1100ms overlapping backdrop crossfade and a small vertical copy reveal. Its stage fills the entire carousel, including the controls and progress line. The controls overlay the image; a continuous bottom gradient supplies contrast without a separate footer. `prepareBackdrop` matches responsive image sources and waits for decoding before committing a scene; an eight-second bound or failed request preserves the current scene. The outgoing image remains opaque underneath until the fade finishes, then is released. Only the next backdrop is warmed. Latest-request guards ignore superseded/unmounted work; cached readiness distinguishes image resolutions. Hover, focus, hidden tabs, explicit pause, image preparation and reduced motion suspend playback. A hidden tab resets progress and gives the returning viewer a full interval. Only manual changes update polite screen-reader status. Controls remain accessible; one movie disables unnecessary rotation.

Discover's empty-query presentation is now full category browsing through `useDiscoverMovies`, reusing the first cached infinite Popular page or the existing popular endpoint for unfiltered Popular. Other categories/filter combinations use Core's Discover endpoint. It never calls search with an empty query and does not create a recommendation algorithm. Search results replace browse results while the search panel and heading wrappers remain mounted, preventing entrance replay on pagination/query updates. The introduction and search use the established GSAP entrances; reduced-motion and keyboard focus bypass entrance delays. Browse filters/sorting and pagination live in the URL, with a compact responsive advanced panel. Home's Upcoming section shares the same page-one query as Discover Upcoming.

Official React Bits `AnimatedContent` and `SpotlightCard` adaptations live in `src/components/react-bits`, with revision/license notes. GSAP/ScrollTrigger powers once-only 900ms, 18px entrances on section introductions and detail information; keyboard focus completes a reveal immediately. Discover search mounts the smoothed low-intensity violet pointer light. Touch/coarse pointers and reduced motion disable it. No continuous ambient effect is enabled. Shared preferences live in `src/hooks`, and `src/styles/motion.css` centralizes timings. React Bits MCP was unavailable, so the official source repository supplied the components.

### Movie discovery implementation

`src/features/movies/` contains typed API functions, image helpers, TanStack Query hooks/options, reusable cards/grids/images/pagination/search/states, and the popular/search/detail pages. All metadata requests use the existing credentialed Axios client and Core's public API. Only credential-free image CDN requests reach TMDB from the browser. Client queries remain fresh for 60 seconds, cancel obsolete requests and disable automatic retries; the server owns metadata/ranking freshness. Invalid IDs/pages and empty queries do not trigger movie calls.

Search debounces edits for 350 ms, normalizes whitespace, resets pagination on query changes and stores `query`/`page` in the URL. Pagination retains the query; browser back/forward restores input and results. Detail links retain discovery context. A safe generic error/retry state distinguishes an unknown movie from service unavailability; hydrated stale detail remains usable with a discreet notice.

The existing AppLayout provides Home/Discover/account navigation, focus/scroll handling, a skip link and an accessible About & credits section with official TMDB attribution. Existing guards preserve guest access and verification redirects. The full approved SVG logo, compact symbol and favicon are retained. Motion follows the installed transitions-dev/transitions-polish guidance, tuned to the requested calmer pacing: 240ms feedback, 360ms card motion, 550ms navigation, 900ms entrances and 1100ms scene fades. Reduced-motion removes animation and transforms. The existing symbol loader remains; the signature ribbon animation is postponed. GSAP is the sole added animation dependency; Lottie is not used.

Vitest tests API parameters, cancellation, query caching, page/ID boundaries, rendering and auth coexistence. `frontend/tests/movie-discovery.browser.mjs` exports reusable isolated Playwright acceptance checks; import `runMovieDiscoveryChecks` in an available Playwright host and pass its `page` and optional Vite URL. It intercepts only test HTTP responses, never seeds application data. Browser checks cover debounce, navigation/history, responsive overflow, image failures, error retry and guards. Its fixture data is test-only.

Frontend uses Oxlint (`npm run lint`), TypeScript (`npx tsc -b --noEmit`), Vite (`npm run build`) and Vitest (`npm test`). API/rendering tests and reusable Playwright acceptance checks are implemented; live provider/email acceptance remains manual. All delivered pages must use real API calls; local mocks are permissible only in isolated tests or design previews explicitly marked as such.

M3.3 adds the guarded /for-you route and private owner-scoped recommendation query. Existing library, collection and rating mutations remove confirmed exclusions and refresh the feed; movie cards, skeletons and React Bits entrances are reused. See [the recommendation contract](../api/recommendations.md).

M7.1–M7.3 extend `/admin` with platform totals for administrators and add the lazy `/admin/movie-insights` route behind the shared administrator-only guard. The page reuses `AdminShell`, `MovieImage`, shared feedback controls and existing movie detail links. Insights use a separate, cancellable `['admin', ownerId, 'movie-insights']` query and render the API's order, counts and raw VYBE averages. The panels use the available content width and preserve ranked rows through Catalog misses and service failures. See the [administration statistics contract](../api/admin-movie-insights.md).

M7.4 adds a genre ranking below Movie Insights with a separate `['admin', ownerId, 'genre-insights']` query and visible cohort and metadata coverage. M7.5 adds the lazy `/admin/activity-analytics` route using a cancellable `['admin', ownerId, 'activity-analytics', range]` query. The activity chart uses server-provided UTC dates, range and category buttons, a native date selector, and keyboard navigation between exact daily counts. Both reuse the existing shell, administrator guard and feedback components. See the [administration statistics contract](../api/admin-movie-insights.md).

## Notification Center (2026-11-28)

The `features/notifications` module contains explicit DTO projection, existing Core Axios transport, viewer-private query/cache and read-mutation helpers, shared notification rows/list, a navbar bell/disclosure, a lazy authenticated history page, scoped semantic-token CSS and focused tests. AppLayout is the sole unread polling owner; MovieNavigation is unchanged. The optional typed `Access.can_read_notifications` fails closed until a successful true server capability. Restricted eligible recipients retain read access.

Count polling is 30 seconds while visible/online, with focus/reconnect and shared Retry-After backoff. Recent content revalidates after count success only while its panel is mounted; history has no background timer. Query keys include viewer, page size and string boundary; AbortSignal, session-object checks, account-switch cleanup and authoritative-denial removal prevent old-account updates. Read-state mutations use server 204 confirmation and boundary capture; successful writes survive refresh errors without invented timestamps/counts. Profile/admin identity and eligibility hooks synchronize only notification projections in addition to their existing work.

Disclosure content uses nonmodal dialog semantics and ordinary Tab controls, Escape/outside/focus-leave dismissal and appropriate focus return. Styling uses existing tokens, a fixed-size count trigger, bounded panel/scroll region and narrow-screen inset treatment. Unit markup and event/timer harnesses are not browser or responsive evidence; 390/768/1024/1440 px acceptance remains open. See [API/runtime contract](../api/social-contracts.md#notification-center-frontend-2026-11-28) and [audit/checklist](../development/m4.7-social-acceptance-audit.md#notification-center-frontend-2026-11-28). Developer verified the existing notification migration as batch 5 with zero initial rows; no migration/data write was performed in the frontend stage.

## Unified notifications Phase 1 (2026-11-29)

The existing notification feature now projects a discriminated follow/report-reviewed DTO. System rows use neutral wording, decorative shield, time/read state and the existing read button, without an admin, actor or content link. Full history supports All/Social/System URL categories, resetting the string pagination boundary on category change and isolating category cache keys. Dropdown/bell layout and the separately committed full-width shell remain unchanged; compact recent content stays on All.

Unread count and read-all remain global, explicitly labeled in category history. Existing 30-second polling, recent revalidation, shared Retry-After deadline, AbortSignal/session checks and private cache cleanup remain. Actor-specific identity synchronization now safely ignores actorless system records; eligibility resets still refresh all affected projections. Unknown future kinds preserve valid rows and server cursor progression with an explicit reload notice; they cannot render as fake follow/report events. Current backend kinds remain only follow/report_reviewed.

Coordinate schema-first backend/frontend rollout and old-tab reload: legacy strict clients reject the new kind. This stage performs no browser automation or live moderation/notification writes; static/component/query-timer tests do not establish responsive or screen-reader acceptance. See [contracts](../api/social-contracts.md#unified-notifications-phase-1-moderation) and [M4.7 audit](../development/m4.7-social-acceptance-audit.md#unified-notifications-phase-1-moderation). Movie Night categories/notification integration remain separately approved future work.


### Movie Night notifications in the existing center

The existing notification union/API projection now includes the six Movie Night kinds and a minimal explicit event projection, retaining exact follow/report DTOs and string notification IDs. The same NotificationList renders current-title messages and a token-styled calendar glyph; all six belong to System. Safe route construction uses can_view_details, and session-checked same-tab navigation reuses Movie Night purge/generation guards before displaying destination data. No backend, route, CSS layout, new API, dependency or polling change. [Frontend-stage evidence and remaining browser/deployment gates](../development/m5-movie-night-notifications-frontend.md).

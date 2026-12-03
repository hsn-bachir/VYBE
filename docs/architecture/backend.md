# Backend architecture — Core and Catalog

**Current social branch (2026-11-27):** M4 public identity, public custom collection discovery/detail/movies, follow graph, default-off activity sharing, transactional recording, authorized Following/public-profile activity and independent public-profile reviews are implemented in Core. Public resources are explicit projections; SQL eligibility/source checks and bounded Catalog enrichment preserve privacy. M4.7 corrects fresh public collection authorization after enrichment; read handlers hold no transaction across external I/O. See [social contracts](../api/social-contracts.md) and [integrated audit](../development/m4.7-social-acceptance-audit.md) for exact full three-engine verification, defects and remaining manual/CI/deployment gates. No Catalog/authentication/ranking architecture change; these unmerged branch results do not imply release acceptance. Historical milestone examples below predate these additions.

M7.6 adds administrator movie-management routes through the existing Core HTTP adapter. Catalog owns local search, pagination, freshness and explicit refresh. Core owns permissions, CSRF, write throttling and refresh audits. The existing Catalog detail lock, normalizer and persistence path serve manual refresh. See the [management contract](../api/admin-movies.md).

**Status:** Core authentication, public movie forwarding, the independent Catalog and React discovery are implemented.

Advanced browse adds `GET /movies/discover` to both versioned movie surfaces. Separate FormRequests validate/normalize the same allowlisted contract in each service; Core forwards over the existing authenticated client. Catalog builds provider filters, reuses ranking normalization/batched persistence, and caches canonical filter/page snapshots. Plain Popular discovery shares the original popular ranking cache. No migration, shared database access or new dependency is introduced. See [discovery semantics, caching and future FYP reuse](../api/movie-discovery.md).

## Core API (`backend/`)

Independently runnable Laravel application on `http://localhost:8000`, connected to `vybe_core`. It is the sole browser-facing API and owns Sanctum sessions and users. Its responsibilities are registration/login/logout/me, validation, authentication throttles, and a public movie façade that requests Catalog through a server-configured `MovieCatalogClient`.

```text
backend/app/
  Http/Controllers/Api/V1/AuthController.php
  Http/Controllers/Api/V1/MovieController.php  # HTTP adapter; no TMDB logic
  Http/Requests/Auth/{LoginRequest,RegisterRequest}.php
  Http/Requests/Movies/{SearchMoviesRequest,ListMoviesRequest}.php
  Http/Resources/UserResource.php
  Models/User.php
  Integrations/MovieCatalog/MovieCatalogClient.php
```

The movie façade validates parameters and translates Catalog failures, but never queries Catalog's database, stores movie metadata, or makes direct TMDB requests.

### Sanctum stateful SPA

Core email/password authentication is now implemented. See [authentication implementation](authentication.md) for route middleware, validation, rate limits, session lifecycle and test coverage. Public movie forwarding is implemented through the Catalog HTTP adapter.

React runs at `http://localhost:5173` and calls the Core API at `http://localhost:8000`. Browser first calls **`GET /sanctum/csrf-cookie`**, then sends cookie-backed credentialed POSTs and receives normal session cookies. Configure `statefulApi()`, allowed CORS origins with credentials, `SANCTUM_STATEFUL_DOMAINS`, and a common browser hostname. Use `SESSION_DOMAIN` unset for local `localhost`. Login regenerates session; logout invalidates it and regenerates CSRF token. No bearer JWT/localStorage scheme.

### Core → Catalog HTTP

Configured base URL `MOVIE_CATALOG_URL=http://localhost:8001`, token `MOVIE_CATALOG_TOKEN` (secret, Core only). Call `GET /api/internal/v1/movies/*` with `X-VYBE-Service-Token`. Bound connection/read timeouts. Do not expose internal URI/token or raw upstream errors to the SPA. Catalog 404 maps to public 404; Catalog unavailable maps to public 503; validation stays 422. No blind retries on writes; GET retries should be tightly bounded.

## Catalog API (`services/movie-catalog/`)

Separate Laravel process on `http://localhost:8001`, connected to **`vybe_movies` only**. The Catalog provides normalized TMDB movie data and persistent caching. Its internal business routes are protected by `EnsureInternalCatalogToken` middleware using a nonempty token configured at runtime and constant-time comparison.

```text
services/movie-catalog/app/
  Http/Controllers/Internal/V1/MovieController.php
  Http/Requests/Movies/{SearchMoviesRequest,ListMoviesRequest,ShowMovieRequest}.php
  Http/Resources/{MovieResource,MovieSummaryResource}.php
  Http/Middleware/EnsureInternalCatalogToken.php
  Models/Movie.php
  Services/MovieService.php
  Integrations/Tmdb/{TmdbClient,MovieNormalizer}.php
  Exceptions/{MovieNotFound,UpstreamUnavailable}.php
services/movie-catalog/config/catalog.php
services/movie-catalog/routes/api.php
```

Catalog has **no users migration, no Sanctum browser session handling, and no OAuth code**. Its DB may include necessary framework cache/jobs tables. Middleware must protect all `/api/internal/v1/` business routes. `/up` is a separate Laravel liveness endpoint, not a movie API.

### TMDB/cache semantics

- `tmdb_id` unique on `movies`, cache full detail with `metadata_fetched_at` for 7 days by default; only successful full detail hydration refreshes the timestamp.
- Summary/list upserts update fields actually provided and never erase hydrated data; use unique-index-safe upserts under concurrent requests.
- `popular` and `search` are **TMDB-ranked**, stored as ordered identifiers/responses in a distinct short-lived cache (default 15 minutes; page and normalized query in cache key).
- Upstream 404 is not a timeout/503; stale details can be served during provider outages when a DB copy exists, marked `meta.stale`.
- Set strict provider timeouts and bounded retries. Use Laravel HTTP fakes in tests, not live TMDB.

## Quality requirements

### Implemented Core movie adapter

`Integrations/MovieCatalog/MovieCatalogClient.php` calls Catalog's three internal movie routes using native Laravel HTTP and server-only `movie_catalog` configuration. Controllers and movie FormRequests expose guest-accessible `/api/v1/movies/popular`, `/search` and `/{tmdb_id}`. No movie model, table, provider client or metadata cache is added to Core.

M2.0 also adds `MovieCatalogClient::summaries()` for the internal `POST /api/internal/v1/movies/summaries`. It reuses the same transport/summary validation, accepts at most 50 IDs, skips HTTP for empty pages, verifies complete found/missing coverage and restores caller ordering. Catalog performs one cache-only database query and never hydrates batch misses. No public Core batch route exists. See the [batch contract](../api/catalog-batch-summaries.md); M2.1 LibraryService consumes it for lists and new-reference confirmation; later modules remain [planned](milestone-2.md). See [movie experience](../api/movie-experience.md) for the additive media boundary.

The adapter makes one HTTP attempt: 2-second connection / 12-second overall timeout by default, configurable via `MOVIE_CATALOG_CONNECT_TIMEOUT_SECONDS` and `MOVIE_CATALOG_TIMEOUT_SECONDS`. The default accommodates Catalog's two 5-second provider attempts. Catalog errors, connection failures and malformed envelopes map to safe 503; genuine detail `MOVIE_NOT_FOUND` maps to 404 and recognized validation fields map to safe 422. It validates and selects DTO fields, preserves order/pagination/stale flags, and never relays arbitrary headers or upstream diagnostic messages. Catalog remains the sole owner of freshness and rankings.

Implemented Catalog policy: English (`en-US`), page 1–500, trimmed/whitespace-collapsed search up to 200 characters, positive int32 TMDB IDs. Ranking snapshots preserve provider order and expire without a stale-list fallback. Summary upserts omit null/absent fields and do not touch detail freshness. Detail refreshes use a nonblocking per-ID cache lock and 30-second failure cooldown; contenders receive hydrated stale details or 503. A genuine detail 404 remains 404 even when an old row exists.

The TMDB client uses bearer auth, 2-second connection/5-second request timeouts and at most two attempts for connection failures or HTTP 500/502/503/504. Provider 429 and `Retry-After` defer calls through the shared Catalog cache. Authentication failures and malformed payloads map to controlled 503; unexpected errors have a safe 500 JSON envelope. No local client rate limiter is added. All provider tests use Laravel HTTP fakes.

Core's HTTP adapter is implemented independently of the Catalog. Core should allow for two provider attempts (about 10.2 seconds at default settings), bound its own timeout and avoid retry amplification. See the [Catalog README](../../services/movie-catalog/README.md) for configuration and runnable checks.

Separate MySQL migration test jobs for Core and Catalog, plus PHP tests. PHPUnit may still default to SQLite `:memory:`; a MySQL migration job is not proof the entire PHPUnit suite uses MySQL. Add integration coverage deliberately. No dangerous database reset outside disposable test DBs.

Read [public/internal contracts](../api/contracts.md) and [database ownership](../database/schema.md).

M3.3 For You is implemented by Core preference/scoring/section services and one bounded Catalog candidate endpoint. See [recommendation ownership, contracts and cache policy](../api/recommendations.md). No new database tables or services are introduced.

M7.1–M7.3 extend the existing moderation overview with administrator-only Core totals and add a separate administrator-only movie insights read. The overview remains independent of Catalog. `AdminMovieInsights` ranks Core watched history and VYBE ratings in SQL, then uses one cache-only Catalog summary batch to enrich the two bounded lists. A Catalog failure leaves the aggregate results available. The API sends only movie IDs to Catalog and exposes allowlisted display metadata with the rankings. See the [administration statistics contract](../api/admin-movie-insights.md).

M7.4 uses Core's watched aggregate to select up to 50 movies and fetches their persisted genre associations through a separate internal Catalog batch. Catalog receives only TMDB IDs. Core sums the watched activity and reports both cohort and metadata coverage. M7.5 uses one Core database statement to aggregate retained records by UTC day and count distinct contributors. Each read has its own administrator route and payload. See the [administration analytics contracts](../api/admin-movie-insights.md).

## Recipient-owned social notifications (2026-11-28)

Core adds a relational `social_notifications` table and route -> NotificationRequest -> NotificationController -> SocialNotificationService -> SocialNotificationResource path. This is separate from consent-controlled Following Activity. The existing follow transaction writes one lifetime follower notification only for a newly created edge, with sorted user locks, independent uniqueness and atomic rollback; no external delivery/queue/provider I/O. Read APIs enforce current recipient/actor eligibility and owner isolation; read mutations lock the recipient, and bulk read uses an explicit ID boundary. PublicProfileResource remains the actor identity allowlist. `/me/access` adds only `can_read_notifications`; authentication mechanisms stay unchanged.

The standard Laravel Notifiable account-email functionality remains in place; it is not repurposed into a competing generic delivery platform. Known live Movie Night work has pull-based invitations and no notification delivery. Future event/moderation integrations require coordinated source/deduplication design; current pair/kind uniqueness is not event-specific. See [contracts](../api/social-contracts.md#social-notifications-backend-2026-11-28) and [schema/rollout](../database/schema.md#social-notifications). Migration deployment and frontend/manual M4.7 acceptance remain pending.

## Moderation acknowledgement integration (2026-11-29)

The existing Core notification module adds only `report_reviewed`. A new nullable report reference and source unique preserve lifetime follower storage. Kind-specific SQL predicates shared by list/count/read enforce current closed-report ownership independently of public actor/review visibility. The system Resource exposes no report ID, outcome, moderator or administrative data; Follow projection remains exact. History-only category filtering precedes keyset pagination, while count/read-all/boundary remain global.

Moderation resolve/dismiss add a bounded sorted moderator/reporter user-lock prefix before existing actor authorization and review/report locks. Revalidate the source owner under the report lock, persist the existing action/audit, then write one eligible-recipient acknowledgement in the same transaction. Notification failure rolls back the complete change; duplicates/idempotent returns cannot reactivate or duplicate history. This retains notification recipient serialization before ID allocation and avoids user locks after review/report locks. No network/queue/provider call, Movie Night producer or unrelated moderation behavior is introduced. The new migration is pending in development. See [source/privacy/rollout contract](../api/social-contracts.md#unified-notifications-phase-1-moderation).


### Movie Night notification source ownership

The backend notification extension keeps Movie Night transitions and notification fan-out in one Core transaction. Discovery precedes that transaction (avoiding a stale MySQL read view), sorted user prelocks precede AccountAccess and the parent event, and fresh child reads reject an expanded recipient set instead of taking late user locks. Follow/report producers already use compatible sorted prelocks; inbox writes lock only their recipient. Internal event sequences separate repeated occurrences, and shared inbox SQL predicates enforce current source/recipient authorization. No queue, network I/O, Catalog or new notification system is introduced. See [contract](../api/social-contracts.md#m5-movie-night-notifications--backend-stage-2026-12-02) and [backend verification](../development/m5-movie-night-notifications-backend.md). Frontend and development migration are separate pending stages; review hidden/restored notifications remain M7 work.

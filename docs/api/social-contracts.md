# M4 social contracts

**Status (2026-11-27):** M4.0 initial contract approved and documented. M4.1 Core endpoint and frontend integration are implemented, with developer-confirmed manual local acceptance; team review and CI remain pending. M4.2 backend/frontend are implemented with subsequent developer-reported manual local acceptance; developer-performed PostgreSQL migration and separate agent read-only/automated evidence are recorded below. Agent browser/responsive evidence, team review and CI remain pending. M4.3 minimal public collection discovery is implemented with automated verification; browser/responsive acceptance and representative index evaluation remain pending. M4.4 backend and frontend are implemented; the developer applied the local PostgreSQL migration. Manual cross-user/browser acceptance and team review/CI remain pending; disposable MySQL verification is recorded below. M4.6 privacy, transactional recording and authorized Following/public-profile activity backend reads are implemented in separate slices below; frontend privacy/activity and public-profile review listings are implemented with automated verification. Developer confirmed basic activity workflows; remaining manual/integrated acceptance is deferred to M4.7. Scope maps to university objectives **8 (Custom Movie Lists)** and **9 (Follow Users)** in [PROJECT_ROADMAP.md](../../PROJECT_ROADMAP.md). Later-phase policy and schema decisions remain deferred below.

## Ownership and compatibility

Core owns public identity, social data, authorization and browser-facing `/api/v1/*` APIs. React uses the existing credentialed Axios client. Catalog is unchanged; later movie previews reuse bounded summary requests without user data or per-movie detail calls.

Preserve Sanctum sessions, Firebase UID mapping, CSRF, verification and account-access gates, session revocation, private `/me/profile`, library and collection contracts, recommendation synchronization, and existing movie-page review visibility/moderation/spoiler behavior. Do not reuse private `ProfileResource` or `UserResource` for public responses.

## M4.1 public identity

Public identity is automatically available for eligible members. A target must have a verified email, `invitation_pending=false`, and account status `active` or `restricted`. Missing, banned, deactivated, unverified and invitation-pending targets are unavailable. Apply these predicates to the Core lookup before serialization; roles do not bypass eligibility.

| Request | Access | Success |
| --- | --- | --- |
| `GET /api/v1/users/{id}` | Guest-readable, read-only | `200` with the exact projection below |

```json
{"data":{"id":17,"username":"movie_fan","avatar_url":null}}
```

The example is synthetic. `id` is the stable Core integer ID; `username` is the current username and may change. `avatar_url` is the existing trusted accessor's URL or null. These are the only public fields. Bio, email, verification time, role/status, provider/UID information, tokens, private counts and library activity remain excluded, including for the owner or an administrator requesting this public endpoint.

### Validation, middleware and errors

- Match existing identifier conventions: decimal digits without signs, leading zeroes, whitespace or exponents; range `1..2147483647`. Validate the route ID in a focused FormRequest before querying. Invalid IDs return `422` with an `id` validation error. IDs above this existing API bound remain unsupported; reconsider consistently if Core IDs approach the bound.
- Accept no request body or query parameters; unsupported inputs return `422` using existing JSON validation conventions. This is a single identity response, without pagination or Catalog calls.
- Reuse `throttle:community-read` (120 requests/minute/IP, shared with current community reads). No `auth:sanctum`, owner-only, active-account or verified-viewer middleware is required for this guest-readable projection. Target eligibility is enforced independently. Existing authenticated/private route middleware stays unchanged.
- Return identical `404` status and `{"message":"Not found."}` for a valid missing or ineligible target. Do not distinguish hidden-account reasons or expose counts in error responses.
- Return `429` with the existing rate-limit behavior and `Retry-After`. Unexpected server failures return sanitized JSON `500`; no database details or credentials. Ensure the new route uses JSON errors even without an `Accept` header.
- Apply `Cache-Control: no-store` to success and error responses. Existing `PreventAuthCaching` (`no-store, private`) is compatible. No shared response cache or long-lived negative cache.

### Privacy and authorization matrix

| Viewer / target | Minimal public identity | Private profile / mutations |
| --- | --- | --- |
| Guest | Eligible targets only | No access |
| Unverified viewer | Same guest-readable API projection | Existing verification gates; preserve SPA verification redirect |
| Active verified viewer, owner or other member | Same three fields | Existing owner/session/verification permissions |
| Restricted verified viewer or target | Eligible public target; same projection | Preserve existing personal permissions; future public contributions require separate active-account checks |
| Banned/deactivated viewer | Public endpoint has guest-equivalent content only; no authenticated privileges | Existing account-access denial and SPA behavior remain |
| Banned/deactivated/unverified/invitation-pending target | Indistinguishable `404` | Public endpoint never exposes owner/admin exceptions |
| Moderator/admin viewer | Same public projection and target eligibility | Existing separate administration/moderation APIs only |

M4.1 has no follower-dependent access. A public identity route is not a new account-access entitlement. Existing movie-page author identity remains unchanged, so a review author link may legitimately lead to the unavailable profile state.

## Minimal implementation and frontend integration

Extend `ProfileService` with a focused eligible public lookup. Use a separate public controller, FormRequest and resource; no new service abstraction, migration, dependency or Firebase request is needed for this SQL identity read.

Backend implementation: `PublicProfileController`, `PublicProfileRequest`, `PublicProfileResource`, and `ProfileService::publicProfile()`, with `PublicProfileTest` coverage. Route-scoped exception handling preserves JSON and no-store headers on unavailable, validation, throttle and sanitized server-error responses. Body-free GETs are required; an explicitly supplied empty JSON object/array is still a request body and returns `422`.

Backend verification (2026-11-25): 27 focused public-profile tests passed. The full Core suite on isolated SQLite `:memory:` completed with 558 passed and 2 opt-in live Firebase tests skipped (4,980 assertions), using direct PHPUnit with temporary GD/EXIF/PDO extension flags. Live local PostgreSQL/Core probes confirmed an existing eligible user's exact three-field `200` response and JSON/no-store `422` and `404` responses, without changing application data. Automated PostgreSQL/MySQL runs remain unverified for this slice.

React adds `/users/:id` inside the existing public application shell, outside `RequireAuth`, while preserving `PublicOrVerified` and account-access behavior. Extend `features/profile` with separate public types/API/query/page files. Reuse Avatar, page states, buttons, semantic tokens, branding and reduced-motion patterns. Keep `/profile` and its private editor unchanged.

Use a distinct public query key such as `['public-profile', id]`, cancellation, no automatic retries, and refetch on mount so an old eligible response does not mask a later unavailable response on revisit. Clear relevant queries on account transitions through the existing auth cleanup. Profile username/avatar mutations must invalidate this public identity and existing review-author views. Do not persist public-profile responses to browser storage. Client caching is not authorization; each API read rechecks eligibility.

Link review author identity to the stable user-ID route without changing review controls or spoiler behavior. Show explicit loading, unavailable (`404`), invalid-ID and retryable-error states. Update the public page title in AppLayout. No follow controls, follower counts, private statistics or automatically published bio.

Frontend implementation: `PublicProfilePage`, a separate three-field DTO/API and `publicProfileOptions`, lazy `/users/:id` routing, and semantic review-author links. Links carry a validated local movie return path; direct visits fall back to Discover. Queries use `staleTime: 0`, `gcTime: 0`, revalidation on mount and cancellation, with no automatic retries/reconnect refetches. M4.2 additionally enables window-focus revalidation alongside public collections. Error states take precedence over retained data, including after an authoritative `404`. Profile edits invalidate the changed public identity, matching public creator projections and existing private/author views; existing auth cleanup clears public queries on account transitions. No browser-storage persistence or optimistic identity updates.

Frontend verification (2026-11-25): `npm test -- --reporter=dot` passed **269 tests across 20 files** (previous baseline 256; 13 new public-profile tests). `npm run lint`, `npx tsc -b --noEmit`, and `npm run build` passed. Coverage uses the existing Node/Vitest server-rendering and query-observer patterns for API/cancellation, ID validation, presentation/errors, controlled retry, target isolation, account cleanup/invalidation, safe navigation, actual route placement and review-control/spoiler preservation. Existing standalone review/moderation test renders now supply router context; their assertions are retained. Browser/interactive and geometry checks at 390/768/1024/1440 px remain pending; these automated checks do not establish visual or authenticated acceptance.

Resumption recheck (2026-11-25): reviewed the existing implementation against the original frontend task and repeated all four frontend checks above with the same passing results; no additional application source changes were needed. Backend changes remain preserved, and public-profile exception handling is confined to the named `public-profile.show` route.

Browser acceptance attempt and resumption recheck (2026-11-25): Computer Use returned no available browsers and `The browser access host is unavailable`. Existing Frontend/Core/Catalog instances responded successfully on ports 5173/8000/8001; no additional processes were started. Interactive navigation, guest/private-account behavior, refresh, keyboard/focus and responsive geometry remain unverified. M4.1 is not fully accepted.

Subsequent operator handoff (2026-11-25): the developer confirmed manual local M4.1 public-profile acceptance. This supersedes the local acceptance gap above, without claiming agent browser screenshots or responsive measurements. Team review, CI and release acceptance are still pending.

## M4.1 acceptance

- Eligible active and restricted verified targets return exactly the three allowed fields to guests, owners and other viewers. Assert absence of private fields and relations, not only presence of allowed fields.
- Missing/ineligible targets return the same `404` body. Cover every target status, verification, invitation state and changes between requests.
- Invalid/overflow/noncanonical IDs and unsupported inputs return `422`; valid nonexistent IDs return `404`. Cover JSON error behavior without `Accept`, read throttling and no-store headers on errors/success.
- Confirm no Catalog/provider calls, no profile/social-data writes and no extra private-count queries. Existing private profile, username/avatar updates, sessions and review moderation contracts remain compatible; normal framework session handling is unchanged.
- Frontend tests cover distinct public/private keys, cancellation, updated author identity, logout/account switching, unavailable targets and failed requests without stale private content.
- Browser journey: existing review author -> profile -> back. Verify keyboard/focus, accessible names, image failure, long usernames, loading/empty/error states, reduced motion and no horizontal overflow at **390, 768, 1024 and 1440 px**. Use approved existing test accounts; no account creation is required.

## M4.2 collection visibility and public reads

### Storage and publication

Additive migration `2026_11_25_000001_add_visibility_to_collections.php` adds constrained `visibility: private | public NOT NULL DEFAULT private`. Existing rows, Favorites, new rows and omitted create inputs default to private; identifiers and memberships are preserved. Laravel's enum schema abstraction uses the target engine's enum/check representation (PostgreSQL/MySQL/SQLite). The `(user_id, visibility, created_at, id)` index supports the author-filtered listing and stable newest-created ordering. No global discovery index or activity infrastructure is added.

No publication timestamp is introduced: this slice neither orders by publication nor generates activity. `created_at`/`updated_at` must not later be treated as publication or consent evidence. Future feed work must define explicit publication events/consent and avoid backfilling existing public collections as new activity.

Favorites cannot be edited, published or deleted through owner endpoints. Every public query additionally excludes **all** system collections before counting/enriching, even if a corrupted row were marked public. Existing Favorites memberships, private ownership and recommendation inputs remain unchanged.

### Owner writes and authorization

Existing `POST /api/v1/me/collections` and `PATCH /api/v1/me/collections/{id}` accept optional `visibility` in addition to the existing validated `name`/`description`. POST still requires a name; PATCH accepts any nonempty subset of these three fields. Unsupported fields and invalid/null visibility return `422`. Omitting visibility on PATCH preserves the stored value. Owner collection DTOs add `visibility`; all existing fields and owner endpoints remain available.

| Owner | Private operations | Public operations |
| --- | --- | --- |
| Active, verified, not invitation-pending | Existing CRUD/membership permissions | Explicit publish, metadata edits, membership additions, withdrawal/removal/deletion |
| Restricted, verified | Existing CRUD/membership permissions | Read existing public content; make private, remove movies or delete custom collection; cannot publish (including redundant `visibility: public`), edit public name/description or POST memberships (including duplicates) |
| Banned/deactivated | Existing denial retained | Existing denial retained; all their public collection reads unavailable |

Restricted **combined withdrawal + metadata edit is rejected atomically with `403`**. Send visibility-only withdrawal first, then edit privately. Explicit publication and public expansion use freshly locked account verification/invitation/status, not the caller's stale User object. AccountAccess and ownership/collection locks remain inside transactions; additions recheck both account and visibility after Catalog confirmation. Owner routes retain session/CSRF/verification/no-store and existing library throttles. Other users cannot modify even public collections (`404` on owner routes). Existing deletion/cascade behavior is retained; no new deletion mechanism is introduced.

### Guest-readable endpoints and DTOs

| Endpoint | Inputs | Response |
| --- | --- | --- |
| `GET /api/v1/users/{id}/collections` | `page` 1..10000 (default 1), `per_page` 1..50 (default 20) | Public custom collections for an M4.1-eligible target; newest `created_at DESC, id DESC`; up to three movie previews per row |
| `GET /api/v1/collections/{id}` | No query parameters | One public custom collection and safe creator identity; no previews or owner fields |
| `GET /api/v1/collections/{id}/movies` | Same pagination | Memberships newest `created_at DESC, id DESC`, enriched using one bounded Catalog summary batch per nonempty page |

All are body-free GETs, including rejecting explicit `{}`/`[]` bodies; unknown query keys return `422`. IDs use the existing canonical `1..2147483647` rules. Named `public-collections.*` routes share `community-read` (120/minute/IP) with public profiles/reviews and use `no-store, private` on success/errors. JSON exception sanitization is scoped to these route names and `public-profile.show`; unrelated routes retain their existing handling.

Collection detail example (synthetic):

```json
{"data":{"id":23,"name":"Weekend","description":"Films to share","movie_count":2,"creator":{"id":17,"username":"movie_fan","avatar_url":null}}}
```

Author listings return these fields plus `preview_movies: [{"tmdb_id":550,"title":"Example","poster_path":null}]`, with `meta: {"page":1,"per_page":20,"total_pages":1,"total_results":1,"preview_metadata_unavailable":false}`. An eligible author with no public collections returns an empty page, not `404`. Previews are SQL-limited per collection, deduplicated and enriched in batches of at most 50 IDs (at most three batches for a 50-row page). Private/Favorites movies never enter these batches. Summary outages retain IDs/counts with null preview metadata and set `preview_metadata_unavailable: true`.

Public movie page example (synthetic):

```json
{"data":[{"tmdb_id":550,"movie":null,"metadata_status":"missing"}],"meta":{"page":1,"per_page":20,"total_pages":1,"total_results":1,"metadata_unavailable":false}}
```

`movie` uses the existing normalized Catalog summary DTO; `metadata_status` is `available | missing | unavailable`. Catalog outages preserve membership rows with null movie metadata and `metadata_unavailable: true`. Empty/out-of-range pages preserve filtered totals without Catalog calls. Public DTOs exclude collection membership timestamps/IDs, system keys, visibility/membership flags, owner email/UID/bio/status/role, private counts and private relations. Creator uses the exact M4.1 three-field resource.

Missing, private, system collections and collections whose owner is ineligible return the same `404 {"message":"Not found."}` on detail/movie reads, including for their owner or an administrator. Author targets use the same M4.1 eligibility and indistinguishable `404`. Restricted verified targets remain publicly readable. Every read rechecks SQL eligibility; no social response cache. Subsequent reads after withdrawal or owner ineligibility revoke access. Validation is `422`, throttling `429` with Retry-After, unexpected failure sanitized `500`; public reads grant no private-account privileges.

### Frontend handoff and rollout

Backend verification (2026-11-25): before execution, a temporary local preflight bootstrapped Core and verified `APP_ENV=testing`, SQLite `:memory:`, empty database URL, array cache/session/mail and synchronous queues; the existing TestCase/MigrationTestCase disposable-database guard remained enabled. No running database or environment file was modified. Commands from `backend`:

```powershell
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit tests/Feature/PublicCollectionsTest.php tests/Feature/CollectionVisibilityMigrationTest.php
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit
```

Final focused run: **27 passed, 533 assertions**. Full Core: **585 passed, 2 opt-in live Firebase tests skipped** (587 total, 5,510 assertions; previous baseline 558 passed/2 skipped). Focused coverage includes migration upgrade/rollback/defaults/invalid DB values, explicit publication/withdrawal, existing clients, safe public DTOs, filtered totals/previews, account eligibility revocation, restricted combined-write denial, ownership, post-Catalog state changes, no-store/validation/throttling/sanitization and unchanged recommendation inputs on visibility-only edits. Existing full-suite collection/Favorites, auth/profile/review/library/recommendation coverage passed. Catalog calls were faked, not live-provider evidence; simulated state changes do not prove real engine concurrency.

Targeted Pint `--test` passed for 13 M4.2 PHP files (model/service/controllers/requests/resources/migration/tests/routes). `php -l` passed for all 19 changed/untracked PHP files, including bootstrap and preserved M4.1 files. Existing unrelated bootstrap formatting was retained; its functional diff only expands the existing social route-name scope. `git diff --check` passed. At this backend-verification stage the frontend/Catalog implementation and dependencies were unchanged; subsequent frontend evidence follows below.

Frontend implementation (2026-11-26): existing CollectionForm/Editor now supports explicit visibility, private defaults, actual edit visibility and public-access explanation. Favorites remains uneditable. Existing `useAccess` supplies permissions: restricted public editors offer a visibility-only withdrawal, with metadata editing available after withdrawal; save choices block public additions but retain permitted removals. CollectionCard reuses poster previews in owner and public modes; owner cards/details show actual visibility and public-page links. Owner DTOs add visibility and PATCH supports partial values; existing create-then-save, memberships, CSRF and recommendation synchronization remain.

PublicProfilePage retains its three-field identity and review-return link, mounting paginated PublicProfileCollections only after profile success; authoritative parent errors unmount collection content. `/collections/:id` is lazy-loaded in the existing public/verification shell with a page title, creator profile/back links, paginated MovieCards, metadata fallbacks and no collection-owner controls. Invalid IDs/pages, loading, empty, unavailable, rate-limit and recoverable failures have explicit states. Public DTOs stay separate from owner DTOs. Pagination can preserve profile navigation state without changing existing callers' behavior. Movie details additionally accepts local public collection return paths, preserving collection pagination and rejecting external paths.

Public keys use `['public-collections','author',userId,page]`, `['public-collections','collection',collectionId]`, and that collection prefix plus `['movies',page]`. Public queries are cancellable, `staleTime: 0`, `gcTime: 0`, no automatic retries, and revalidate on navigation/window focus; public identity also revalidates on focus. Error states take precedence over retained data. Confirmed writes cancel matching author/detail/movie requests, remove inactive matching caches and reset active observers before revalidation (removal alone can leave observer results visible). Other members/collections are unaffected. Profile edits invalidate matching public creator/list projections. Existing auth cleanup clears these queries on account transitions. No optimistic publication, polling, WebSockets or persistent browser storage was added. Each subsequent request checks server authorization; information already delivered to another browser cannot be retroactively erased.

Frontend verification (2026-11-26): `npm test -- --reporter=dot` passed **292 tests across 21 files** (269 baseline + 23 focused cases); `npm run lint`, `npx tsc -b --noEmit`, and `npm run build` passed. Focused coverage includes public/Core paths and cancellation, visibility/defaults/Favorites, restricted controls, create-then-save API sequencing, projections/navigation/pagination, movie return-path safety, parent unavailable states, metadata failures, active-observer reset, aborted late response protection, targeted mutation/profile invalidation, auth cleanup and public route guards. Existing assertions are retained; owner fixtures now include visibility and the M4.1 focus-policy assertion reflects intentional focus revalidation. Tests use Node server rendering/query observers, not live browser interaction.

**Developer-performed runtime migration verified in the 2026-11-26 handoff:** PostgreSQL 18, local `vybe-core-postgres-dev` / `vybe_core` on 127.0.0.1:55435, no DB_URL override. The developer independently checked the connection/container match and applied from `backend`:

```powershell
php -d extension=pdo_pgsql artisan migrate --path=database/migrations/2026_11_25_000001_add_visibility_to_collections.php
```

Reported result: `78.68ms DONE`, migration status `[2] Ran`; Favorites IDs 1 and 2 preserved with private visibility. The developer elected to proceed without a backup for this small additive local change. This is developer-performed local PostgreSQL migration evidence, not PostgreSQL test-suite/CI acceptance. The agent did not rerun migrations, change database/Docker configuration or mutate application data.

Read-only live verification (2026-11-26): Frontend 5173, Core 8000 and Catalog 8001 health returned `200` (Catalog required one retry after an initial timeout). Author collection lists for existing members 1/2 returned `200`, zero public rows/totals; Favorites details 1/2 and Favorites-1 movies returned `404`; a valid nonexistent collection returned `404`, malformed `01` returned `422`. Core collection probes carried `no-store, private`. No public collection exists in the checked lists, so successful live public detail/movie rendering and publish/withdraw transitions were not verified. No accounts/authentication requests or collection mutations were submitted by these probes. Backend source hashes match the frontend task's starting snapshot.

Computer Use attempt (2026-11-26): browser inventory was empty with `The browser access host is unavailable`. No alternative control mechanism or screenshots were used. Complete live journey remains pending using an approved local test account: create private collection, add movies, verify public absence, publish, verify profile/detail/movie contents as owner and guest/other member, withdraw and revalidate public denial while owner retains memberships; verify Favorites/private controls. Automated mutations require separate operator authorization. Browser responsive geometry/focus/keyboard checks at 390/768/1024/1440 px and existing movie/private collection regression acceptance remain pending. PostgreSQL/MySQL CI, actual concurrency and live-provider acceptance remain open. M4.2 is not fully accepted.

Subsequent developer report (2026-11-26, collection save-button task): M4.2 manual local testing succeeded. This records developer acceptance separately from the earlier agent read-only probes and does not claim automated browser/responsive, PostgreSQL/MySQL CI or external-provider acceptance.

Collection save-button follow-up (2026-11-26): movie details now shows plus/“Save to collection” or the existing purple active style/check/“Saved to collection” from actual custom membership flags. An owner/movie-scoped aggregate reuses the existing preview-free paginated owner queries and their in-flight requests, excludes system collections/Favorites and stops at the first matching custom collection. It checks subsequent pages before declaring unsaved, revalidates on navigation/focus, and uses existing owner-list mutation invalidation/account cleanup. Failure to complete a read is an error rather than a negative membership result. Dialog access remains unchanged in both states; no direct removal toggle. Confirmed custom add/remove and create-and-save callbacks supply “Added to collection.” / “Removed from collection.” below the button using existing feedback styles; Favorites and failed writes do not emit custom feedback. No CSS, API, backend, authentication or recommendation changes.

Follow-up automated verification: frontend `npm test -- --reporter=dot` passed **300 tests across 22 files** (292 previous + 8 focused cases). `npm run lint`, `npx tsc -b --noEmit`, `npm run build` and `git diff --check` passed. Focused tests cover rendered state/feedback/accessibility, Favorites exclusion, pagination and request deduplication, multiple memberships/final removal after revalidation, dialog success callbacks including create-and-save, failed writes and account-specific keys/read failures. These are Node rendering/query-observer/mutation-boundary tests; they are separate from developer-reported M4.2 manual acceptance and do not establish visual acceptance of the new button.

Final PR review (2026-11-26): live read-only `git ls-remote` confirmed remote `dev` and feature HEAD both at `81bda53effa97b07364509259dc7dd9eeca49dd5`; no base drift, staged changes or unresolved merge entries. All 57 proposed files (32 modified, 25 new) were inventoried and scanned; no contribution environment files, credential-pattern hits, private data dumps, dependencies or generated artifacts were identified. The three application `.env` files are Git-ignored. No full-width shell/header/hero changes are present; AppLayout changes only add social page titles. No implementation changes were made during final review.

Final verification, distinct from historical passing runs above: frontend **300 passed / 22 files**, Oxlint (`npm run lint`), TypeScript and build passed; repository tooling does not configure ESLint. Core full suite on preflight-verified isolated SQLite: **584 passed, 1 failed, 2 opt-in live Firebase skipped** (587 total, **5,496 assertions**). The failing unchanged `RecommendationsTest::test_all_exclusions_cache_revision_signals_and_cross_user_isolation` expects six sections at line 65 but gets five. Its fake hardcodes similar references 1/3 (line 22), while unchanged RecommendationService rotates daily (line 35), choosing reference 2 on November 26. A focused repeat failed at the current clock; a temporary bootstrap pinning November 25 passed (1 test, 23 assertions). This diagnostic is not a clean full-suite result. All social backend tests independently passed (**54 tests, 819 assertions**). Before PR submission, make that recommendation fixture date-independent in an approved isolated test-only correction and rerun the unmodified full-suite command. No test or ranking logic was changed during this frozen-scope review.

All 19 proposed PHP files passed syntax checks. Pint passed for 18; `bootstrap/app.php` reports five existing formatter categories, reproduced by running Pint against a temporary copy of the original `81bda53` file. Its new social handling is route-scoped; baseline-only formatting is not silently rewritten. `git diff --check` passed. That review's readiness was **READY AFTER SPECIFIC CORRECTIONS** because the Core regression gate was red; the authorized correction and current result follow below. Developer-reported manual M4.0–M4.2 acceptance is retained separately; no specific responsive or restricted-account manual matrix is inferred. Team review/CI, PostgreSQL/MySQL suites, true engine concurrency, live-provider and agent browser evidence remain outstanding. No running database migration was repeated.

Authorized pre-PR test-only correction (2026-11-26): `RecommendationsTest.php` now copies candidate source metadata from the actual fake Catalog request instead of hardcoding similar references. A data provider runs the full existing six-section/exclusion/cache/preference/cross-user assertion set with opposite strongest-film orders, covering selected references 1 and 2 regardless of which daily index is active. The Loved section must also match the actual requested reference. No assertions were removed/weakened, no tests skipped and no application/global/test clock override added. RecommendationService/ranking, all M4 social application code, authentication, dependencies and runtime configuration remain unchanged.

Corrected verification: recommendation suite **7 passed, 71 assertions**, including both reference-order cases; ordinary full Core suite **586 passed, 2 opt-in live Firebase skipped, zero failures** (**588 total, 5,541 assertions**), without any diagnostic bootstrap/clock override; focused social suite **54 passed, 819 assertions**. Execution used the preflight-verified disposable SQLite environment and existing database guards; no runtime migration command was executed. Correction syntax/Pint and `git diff --check` passed. Frontend's prior final result remains 300 passed with lint/typecheck/build passed; frontend code is unchanged by this correction. The reviewed 57-file social inventory remains intact; the recommendation test is one additional modified file and should be committed separately. Remote `dev` was reconfirmed at `81bda53effa97b07364509259dc7dd9eeca49dd5`. Current assessment: **READY FOR PR**, subject to the disclosed nonblocking baseline bootstrap formatting and remaining CI/provider/browser/engine limitations. Nothing was staged, committed, pushed or published.

## M4.3 public collection discovery

Implemented on `feature/m4-social-discovery`, inheriting M4.0–M4.2 from PR #41; that PR is still awaiting review/merge. The developer subsequently confirmed M4.3 manual acceptance; agent browser geometry, representative query plans and team review remain pending. This section does not supersede the historical verification results above.

### Automatic discoverability and API

Every eligible custom collection with `visibility=public` is automatically discoverable, including collections already public before deployment. There is no discovery opt-in, additional visibility value or publication timestamp. Private defaults and all existing publication/withdrawal permissions remain unchanged. CollectionForm explains: "Anyone can discover and view this collection through VYBE's public Collections page and your public profile, including visitors who are signed out."

`GET /api/v1/collections?page=1&per_page=20` is guest-readable in the existing `public-collections.*` route group, with shared `community-read` throttling and no-store success/error responses. The dedicated discovery FormRequest accepts only `page` (1–10000, default 1) and `per_page` (1–50, default 20), rejects unknown query fields and all request bodies, and preserves normal sanitized JSON validation/errors. Ordering is **collection creation time descending, then collection ID descending**; publication does not move an old collection to the front. Search, custom sorting and filtering are unsupported.

The response reuses the M4.2 `PublicCollectionResource`: `data` contains `id`, `name`, `description`, `movie_count`, the exact three-field public `creator`, and `preview_movies`. `meta` contains `page`, `per_page`, `total_pages`, `total_results`, and `preview_metadata_unavailable`. Empty/out-of-range pages return an empty array and actual filtered totals. SQL filtering precedes pagination, counts and preview selection: public visibility, null system key, verified owner, no pending invitation, and active/restricted status. Favorites and every system collection are excluded even if incorrectly marked public. No owner/private DTO is reused and no private user information is added. Subsequent reads reflect withdrawal or lost eligibility.

The service reuses `publicQuery()` and `collectionPage()`: at most three newest membership previews per collection, at most 150 unique preview IDs for a 50-collection page, deduplicated Catalog summary batches of at most 50. Empty pages make no Catalog requests. Metadata failures retain collections/counts and null preview metadata with the existing warning flag. React still calls only Core; Catalog implementation is unchanged.

### Frontend and cache behavior

The lazy `/collections` page uses the existing public/verified shell, navigation, CollectionCard poster composition, Avatar, skeletons, MovieState and URL pagination. Collections navigation is visible to guests and members and active for discovery/detail routes; AppLayout sets the page title. Discovery cards show creator identity through a profile link that is a sibling of the collection's primary link, never a nested anchor. Loading, empty, invalid URL, out-of-range, metadata outage, rate-limit and recoverable-error states are explicit. Unknown/duplicate URL parameters are rejected by the page; pagination preserves `per_page` and never links past page 10000.

Discovery keys are `['public-collections','discovery',page,perPage]`, separate from owner/author/detail caches. Existing zero freshness/retention, request cancellation, no automatic retry, mount/focus revalidation, error-before-retained-data rendering and account-transition cleanup are preserved. Confirmed collection writes cancel all discovery requests, remove inactive discovery pages and reset active observers before revalidation, because totals/page boundaries can change. Existing matching author/detail invalidation remains targeted. Username/avatar edits cancel and invalidate discovery projections containing that creator, including unresolved discovery requests. Unrelated movie metadata and recommendation caches receive no additional invalidation. No polling or persistent browser caching is introduced.

### Verification and rollout limitations (2026-11-26)

- Dedicated discovery backend suite: **21 passed, 257 assertions**. Coverage includes guest/member projection, existing public collections, eligibility/privacy before totals/previews, stable ordering, pagination/validation/body rejection, shared throttling/no-store/sanitized errors, publication/withdrawal, bounded/deduplicated Catalog requests and outage fallback.
- Ordinary full Core suite: **607 passed, 2 opt-in live Firebase tests skipped**, **609 total / 5,798 assertions**, zero failures. Before execution the local preflight confirmed testing mode, SQLite `:memory:`, empty DB URL, array cache/session/mail and synchronous queues; existing disposable-database guards remained active. Direct PHPUnit used temporary GD/EXIF extension flags. No running database migration command or application-data mutation was executed.
- Frontend: **323 passed across 23 files** (300 inherited + 23 discovery cases); `npm run lint` (Oxlint), `npx tsc -b --noEmit` and `npm run build` passed. Tests cover API/keys/guards/navigation/sibling links, rendered states, pagination, publishing explanation, mutation resets, creator invalidation, account cleanup and aborted late-response protection. Node rendering verifies semantic links/focus targets, not live keyboard behavior.
- Targeted Pint and PHP syntax checks passed for the five M4.3 PHP files; `git diff --check` passed. No dependency, environment, authentication, recommendation, Catalog or schema change.
- A 50-collection disposable SQLite fixture verified at most four domain SQL queries and three Catalog batches for 150 preview IDs. This is functional bounded-query evidence, **not** a representative production query plan or latency benchmark. Existing indexes are preserved. The global discovery index decision is **pending representative disposable PostgreSQL/MySQL query-plan evaluation**; no index migration was added or run. Large-result count/offset/sort performance remains unverified.
- Computer Use returned an empty browser inventory with `The browser access host is unavailable`. No browser/responsive acceptance is claimed. Pending manual checks: guest/member discovery and direct refresh; card → collection and creator → profile navigation; pagination/back-forward and failure states; publication/withdrawal and creator changes after revalidation; keyboard order/visible focus and no overflow at **390/768/1024/1440 px**, including navigation with all member links. Subsequent M4.4 handoff: the developer confirmed M4.3 manual acceptance; this does not establish specific browser geometry or performance checks. Live Catalog/provider, PostgreSQL/MySQL suites, true concurrency, CI and team review remain pending.

Rollout requires the existing M4.2 visibility migration already present in the foundation, followed by Core and frontend deployment; M4.3 adds no migration/configuration requirement. Deploy Core before exposing the frontend entry point. Existing public collections become discoverable immediately; communicate this approved behavior. M4.3 remains implemented with acceptance gates outstanding; M4.4/M4.5 are not implemented here.

## M4.4 follow/unfollow backend

The developer approved the relationship/privacy design. Backend implementation begins from clean checkpoint `1521f0e` on `feature/m4-social-discovery`, preserving the M4.0–M4.3 foundation. The developer reports successful M4.3 manual verification; this is separate from agent browser geometry or production query-plan evidence. M4.4 frontend integration is now implemented and the developer applied the local migration; manual cross-user acceptance remains pending. Backend evidence below is historical; resumed frontend evidence follows it.

### Public graph and eligibility

All eligible follower/following lists are public, including to signed-out visitors. This explicitly extends social graph exposure without expanding M4.1's three-field identity response. Subject and counterpart eligibility is enforced in SQL: verified email, no pending invitation, active/restricted status. Hidden counterparts do not contribute to counts or pagination totals. Missing and ineligible subjects are indistinguishable `404` responses.

Verified active accounts may follow eligible active/restricted targets. Verified restricted accounts cannot initiate follows, including redundant PUTs, but may unfollow and receive follows. Banned/deactivated/unverified/invitation-pending actors cannot mutate relationships. Roles grant no exemption. Existing account-access codes and session/CSRF/verification gates remain. Following grants no access to private profiles, collections, histories, ratings or activity and does not change recommendation ranking.

Edges survive temporary ineligibility and reappear when eligibility returns. Actual user deletion cascades both directions. No account-deletion endpoint, blocking, notifications, activity feed or privacy-control system is added.

### Endpoints and response projections

| Endpoint | Access / result |
| --- | --- |
| `GET /api/v1/users/{id}/follow-counts` | Guest-readable; `data: {followers_count, following_count}` |
| `GET /api/v1/users/{id}/followers` | Guest-readable identity list and pagination meta |
| `GET /api/v1/users/{id}/following` | Guest-readable identity list and pagination meta |
| `GET /api/v1/me/following/{id}` | Verified accessible actor; relationship/capabilities |
| `PUT /api/v1/me/following/{id}` | Verified active actor; ensure edge exists; `200` relationship/capabilities |
| `DELETE /api/v1/me/following/{id}` | Verified active/restricted actor; ensure edge absent; `204` |

Relationship `data` contains exactly `target_id`, `is_following`, `can_follow`, `can_unfollow`. Capabilities reflect confirmed edge state and actor permissions: self GET is false for all three booleans; self PUT/DELETE is `422`. Repeated authorized PUT preserves the edge's original ID/timestamp. DELETE returns the same `204` for existing, missing and ineligible targets, allowing hidden-edge cleanup without existence disclosure. GET/PUT return identical unavailable-target `404`, subject to prior actor authorization.

Lists reuse `PublicProfileResource` with only `id`, `username`, `avatar_url`; no edge IDs/timestamps, email, UID, bio, role/status or private statistics. Meta is `page`, `per_page`, `total_pages`, `total_results`. Pagination allows page 1–10000 (default 1), per_page 1–50 (default 20); sort is relationship `created_at DESC, id DESC`. Empty/out-of-range pages are `200` with filtered totals. Concurrent edits can shift offset pages; no snapshot promise.

Canonical route IDs retain range 1–2147483647. Reject bodies (including empty JSON objects/arrays), unsupported query fields and forged owner/follower identifiers. Only list endpoints allow page/per_page. Actor comes exclusively from the session. Public reads share `community-read`; private reads/writes share `library-read`/`library-write`. All responses/errors are JSON with `no-store, private`; preserve Retry-After and existing actor authorization codes. Unexpected failures are sanitized. Exception additions are scoped only to named `follows.*` routes.

### Persistence, transactions and limitations

The additive `user_follows` table, named CHECK/unique/FKs and two ordered indexes are documented in [schema.md](../database/schema.md#m44-follow-graph-addition-backend-implementation-deployment-pending). One FollowService eligibility query supplies subject/counterpart filtering and target checks; M4.1–M4.3 source is not refactored. Counts and nonempty list pages each use at most three domain SQL queries in the disposable SQLite fixture; there are no per-row or provider requests.

Writes acquire individual actor/target row locks in ascending ID order, then recheck actor access, verification/invitation state and target eligibility inside a short transaction with three attempts. Unfollow does not require eligible/existing target. The unique pair remains authoritative; Laravel's inspected `firstOrCreate`/`createOrFirst` uses a savepoint when inserting inside a transaction, avoiding an aborted PostgreSQL transaction after a duplicate-key race. No external calls, global lock or new infrastructure.

**Approved engine-specific enforcement:** MySQL disallows a CHECK on columns with cascading referential actions ([official manual](https://dev.mysql.com/doc/refman/8.4/en/create-table-check-constraints.html)). The developer explicitly approved MySQL-only BEFORE INSERT/UPDATE triggers (`user_follows_no_self_insert` / `user_follows_no_self_update`) that SIGNAL SQLSTATE 45000 for self-follows. SQLite/PostgreSQL retain the literal CHECK; all three retain cascading FKs. MySQL deployment requires TRIGGER privilege and disposable-engine validation. No MySQL image was cached, so that branch has not been executed. A separately created temporary PostgreSQL 18 container used synthetic `vybe_m44_test`, a random loopback-only port, temporary storage and generated credentials kept out of output; it was stopped/automatically removed after testing. Neither development database nor its volumes was modified.

Verification (2026-11-26): preflight-verified disposable SQLite follow/migration suite **44 passed, 924 assertions**; existing public profile/public collection/discovery regression suite **73 passed, 1,069 assertions**; ordinary full Core **651 passed, 2 opt-in live Firebase skipped** (**653 total, 6,722 assertions**, zero failures). Temporary GD/EXIF flags and shell-local testing configuration were used; no environment file was edited. Independent disposable PostgreSQL 18 follow/migration suite also passed **44 tests, 924 assertions**. A temporary PHP probe ran **five scenarios three times each using 30 independent workers**: duplicate follows, opposite directions, follow/unfollow and actor/target status changes. It verified expected outcomes, relationship cardinality and hidden-count invariants; this is focused concurrency evidence, not exhaustive engine stress testing or full PostgreSQL-suite acceptance. The temporary probe is not an application dependency or committed artifact. Targeted Pint passed for 11 PHP files; bootstrap reports the same five pre-existing formatter categories as the checkpoint copy, preserved to avoid unrelated rewriting. All 12 changed/new PHP files passed syntax checks; `git diff --check` passed. Frontend was untouched and its tests/browser checks were not rerun for this backend-only task. No frontend, environment, dependency, authentication architecture, Catalog or recommendation changes. For deployment, first validate the selected engine (MySQL triggers remain unexecuted), verify target/backup and required privileges, apply the additive migration, deploy Core, then later frontend integration. No runtime migration was run and M4.4 is not marked complete.

### Frontend integration and resumed acceptance (2026-11-27)

Recovered from the existing uncommitted M4.4 backend/frontend on `feature/m4-social-discovery`, HEAD `1521f0e` (M4.3 checkpoint); no implementation restart. The developer confirmed M4.3 manual acceptance. Backend PHP/migration/test hashes remain identical to the frontend task's starting snapshot. PR #41 remains the inherited foundation; no review/merge is implied.

**Developer-performed local migration:** the frontend/resume handoff confirms `2026_11_26_000001_create_user_follows_table.php` applied successfully to local PostgreSQL Core as **batch 3**. The developer verified the table, both ordered indexes, unique pair, no-self CHECK, cascading foreign keys and initial **zero** relationships. This is distinct from disposable PostgreSQL tests and concurrency evidence above. The agent did not rerun this migration or modify development relationships/accounts.

Frontend adds separate FollowCounts, FollowRelationship and paginated public-identity DTOs; the M4.1 identity DTO remains exactly three fields. All six implemented endpoints use the shared credentialed Core Axios client, validated parameters and cancellation on reads. PUT/DELETE initialize CSRF and send no body/owner identifier; DELETE consumes the empty 204 without assuming JSON. Public profile counts/actions mount only after parent identity success; authoritative parent errors unmount social and collection content. Guests see public counts/list links and a safe local sign-in return link, with no private relationship request. Self profiles have no mutation control/query. Non-self verified viewers use server-provided capabilities, including restricted unfollow-only behavior. Count loading/failure never invents zero values. The disclosure reads **"Followers and following are publicly visible."**

Lazy `/users/:id/followers` and `/users/:id/following` routes retain existing public/verification guards and get separate AppLayout titles. One shared FollowListPage reuses Avatar, MovieState, Button/pagination conventions, safe profile links and existing tokens. IDs and URL pagination are validated; default 20, maximum 50 rows, page bound 10000; unknown/duplicate parameters are invalid. Lists have loading skeletons, empty/out-of-range/unavailable/rate-limit/retry states and no per-row follow controls or relationship requests. Back links use validated IDs; existing movie return context is preserved. Private profiles, public collections and global navigation are not redesigned.

Queries use exact keys `['public-follows','counts',targetId]`, `['public-follows','followers',targetId,page,perPage]`, `['public-follows','following',targetId,page,perPage]`, and `['me',viewerId,'following',targetId]`. Policies preserve zero freshness/inactive retention, mount/focus revalidation, cancellation and no automatic retries. Errors precede retained data. Confirmed writes cancel obsolete reads, remove inactive affected entries and reset active observers for both users' counts, every target-followers page, every viewer-following page and the viewer/target relationship. No optimistic counter arithmetic. Duplicate clicks are rejected while the same viewer/target mutation is pending; current account/session snapshots are rechecked before the write and after asynchronous boundaries. Existing logout/account-switch cleanup covers both query families; late old-account callbacks cannot update the new account's graph or feedback.

Username/avatar profile edits cancel/invalidate matching list projections, including unresolved/in-flight lists whose upcoming members are unknown. Same-client admin **status/email** changes reset follow graph queries because eligibility may affect totals/pages beyond loaded rows; restored users can reappear. Audit correction: username-only admin edits now refresh matching identity projections instead of resetting all counts/lists, and role-only operations add no graph invalidation. Existing admin permission/session checks are untouched. Follow operations add no movie, collection or recommendation invalidation.

The M4.1 test's former prohibition on all "Follow" text now allows the approved disclosure while retaining explicit private biography/email/library/editor exclusions and no unauthorized follow/unfollow control. Separate guest, self, restricted-capability and backend authorization tests remain. A confirmed write followed by failed revalidation stays a successful mutation: the read error offers relationship retry, which recovers authoritative state without repeating the write. This behavior was tested; no mutation-service correction was needed.

Resumed verification: focused frontend **35 passed**; full frontend **358 passed across 24 files** (323 pre-M4.4 baseline + 35 cases; interrupted session previously reported 354). Coverage includes methods/paths/DTO projection/204, cancellation, URL states, guards, capabilities, failed writes, duplicate suppression, active resets/late responses, actual logout/account switch, profile projection updates, actual admin mutation hooks, hidden/restored active peer lists/counts and confirmed-write/failed-refresh recovery. Tests use Node rendering and query/mutation observers; they do not establish browser interactions or geometry. `npm run lint` (Oxlint) passed without warnings; `npx tsc -b --noEmit`, `npm run build` and final `git diff --check` passed.

Disposable backend verification was rerun after preflight confirmed testing mode, SQLite `:memory:`, empty DB URL, array cache/session/mail and synchronous queues: follow/migration/profile/public collection/discovery regressions **117 passed / 1,993 assertions**; ordinary full Core **651 passed, 2 opt-in live Firebase skipped, 653 total / 6,722 assertions**, zero failures. Temporary GD/EXIF flags were used. All 12 changed/new PHP files passed syntax; targeted Pint passed for 11, with bootstrap's five unchanged baseline formatter categories reproduced against the checkpoint copy. No PostgreSQL concurrency probe was repeated because backend source is unchanged. MySQL was still unverified at that resumed-audit stage; final MySQL evidence follows below. Full PostgreSQL CI remains pending.

Computer Use was retried during the resumed audit: empty browser inventory and **"The browser access host is unavailable"**. No screenshots, responsive bounding boxes or browser interaction were verified. No development follow/unfollow, login, account creation or status-change requests were submitted. Pending developer acceptance with existing authorized accounts:

- At **390/768/1024/1440 px**, inspect profile header/counts/Follow/Following states, long usernames/avatar fallback, preserved public collections, list pages and back navigation; check visible focus, keyboard order, reduced motion, spacing and document overflow.
- As guest, browse public counts/lists and sign-in return navigation; on self profile confirm no follow control. As two approved members, follow/unfollow and refresh/direct-open both lists to verify both affected counts, membership, duplicate-click protection and retained state.
- Using an existing authorized restricted account, verify no new follow and permitted unfollow. Ineligible subjects must remain unavailable and cannot contribute to public counts/lists. Do not alter development account status solely for this check without separate authorization; automated fixture coverage is separate evidence.
- Exercise safe read-error/retry and confirmed-write/failed-refresh recovery; ensure failed writes preserve confirmed state and account switch/logout suppress old feedback/data. Record any unavailable manual states rather than claiming them.

M4.4 is implemented but **not fully accepted**: developer cross-user journey, browser/responsive evidence, full engine CI and team review remain pending. Subsequent MySQL verification is recorded below. No M4.5/M4.6 work, dependency/configuration change, new migration or Git mutation was performed.

### Final M4.4 verification and local checkpoint (2026-11-27)

**Delivery boundary:** the developer will combine **M4.3, M4.4, M4.5, M4.6 and M4.7 in one final social PR**. No separate M4.3–M4.4 PR or PR description is prepared. Current HEAD remains the M4.3 checkpoint `1521f0e`; the 28-file M4.4 working-tree inventory (11 modified, 17 new) is prepared for a separate local checkpoint only. Suggested commit title, requiring later developer authorization: `feat(social): add follow relationships and profile integration`. Nothing was staged/committed/pushed; M4.5/M4.6 await a separately approved phase.

Final code review found no additional blocking implementation defect and required no further application-code change. Public identity/graph projection, eligibility, no-store/CSRF/throttling, idempotency, account isolation, cancellation and narrowly scoped admin/profile invalidation remain as audited above. The contribution inventory contains no environment/build/dependency artifacts and the local credential-pattern scan returned zero matches; fixture values are synthetic. Existing bootstrap formatter findings remain baseline-only.

Actual final regression results:

| Verification | Result |
| --- | --- |
| Full frontend (`npm test -- --reporter=dot`) | **358 passed / 24 files** |
| Oxlint, TypeScript, production build | `npm run lint`, `npx tsc -b --noEmit`, `npm run build` passed; no lint warnings |
| Ordinary full Core, preflight-verified SQLite `:memory:` | **651 passed, 2 opt-in live Firebase skipped; 653 total / 6,722 assertions** |
| Disposable MySQL 8.4.13 follow/migration suite | **44 passed / 924 assertions** |
| Disposable MySQL public-profile/public-collection/discovery regressions | **73 passed / 1,069 assertions** |
| MySQL trigger metadata | Both named BEFORE INSERT/UPDATE triggers verified |
| MySQL independent-worker probe | Five scenarios, three iterations each, **30 workers passed** |
| Targeted Pint / PHP syntax / whitespace | 11 PHP files passed Pint; all 12 passed syntax; `git diff --check` passed |

MySQL verification used the official `mysql:8.4` image (server **8.4.13**), separate synthetic `vybe_m44_test`, generated passwords kept out of output, a random loopback-only port, temporary container storage and explicit disposable-target guards. It exercised additive upgrade/rollback and preservation, both FKs/cascades, unique pairs, self-follow rejection on INSERT and UPDATE, safe API behavior and existing social regressions. Server metadata confirmed `user_follows_no_self_insert` / `user_follows_no_self_update`. The worker probe covered duplicate follows, opposite directions, follow/unfollow, actor-status and target-status races; this is focused concurrency evidence, not exhaustive stress testing. All owned test containers were removed; both existing development PostgreSQL containers and persistent volumes were preserved. The developer-applied local batch-3 migration was not repeated.

The isolated MySQL server had **binary logging disabled**. This verifies trigger/schema/API behavior under that configuration; it does not establish replicated or hosted-provider deployment acceptance. MySQL migration needs the relevant DDL/TRIGGER privileges, and binary logging may add trigger-creation privilege/policy requirements ([official CREATE TRIGGER documentation](https://dev.mysql.com/doc/refman/8.4/en/create-trigger.html)). No deployment-role grants, binary-log setting or authentication configuration was changed in development/shared systems. Full Core MySQL/PostgreSQL CI, replication/binary-log behavior and live deployment remain separate gates.

Commands from `backend`, after guarded disposable target selection:

```powershell
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit tests/Feature/FollowsTest.php tests/Feature/UserFollowMigrationTest.php
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit tests/Feature/PublicProfileTest.php tests/Feature/PublicCollectionsTest.php tests/Feature/PublicCollectionDiscoveryTest.php
```

The full-suite command above used SQLite only; the two focused commands also ran on the independent MySQL target. Trigger metadata/concurrency checks used guarded temporary scripts outside Git. Previously recorded PostgreSQL evidence is retained without an unnecessary rerun. Browser access was not retried during this final checkpoint pass: the resumed audit's exact host-unavailable result and manual checklist above remain outstanding. M4.4 is ready for developer review/local checkpoint; cross-user/browser acceptance, full CI and team review remain open for the combined social delivery.

## M4.6 activity privacy backend foundation

**Implemented backend slice (2026-11-27), PDF item 9; not full M4.6 acceptance.** Started from clean `feature/m4-social-discovery` at M4.4 checkpoint `25c7e0b`, preserving M4.3 `1521f0e` and the PR #41 foundation. This remains part of the combined M4.3-M4.7 delivery. No frontend, source-operation recording, feed, public-profile activity or public-profile review endpoint is introduced.

### Approved audience and consent

All three categories default to disabled: review activity, rating activity and public collection publication activity. Explicitly shared future activity is intended for **followers' Following Activity feed AND everyone, including signed-out visitors, on the actor's public-profile activity section**. Future controls must clearly disclose this public audience before enabling sharing. Following grants no private-content permission.

Enabling applies only to future qualifying actions and inserts no activity. There is no historical backfill. Explicitly disabling a category permanently deletes that actor/category's current activity-index rows, including inconsistent residual rows when the setting is already false. Re-enabling cannot restore an earlier consent period. Original reviews, ratings, collections, membership, aggregates, reports and administrative audits remain untouched. Disabling review activity does not hide movie-page reviews; disabling collection activity does not change collection visibility.

Temporary restriction/ineligibility does not itself purge consent or activity. Every future public/feed query must exclude ineligible actors and unavailable/ineligible sources in SQL on every read. Activity preferences are not a substitute for source visibility/ownership checks.

### Own-account API

`GET /api/v1/me/activity-privacy` is body-free, accepts no query parameters and returns missing-row defaults without creating a row. `PATCH` at the same URL requires a nonempty JSON object containing a subset of `share_reviews`, `share_ratings`, `share_collections`, with **strict JSON booleans only**. Omitted fields retain their values. Unknown fields, IDs, timestamps, query parameters, empty updates, malformed/non-object JSON, non-JSON formats, null, strings and numeric substitutes return 422.

Both return the complete confirmed projection, with no owner identifiers or private account fields:

```json
{"data":{"share_reviews":false,"share_ratings":false,"share_collections":false,"can_enable_sharing":true}}
```

| Actor | GET | PATCH false values | PATCH containing any true |
| --- | --- | --- | --- |
| Verified active, no pending invitation | Allowed; capability true | Allowed | Allowed |
| Verified restricted, no pending invitation | Allowed; capability false | Allowed | 403 `ACCOUNT_RESTRICTED`, even redundant true; no partial writes |
| Unverified / invitation-pending | 403 | 403 | 403 |
| Banned / deactivated | 403, existing `ACCOUNT_BANNED` / `ACCOUNT_DEACTIVATED` | 403 | 403 |
| Guest | 401 | 401 | 401 |

Roles do not bypass these rules. Owner comes only from the existing Sanctum session. The current actor is reloaded for capability reads; updates recheck current access, verification/invitation and enable permission under lock. Existing `/me` session/CSRF/access/verification infrastructure is retained. Named routes are `activity-privacy.show` and `activity-privacy.update`; GET uses shared `library-read`, PATCH shared `library-write`. All success/error responses are `Cache-Control: no-store, private`; JSON 419/422/429 and Retry-After are preserved. Unexpected errors are sanitized by exception handling extended only to the new named routes.

### Storage and atomic revocation

Migration `2026_11_27_000001_create_activity_sharing_tables.php` adds `user_activity_settings` and `social_activities`; see [schema](../database/schema.md#m46-activity-privacy-backend-foundation-local-migration-applied-other-deployments-pending). No old migration, source schema or runtime configuration changes. Settings have one PK/FK `user_id`, three non-null false-default booleans and timestamps. Activity has only `id`, `user_id`, allowlisted `kind`, logical `source_id` and server-default `occurred_at`, with unique `(kind, source_id)` and index `(user_id, id)`. This is a coalesced current index, not immutable history. There are no copied content/identity fields, source-specific FKs, consent epochs or cached counters.

`ActivityPrivacyService::update` uses one short transaction with three bounded attempts and the existing `AccountAccess::lock` user-row convention. It loads/initializes own settings, applies supplied allowlisted fields, saves, then deletes matching `user_id AND kind IN (...)` rows using the fixed review/rating/collection mapping. Settings and purge commit or roll back together. Enabling never inserts activities. The foundation checkpoint did not modify source services; the M4.5 slice below adds the approved integrations.

**Required future writer contract:** every source-operation recording path must acquire the same actor user-row lock **before reading consent and inserting/replacing an index row**, in the same transaction as the qualifying source operation. It must enforce exact kind/source ownership and current source eligibility. Do not use historical created/updated timestamps as consent evidence. At the foundation checkpoint no writer existed; the M4.5 slice below implements the source writers and records their separate race evidence.

### Deployment and remaining gates

**Verification (2026-11-27):** 82 new privacy/migration cases cover all eight preference combinations, exact projection/read-without-insert, strict request validation, session/account/role isolation, current-state checks, scoped purge/source/report/audit preservation, repeat false/no resurrection, injected post-insert/update/delete rollback, CSRF, shared throttles/Retry-After, sanitized errors, two-query service reads, no provider HTTP and migration constraints/up/down/reapplication. The final focused run includes those 82 plus 117 existing follow/profile/collection/discovery regressions:

| Target | Actual final result |
| --- | --- |
| SQLite `:memory:` focused | 199 passed, 2,842 assertions |
| PostgreSQL 18.7 disposable focused | 199 passed, 2,842 assertions |
| MySQL 8.4.13 disposable focused | 199 passed, 2,842 assertions |
| Full ordinary Core SQLite | 733 passed, two opt-in live Firebase skipped; 735 total, 7,571 assertions, zero failures |

On **each** PostgreSQL/MySQL target, independent processes passed six scenarios x three iterations (36 workers): first-time disjoint preference creation, partial updates preserving another enabled category, repeated disable/purge, and racing enable with restricted/banned/deactivated status updates. Tests verify serialized outcomes and subsequent enable denial; they are bounded probes, not exhaustive stress/recording-race evidence. Afterward, EXPLAIN of an equivalent actor/category SELECT predicate over 3,000 synthetic activities/100 actors chose `social_activities_user_id_id_index` on each engine. This justifies retaining the proposed leading-user index for now, not a production latency or large-account benchmark; production-like purge/write plans and feed query plans remain future acceptance work.

All network-engine targets used fresh official cached images, random loopback ports, generated process-only test passwords, tmpfs storage and no development volumes. MySQL used binary logging off, as in the existing follow harness; full engine CI and binary-logged deployment/role validation remain open. Every task-owned test container was removed; no persistent test volume was created. No Firebase/Catalog/TMDB request was made by the new tests or probes.

Commands from `backend`, only after verifying the disposable target (testing environment, SQLite memory or explicitly opted-in loopback `vybe_m46_test`, empty DB URL, array cache/session/mail, sync queue; no cached production configuration):

```powershell
# SQLite; add -d extension=pdo_pgsql for the disposable PostgreSQL target.
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit tests/Feature/ActivityPrivacyTest.php tests/Feature/ActivityMigrationTest.php tests/Feature/FollowsTest.php tests/Feature/UserFollowMigrationTest.php tests/Feature/PublicProfileTest.php tests/Feature/PublicCollectionsTest.php tests/Feature/PublicCollectionDiscoveryTest.php
# Full suite used SQLite :memory: only, with ordinary application time.
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit
php vendor/bin/pint --test app/Http/Controllers/Api/V1/ActivityPrivacyController.php app/Http/Requests/Activity app/Http/Resources/ActivityPrivacyResource.php app/Models/ActivityPrivacySetting.php app/Models/SocialActivity.php app/Services/ActivityPrivacyService.php database/migrations/2026_11_27_000001_create_activity_sharing_tables.php tests/Feature/ActivityPrivacyTest.php tests/Feature/ActivityMigrationTest.php routes/api.php
```

Targeted Pint and all 12 changed/new PHP syntax checks passed. `bootstrap/app.php` retains the same five pre-existing Pint categories as an independently checked HEAD copy; no unrelated formatting was applied. Its two edited conditions only extend existing safe exception behavior to `activity-privacy.*`. Git whitespace checks passed. Temporary guarded engine/probe scripts outside Git supplied independent-worker and EXPLAIN evidence; they are not new application dependencies or production test hooks.

Deploy the additive migration before enabling the dependent Core endpoints, after verifying the actual Core connection, backup and intended deployment role. Do not migrate Catalog. No environment/dependency changes or historical backfill are needed. SQLite/PostgreSQL use the schema enum abstraction's CHECK; MySQL uses native enum with the application's existing strict SQL mode. The kind constraint does not reference the cascading user FK, avoiding the earlier MySQL self-follow CHECK restriction. Rollback drops activities before settings and destroys only these tables' data; prefer a forward fix after real consent/activity exists.

For a later authorized deployment, from `backend` on the independently verified Core connection (not executed against development here):

```powershell
php artisan migrate:status
php artisan migrate --path=database/migrations/2026_11_27_000001_create_activity_sharing_tables.php --force
```

The migration was exercised **only on independent disposable test databases** in this task, not development/Neon/shared/production. Development containers and volumes remain untouched. Source recording is addressed in the subsequent M4.5 slice below. Feed reads, frontend public-audience consent controls, profile activity/reviews, full engine CI, deployed session/provider checks and M4.7 integrated acceptance remain outstanding. Frontend was unchanged and its previously reported 358-test baseline was not rerun; no browser acceptance is claimed for this backend-only slice.

## M4.5 transactional activity recording backend

**Second backend slice (2026-11-27), PDF item 9; M4.5/M4.6 remain partial.** Started from the clean privacy checkpoint `0c16a65` on `feature/m4-social-discovery`, retaining M4.4 `25c7e0b` and the existing social foundation. No new endpoint, DTO, migration, configuration, dependency, frontend or Catalog change is introduced. At this recording checkpoint there was no feed/profile-activity/profile-review read surface; the subsequent authorized-read slice below implements the first two only.

### Qualifying source actions

| Source operation | Activity-index behavior with current active/verified/non-pending actor and category opt-in |
| --- | --- |
| New visible review | Record one `review` entry referencing the review PK, not TMDB ID |
| Review edit | Never create/reorder activity, including historical edits after enabling |
| Authorized review deletion | Remove own matching reference in the deletion transaction, regardless of consent; restricted deletion remains allowed |
| First rating | Record one `rating` entry referencing the rating PK |
| Meaningfully changed rating | Compare actual previous value under lock; delete old index row and conditionally insert a new ID/server occurrence time |
| Identical rating repeat | No activity creation/replacement/reordering, including historical repeats after enabling; existing source upsert timestamp behavior is preserved |
| Authorized rating deletion | Remove matching index reference and source atomically; existing active-account requirement is unchanged |
| New public custom collection / private-to-public transition | Record publication against collection PK |
| Public-to-private / collection deletion | Remove matching index reference atomically; authorized restricted withdrawal/deletion remains allowed |
| Republication after withdrawal | New publication entry only if currently consented/eligible |
| Public metadata/membership change / redundant public visibility | Never generate/reorder activity, including historical public collections after enabling |
| Favorites / any non-null system key | Never record, even if inconsistent data marks the collection public |

Review hiding/restoration/spoiler moderation is unchanged. Temporary hiding can retain a reference; restoration does not create/reorder activity. Revoked entries stay absent after restoration. Existing reports and administrative audit records remain retained. Activity sharing does not change source content visibility, aggregates or recommendation preference/revision behavior.

### Transactional implementation and integrity

`ActivityService` is a focused Core service, not an event bus or separate transaction owner. `record`, rating-only `replace`, and `remove` require an existing source transaction. The service acquires/reuses the actor user-row lock, reloads the concrete Review/MovieRating/Collection source under lock, and rejects missing/foreign sources. It reads settings through a locking read to avoid stale MySQL repeatable-read snapshots. Missing settings mean disabled; recording never creates preferences. Eligibility failure suppresses activity without introducing new denial of otherwise authorized private source operations; source-service permissions still apply independently.

Source services call recording only at qualifying integration points. Source existence/ownership and live visibility/system-key eligibility are checked against persisted state. Already indexed sources retain their original position; inconsistent index ownership is rejected. Replacements purge by actor/kind/source before inserting an eligible replacement; all changes roll back with the original rating on failure. Stored activity remains only actor ID, allowlisted kind, source PK and application-server `now()` occurrence time plus the generated ordering ID. No client timestamp or copied content is stored. The shared explicit kind-to-preference map now lives on `SocialActivity::PRIVACY_SETTINGS` and is used by recording and revocation.

`ReviewService::create/delete`, `RatingService::put/remove` and `CollectionService::create/update/delete` retain the original source transaction, actor lock and bounded three-attempt retries. Collection update now uses the same bounded retry count as the other mutations. Review edits, collection memberships and moderation have no recording hook. Catalog confirmation remains before source transaction/lock acquisition; no provider request is added inside the lock. No existing post-commit synchronization is moved or replaced.

Every source and privacy writer must retain the shared actor-lock invariant. If source commits first, disable subsequently purges its index entry. If disable commits first, recording sees false. Re-enabling does not backfill old sources; only subsequent qualifying actions record. Actor restriction/ineligibility alone retains previously consented references, so future readers must enforce current eligibility on every read. Source/activity insert, replacement, deletion and withdrawal failures must roll back together.

Repository deletion review found the source deletions in the three integrated services; moderation changes visibility/spoilers rather than deleting sources. Actual user deletion still uses the existing cascading FKs. Unexpected raw database/source deletion can orphan logical references: future readers must require matching live source existence, actor ownership, current consent, visibility and account eligibility in SQL, with safe projections and bounded Catalog enrichment. No cleanup worker is introduced.

### Deployment and outstanding acceptance

**Verification (2026-11-27):** 59 new recording tests passed (317 assertions). They cover per-category opt-in/defaults, new versus historical actions, review edit/moderation/spoilers, meaningful/identical rating semantics and source timestamps, publication/withdrawal/republication, system exclusions, stale actor/source checks, restricted private/withdrawal operations, foreign/missing/inconsistent references, source/report/audit/aggregate preservation, and injected failures after source/activity writes, replacement and cleanup. Preflight callbacks verify metadata confirmation precedes the source transaction and exercise consent/account changes before lock acquisition. No external HTTP was sent by these tests.

| Final run | Actual result |
| --- | --- |
| Focused recording/privacy/migration/source/moderation/recommendation/social, SQLite `:memory:` | 376 passed, 4,972 assertions |
| Same focused set, disposable PostgreSQL 18.7 | 376 passed, 4,972 assertions |
| Same focused set, disposable MySQL 8.4.13 | 376 passed, 4,972 assertions |
| Full ordinary Core SQLite | 792 passed, two opt-in live Firebase skipped; 794 total, 7,888 assertions, zero failures |

The full suite increases the privacy checkpoint's 733 passing tests by exactly the 59 new cases; existing assertions/tests were not weakened. Targeted Pint and syntax checks passed for all seven changed/new PHP files; whitespace checks passed. No frontend changes/reruns or browser evidence are claimed. Provider-dependent behavior in existing tests uses fakes; existing fake-Catalog timing output is not live-provider latency.

**Real concurrency, each PostgreSQL/MySQL engine:** 84 controlled ordered pairs plus six sequential-cycle workers, **174 independent workers total per engine**. The first worker pauses in a test-only SQL listener after acquiring the actual source/consent actor lock. The parent then verifies the second worker is blocked using `pg_stat_activity.wait_event_type = Lock` or MySQL `performance_schema.data_lock_waits` joined to its connection thread, before releasing the first. Ordering does not rely on sleeps. Assertions inspect persisted source values, consent, index cardinality/order and per-worker activity inserts, not just response status:

- Consent versus review creation, rating creation/change, public collection creation and private-to-public publication: both orders, three iterations each (60 workers). Source-first records then is purged; disable-first creates no activity; final disabled categories retain no entries and authorized source mutations persist.
- Concurrent identical and meaningful rating combinations: four ordered cases, three iterations (24 workers), checking current stored-value comparison and replacement/no-replacement.
- Publication versus withdrawal: both orders, three iterations (12 workers), checking final visibility, cleanup and fresh republication ID.
- Recording versus restricted/banned/deactivated status: review creation, rating change and publication, both orders, two iterations (72 workers). Status-first denies the mutation; source-first commits activity that is retained during temporary ineligibility, as approved.
- One disable/re-enable/history/subsequent-action cycle per kind (six additional workers), plus an autocommit invocation confirming the recording service rejects calls outside a source transaction. Old edits/repeats never restore purged entries; subsequent qualifying actions can record and be revoked again.

These are bounded controlled probes, not exhaustive stress tests. Temporary scripts outside Git supplied worker orchestration, metadata-only synchronization and fake Catalog confirmation. Both engines used independently verified testing-only loopback `vybe_m45_test` targets, official cached images, random ports, process-only generated passwords and tmpfs storage with no developer volumes. MySQL's temporary test user received lock-observation privileges only inside that disposable container; these are **not** deployment privileges required by application code. MySQL binary logging was off, so binary-logged deployment/trigger validation inherited from M4.4 remains a separate gate. All task-owned containers were removed; no development database migration or source action was executed. No persistent test volume was created.

Exact commands from `backend`, after the disposable-target guard/preflight and process-local test configuration (testing, empty DB URL, array cache/session/mail, sync queue; SQLite memory or explicitly opted-in loopback `*_test` database):

```powershell
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit tests/Feature/ActivityRecordingTest.php
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit tests/Feature/ActivityRecordingTest.php tests/Feature/ActivityPrivacyTest.php tests/Feature/ActivityMigrationTest.php tests/Feature/ReviewsTest.php tests/Feature/RatingsTest.php tests/Feature/CollectionsTest.php tests/Feature/ModerationTest.php tests/Feature/RecommendationsTest.php tests/Feature/CollectionVisibilityMigrationTest.php tests/Feature/FollowsTest.php tests/Feature/UserFollowMigrationTest.php tests/Feature/PublicProfileTest.php tests/Feature/PublicCollectionsTest.php tests/Feature/PublicCollectionDiscoveryTest.php
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit
php vendor/bin/pint --test app/Services/ActivityService.php app/Services/ActivityPrivacyService.php app/Services/ReviewService.php app/Services/RatingService.php app/Services/CollectionService.php app/Models/SocialActivity.php tests/Feature/ActivityRecordingTest.php
```

The full command ran on SQLite only; the 376-test command also ran on PostgreSQL with `-d extension=pdo_pgsql` and on MySQL. Guarded temporary engine scripts then ran the independent-worker probe. PHP syntax was checked with `php -l` for each of those seven PHP files; `git diff --check` and untracked-file whitespace checks were run from the repository root.

The existing `2026_11_27_000001_create_activity_sharing_tables.php` migration is a prerequisite for both privacy endpoints and these source integrations. It has **not** been applied to development by this task. Verify the target Core connection, backup and role, apply that approved migration before deploying dependent code, and do not migrate Catalog. There is no new migration or historical recording/backfill. Rolling back already-populated privacy/index tables loses consent/index data; prefer forward fixes. See the foundation deployment commands above.

The approved public audience remains followers' feed **and everyone/guests on public-profile activity**, requiring clear future opt-in disclosure. Following/profile activity endpoints are implemented in the subsequent read slice below. Public-profile review listings, frontend privacy controls/cards, browser/provider acceptance, full engine CI, production-scale query plans and M4.7 acceptance remain outstanding. No frontend rerun is claimed for this backend-only slice. This is part of the combined M4.3-M4.7 delivery; no separate PR or PR description is prepared.

## M4.5-M4.6 authorized activity reads backend

**Third backend slice (2026-11-27), PDF item 9; full M4.5/M4.6 acceptance remains pending.** Started from clean recording checkpoint `a725e43` on `feature/m4-social-discovery`, retaining privacy `0c16a65`, follows `25c7e0b` and the earlier social foundation. No source recording, authentication, existing public identity/collection DTO, Catalog, recommendation, dependency or schema change. The existing activity-sharing migration remains unapplied to development.

### Audience, endpoints and errors

| Endpoint | Audience and scope | Throttle |
| --- | --- | --- |
| `GET /api/v1/me/activity?per_page=20&cursor=...` | Session viewer must be verified, active/restricted, not invitation-pending. Only currently followed eligible actors; own activity is not automatically included. Unfollow removes subsequent access; refollow may reveal retained, still-consented activity. No role bypass. | Shared `library-read` |
| `GET /api/v1/users/{id}/activity?per_page=20&cursor=...` | Anyone, including guests/non-followers, may read the eligible subject's explicitly shared activity. Exact existing public-profile subject eligibility: active/restricted, verified, not pending. Missing/ineligible subject gets indistinguishable 404; eligible empty subject gets 200 empty page. | Shared `community-read` |

Following grants no private-content privilege. Both endpoints are `Cache-Control: no-store, private`, including errors. Existing Sanctum/session/access/verification infrastructure is preserved. Private guests receive 401; denied accounts 403 with existing banned/deactivated codes; input errors 422; throttling 429 preserves Retry-After; unexpected failures use the existing sanitized 500 envelope. Named routes `activity.following` and `activity.profile` extend exception handling only for `activity.*`; unrelated endpoints retain their previous behavior. Public activity never exposes the privacy settings DTO or owner-only review controls.

### Cursor contract

The original read checkpoint supported `per_page` and `cursor`; the approved optional Social Hub enhancement below adds `kind` consistently to both existing activity APIs. GET bodies are rejected. `per_page` is integer 1-50, default 20. Public subject IDs retain existing positive 32-bit route validation. Reject page numbers, forged viewer/user/follow IDs, unknown parameters, arrays, empty/oversized/malformed cursors and unsupported versions.

`ActivityCursor` is a small shared validation/encoding helper because the repository had no existing cursor convention. It uses canonical unpadded base64url of `v1:<positive decimal activity ID>`, at most 31 characters. ID arithmetic/comparison never passes through floats. Boundaries permit the full unsigned BIGINT range through `18446744073709551615`, rejecting zero, leading zeros and overflow. Signed SQLite/PostgreSQL treat a boundary above their native maximum as above all stored IDs without binding an overflowing BIGINT; MySQL uses its native unsigned comparison. The opaque token is not secret, signed authorization or a permission grant: every query independently enforces scope and eligibility, even if a cursor is reused across viewers/subjects.

Rows are ordered by activity ID descending and queried below the exclusive cursor boundary, with one lookahead row and no global total/page count. Activity IDs are JSON strings. ID ordering is deterministic but is **not exact chronological commit ordering** under concurrency. New higher IDs appear on refresh rather than being inserted into an existing forward traversal; this is not a snapshot or an exactly-once delivery guarantee. No time-retention policy is added.

The next cursor is based on the last original scanned eligible candidate, not the last serialized survivor. Revalidation may shorten or empty a page. If the initial lookahead showed more candidates, an empty filtered page still carries a valid next cursor. There is no refill loop or unbounded additional provider request.

### M8.5.1 Community feed

`GET /api/v1/community/activity` is guest-readable under `community-read` with `Cache-Control: no-store, private`. It accepts `per_page`, `cursor` and optional `kind=review|rating|collection` and returns the existing activity projection. The same actor eligibility, consent and current source visibility checks run across all actors and repeat after Catalog enrichment. Watches are used only for the separately opted-in Circle recommendations.

Community uses a canonical base64url `e1:<activity ID>` cursor. Following and profile retain their `v1:<activity ID>` cursors. A cursor from one version is rejected by the other. The SPA mounts only the selected feed, with scope-specific routes and query keys. Activity edits and withdrawals also invalidate the Community read cache.

### Shared SQL authorization and fresh projections

`ActivityReadService` keeps reads separate from transactional recording. One shared query joins activity, actor and current settings, with type-specific source joins. Actor must be currently active/restricted, verified and not pending; corresponding sharing must be true; index and source must still exist with exact kind/source ownership. Missing settings disable sharing. Reviews require current `visibility=visible`; ratings require current 1-5 source values; collections require public visibility and null system key, excluding Favorites and every other system collection. Private feed adds a current session-viewer follow EXISTS condition; public activity scopes the actor to the validated subject. All source/actor/category/follow filtering happens **before pagination**, not only in serialization. No historical source reconstruction/backfill.

Actor and source projections are retrieved in the same bounded SQL statement. Collection counts use the existing indexed membership relation; top-three previews use a bounded window query with the same authorization scope. This is fixed-round-trip source/actor loading, not per-card queries. Actor serialization reuses `PublicProfileResource` and the trusted avatar accessor; collection serialization reuses `PublicCollectionResource`, never the owner resource.

Recording audit: restricted rating writes are already rejected by both the active-account route middleware and freshly locked `RatingService`. The new regression test confirms a denied change leaves both original rating and retained public activity value unchanged. Existing replacement also purges old references before a nonqualifying replacement can return. No demonstrated stale-rating defect required a recording-service correction, so prior source integrations were left unchanged.

### Final discriminated DTOs

Every entry has `id: string`, `kind: review | rating | collection`, `occurred_at: UTC ISO-8601` (existing six-fractional-digit `toISOString` convention), and `actor: {id: integer, username: string, avatar_url: string | null}`.

| Kind | Additional exact projection |
| --- | --- |
| `review` | `review: {id: string, tmdb_id: integer, body: string, contains_spoilers: boolean, created_at: UTC timestamp | null, updated_at: UTC timestamp | null}`, `movie: normalized summary | null`, `metadata_status: available | missing | unavailable` |
| `rating` | `rating: {tmdb_id: integer, rating: integer 1-5}`, `movie: normalized summary | null`, `metadata_status: available | missing | unavailable`. Member rating is separate from `movie.tmdb_rating`. No personal rating ID/history/timestamps. |
| `collection` | `collection: {id: integer, name: string, description: string | null, movie_count: integer, creator: exact public identity, preview_movies: [{tmdb_id: integer, title: string | null, poster_path: string | null}]}`; at most three previews in existing membership-created/ID descending order. No owner/system/visibility/membership fields. |

Review `contains_spoilers` is the effective author OR moderator flag. No separate moderator flag, visibility, reports, moderation notes or owner controls are emitted, even for owner/admin. Body/timestamps are current eligible review values, not copies in the activity index. The review ID is also a precision-safe string in this new DTO; the existing movie-review endpoint is unchanged.

Response envelope (synthetic):

```json
{"data":[{"id":"120","kind":"rating","occurred_at":"2026-11-27T10:00:00.000000Z","actor":{"id":17,"username":"film_fan","avatar_url":null},"rating":{"tmdb_id":550,"rating":4},"movie":null,"metadata_status":"missing"}],"meta":{"per_page":20,"next_cursor":null,"metadata_unavailable":false}}
```

No actor email, role/status, Firebase identity, private preferences/counts/history, source ownership metadata or internal moderation information is exposed.

### Metadata budget and mandatory revalidation

Collect at most one movie ID per review/rating and three per collection, deduplicate, then call existing cache-only `MovieCatalogClient::summaries` in chunks of at most 50: maximum 150 IDs and three requests for a 50-card page, zero on empty pages. Catalog receives **only TMDB IDs**, not users, relationships, preferences or review text. There is no new retry/cache/provider transport. Missing summaries yield null metadata with `missing`; failed chunks yield `unavailable`. Partial/complete outages retain otherwise authorized source references. Collection previews preserve IDs and use null title/poster on missing/unavailable metadata; envelope `metadata_unavailable` records any failed batch.

After all provider calls, fresh statements recheck viewer or subject eligibility, then requery **only the original candidate activity IDs** through the complete shared eligibility query and reload current source/actor projections and authorized previews. Removed/replaced IDs are excluded. Current body, effective spoilers, ratings, names/counts/previews and actor username/avatar are used. If movie references/previews changed, metadata is looked up by the **current** movie ID; an unfetched new ID safely falls back to null/`missing` (or null preview fields), with no extra Catalog request. This includes missing/outage paths.

Production HTTP handlers do not open a database transaction or acquire locks for these reads; no old transaction snapshot or loaded Eloquent relation is reused across Catalog I/O. These APIs are intended for autocommit request handling, not invocation inside an unrelated caller's long-running repeatable-read transaction. There remains an unavoidable race between the final authorization statements and network delivery; this does not erase information already delivered to another browser. It does ensure every subsequent request and post-enrichment check applies current authorization.

### Verification and remaining gates

110 new read tests passed on disposable SQLite (1,388 assertions), covering both audiences, all eight category combinations, role/state matrix, follow/unfollow/refollow, source/owner/consent/moderation/system/orphan filters before pagination, exact projections, spoofed input/body rejection, precision-safe cursors, partial/empty pages, metadata outages/batches and fake-Catalog-time revocation/projection changes on both endpoints. These controlled same-connection Catalog fakes are distinguished from the independent-connection probes below.

| Actual final regression run | Result |
| --- | --- |
| Focused read/recording/privacy/migration/source/moderation/recommendation/social, SQLite | 486 passed, 6,360 assertions |
| Same focused set, PostgreSQL 18.7 | 486 passed, 6,360 assertions |
| Same focused set, MySQL 8.4.13 | 486 passed, 6,360 assertions |
| Full ordinary Core SQLite | 902 passed, two opt-in live Firebase skipped; 904 total, 9,276 assertions, zero failures |

This adds 110 passing tests to the 792-pass recording checkpoint without changing or weakening previous tests. Targeted Pint passed for eight PHP targets; all nine changed/new PHP files passed syntax checks. Bootstrap retains exactly the same five pre-existing Pint categories as an independently checked HEAD copy; its only changes extend the two named-route JSON/error conditions. Git whitespace checks passed. No frontend tests/browser checks were rerun or claimed; provider tests use fakes, not real TMDB/Firebase acceptance.

**Measured domain budget, on all three engines:** six statements in maximum-size collection-page fixtures, four for rating-only pages, three for initial empty pages; mixed pages use the same at-most-six-statement path, also exercised by the engine plan probes. These exclude authentication/session/throttle queries and fixture setup; they include both eligibility checks, candidate/final SQL and the two collection-preview queries where applicable. The maximum-size fixture verified six domain statements for 50 collections (with lookahead), 150 deduplicated IDs and exactly three 50-ID requests on both endpoints; serialization does not lazy-load actors/sources. Correlated collection counts are indexed work inside the source statement, not a global activity total; fixed round trips are not a claim of constant CPU or production latency.

**Real revalidation concurrency, each network engine:** 48 independent read workers using distinct database connections. Ten actor/source change cases ran for each endpoint, twice: consent revocation, actor ban, review hiding/spoiler change, rating replacement, collection withdrawal, source deletion, identity change, movie-reference change and preview-reference change (40 workers). Four private viewer/follow cases ran twice: unfollow, ban, unverified and pending (eight workers). Readers paused at the fake Catalog boundary with both Laravel transaction level zero and PDO outside a transaction. A different connection committed the actual source/privacy/follow/moderation change before releasing enrichment; final DTO/status assertions observed that commit. This is real concurrent database transaction evidence with simulated Catalog transport, not a live-provider or exhaustive stress test. The prior 174 recording-worker probes were not needlessly repeated because recording logic was untouched.

Disposable-engine EXPLAIN captured the actual profile/feed candidate queries on 3,600 explicit synthetic activities across 120 actors, 12 followed. Both engines used `social_activities_user_id_id_index` and existing source/membership indexes; MySQL profile used a backward index scan, feed used its existing follow index plus temporary ordering/filesort; PostgreSQL used actor-scoped index/bitmap paths with bounded result sorting. Small settings/follow relations sometimes used planner-selected sequential scans. No demonstrated index blocker justified another migration. Larger/sparse-follow/high-activity distributions, production latency and feed stress remain acceptance work. MySQL additionally read and paginated real activity IDs `18446744073709551615` and `18446744073709551614` without precision loss.

All network-engine tests/probes used independently verified testing-only loopback `vybe_m45_read_test`, empty DB URL, tmpfs storage, random ports, process-only generated test passwords and cached official images. MySQL binary logging was off; inherited binary-logged follow-trigger deployment validation remains open. All task-owned containers were removed, no persistent testing volume was created, and both development PostgreSQL containers/volumes were preserved. No development/shared migration was executed.

Exact commands from `backend`, after verified disposable target/process-local testing selection (SQLite memory, or explicitly opted-in loopback `*_test`; array cache/session/mail and sync queue):

```powershell
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit tests/Feature/ActivityFeedTest.php
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit tests/Feature/ActivityFeedTest.php tests/Feature/ActivityRecordingTest.php tests/Feature/ActivityPrivacyTest.php tests/Feature/ActivityMigrationTest.php tests/Feature/ReviewsTest.php tests/Feature/RatingsTest.php tests/Feature/CollectionsTest.php tests/Feature/ModerationTest.php tests/Feature/RecommendationsTest.php tests/Feature/CollectionVisibilityMigrationTest.php tests/Feature/FollowsTest.php tests/Feature/UserFollowMigrationTest.php tests/Feature/PublicProfileTest.php tests/Feature/PublicCollectionsTest.php tests/Feature/PublicCollectionDiscoveryTest.php
php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit
php vendor/bin/pint --test app/Support/ActivityCursor.php app/Services/ActivityReadService.php app/Http/Controllers/Api/V1/ActivityController.php app/Http/Requests/Activity/FeedRequest.php app/Http/Requests/Activity/PublicActivityRequest.php app/Http/Resources/ActivityResource.php tests/Feature/ActivityFeedTest.php routes/api.php
```

The full suite ran on SQLite only; the focused set also ran on disposable PostgreSQL with `-d extension=pdo_pgsql` and on MySQL. Guarded temporary scripts outside Git supplied cross-connection revalidation and EXPLAIN/unsigned-ID evidence; no new application dependency/test hook was added. Syntax checks used `php -l` for all nine PHP files, followed by root `git diff --check` and untracked-file whitespace checks.

**Backend-checkpoint deployment note:** the existing activity migration was pending when these backend tests ran. The developer subsequently applied it locally; read-only batch-4 verification and current frontend status are recorded in the frontend audit below. Other deployments still require verified target/backup/role checks. Public-profile review listing, manual/browser/provider acceptance, engine CI/performance and M4.7 remain open. No new schema/configuration or separate PR is introduced.

## M4.5-M4.6 frontend integration and final audit

**Implemented, ready for developer acceptance; browser/integrated acceptance is not complete (2026-11-27).** Preserved clean backend checkpoint `34915c8` on `feature/m4-social-discovery` and the existing uncommitted frontend work. Final audit added only the confirmed movie-return correction and six regression cases, plus documentation. No backend source, dependency, environment, credential or migration change; no commit, push or PR action.

### Local runtime evidence

The developer reports applying `2026_11_27_000001_create_activity_sharing_tables.php` to local Core PostgreSQL `127.0.0.1:55435`, database `vybe_core`, in 88.33 ms. The developer inspected both tables, constraints/defaults/indexes/cascades and initial zero records, consistent with no historical backfill. This is developer evidence, not agent-performed migration. Backup completion and before/after source-table counts were **not evidenced** and are not claimed.

Agent read-only verification matched that exact local connection, successfully connected, confirmed both tables exist and obtained `migrate:status`: **batch 4, Ran**. No migration was repeated. `route:list` and existing controllers/resources/SQL were inspected read-only for the four activity/privacy endpoints; frontend paths, parameter allowlists, strict PATCH boolean, capability, cursor and discriminated DTO contracts match. No incompatibility required backend changes. No live PATCH, sharing-preference change or activity creation was performed.

Normal development processes were started only for the missing listeners: Core 8000, Catalog 8001 (temporary existing PHP extension flags), Vite 5173 with strict port selection. Listener checks confirmed one process per port; health GETs returned 200, frontend HTML `/activity` returned 200 and unauthenticated Core activity GET returned 401. Processes remain running. These are availability checks, not authenticated browser/provider acceptance; no accounts or content were created. The two existing PostgreSQL development containers/volumes were preserved.

### Frontend behavior and privacy

- Lazy `/activity` route stays inside `RequireAuth`; verified-member navigation and page title are integrated. Public `/users/:id` adds a shared-activity section after eligible identity, preserving existing identity, relationships and collections.
- Both lists use one bounded 20-item cursor page at a time. Private URL uses `cursor`; public profile uses `activity_cursor`, independently preserving collection `page` parameters. Browser history works through URL updates; newest/older controls handle empty filtered pages with next cursors. No unbounded accumulation, polling or retention policy.
- Activity IDs/review IDs remain strings, including unsigned BIGINT; cursors are canonical bounded base64url strings validated without Number conversion. Only approved query fields go to Core. Responses are explicitly projected, reject malformed/wrong-subject/mismatched-movie data, and do not add private or owner-only fields.
- Read-only cards reuse `MovieCard`, `CollectionCard`, trusted `Avatar` and the existing spoiler `ReviewBody`. Extracting the body changed only its export/prop type; existing review controls and spoiler behavior remain intact. Activity cards have no edit/delete/report controls. Missing metadata preserves movie links and degraded states; member `/5` ratings are distinct from TMDB ratings.
- Private `/profile#activity-sharing` provides three independent server-backed boolean controls. Before any toggle, disclosure explicitly states followers' feeds **and everyone, including signed-out visitors, on the public profile**. It explains default off, future qualifying actions only, no backfill, purge on disable, no restoration on re-enable and unchanged source reviews/ratings/collection visibility. No optimistic preference update or success message: both wait for a valid server response. Restricted capability permits enabled flags to be turned off, while false flags cannot be enabled. No role-based bypass.
- Errors/loading/invalid cursor/empty/outage/rate-limit states use existing UI primitives and safe messages. Cached cards are hidden during revalidation and after errors; placeholders do not carry another cursor/actor/account's cards. The design uses current tokens/assets, normal-flow cards, reduced-motion-compatible existing primitives and navigation spacing/wrapping for the extra entry. Responsive geometry remains **unverified**, not inferred from CSS/tests.

### Cache and session audit

Current private keys are `['me', viewer, 'activity', kind, cursor, 20]`; public keys `['public-activity', subject, kind, cursor, 20]`; `kind=null` means all. The original checkpoint used cursor-only variants; the optional Social Hub enhancement adds category/page-size isolation. Preferences remain `['me', owner, 'activity-privacy']`. Queries have zero stale/GC time, no automatic retries, focus/mount revalidation and AbortSignals; no persisted storage. Existing session cleanup classifies these keys for cancellation/removal on login/logout/account switch.

Privacy writes capture the actual current session object, check it before and after CSRF acquisition, and guard result/feedback synchronization. A late response cannot repopulate cleared owner caches. Confirmed privacy/follow/review/rating/collection/identity/admin/moderation changes cancel affected activity requests, remove inactive entries and reset active observers before refetch. Actor-specific public pages are targeted where known; personalized feeds reset because changed membership/consent can affect contents and page boundaries even if the actor was previously absent. Unknown-subject moderation resets activity reads only. The activity helper does **not** invalidate unrelated movie/recommendation/library/collection keys; original domain invalidation remains unchanged.

This provides local-client invalidation and fresh authorized reads, not push revocation across other tabs/browsers or erasure of information already delivered. Other clients revalidate on navigation/focus/explicit retry; backend post-enrichment checks remain authoritative.

**Confirmed final-audit correction:** movie cards already passed their origin, but movie details' existing return whitelist rejected `/activity` and `/users/:id`. Added only those same-origin destinations, preserving cursor queries and appropriate back labels while retaining old destinations and rejecting external URLs, protocol-relative paths, backslashes and CR/LF. Six real page-rendering regressions cover those boundaries. Creator-profile return navigation also permits only approved movie/activity origins. No existing assertions were removed or weakened.

### Actual frontend verification

From `frontend`, rerun after the audit correction:

```powershell
npm test -- --reporter=dot
npm run lint
npx tsc -b --noEmit
npm run build
```

Results: **396 tests passed across 25 files**, including **38 activity/privacy/navigation tests**; original 358-test baseline remains green. The interim implementation had 390/32, then the six audit regressions raised totals. Lint (existing oxlint script), TypeScript and production build all passed. Focused activity suite also passed 38 tests. Git whitespace checks include tracked and new files. Core/Catalog source did not change; prior backend suite results are retained as historical evidence, not claimed rerun here.

Browser automation was interrupted by detected user input, followed by a minimized browser. It stopped; **no VYBE page visual acceptance was established**, and the final-audit phase did not resume browser control. Static rendering, API fakes and query observers are automated evidence, not visual/bounding-box/keyboard verification.

### Manual developer acceptance checklist — outstanding

Use existing authorized test accounts/data. Preference/content/account-status changes require the developer's explicit test authorization; the agent did not perform them.

1. Guest eligible public profile: shared activity only; no private identity/preferences/collections; unavailable/invalid subject states.
2. Eligible member Following Activity: direct URL/refresh, loading/error/retry/empty, mixed cards, newest/older cursors and history. Guest route guard and restricted read access.
3. Each sharing category: public-audience disclosure, confirmed success/failure, independent enable/disable, no backfill, purge and non-restoring re-enable; originals unchanged.
4. Follow/unfollow/refollow: relevant feed refreshes; no private-content permission gained.
5. Restricted account: existing true can become false, false cannot become true; banned/unverified/pending access follows server denial; no admin bypass.
6. Review spoiler conceal/reveal/hide, long text, current effective moderator flag; no owner controls in activity cards.
7. Collection publication/withdrawal/republication, membership preview/count refresh; private/Favorites/system lists never appear.
8. Logout/account switch with in-flight reads/writes: no previous account's cards/preferences or late success feedback.
9. Inspect **390, 768, 1024, 1440 px**, loaded/empty/error states and expanded/collapsed reviews; six-link navigation, long names/titles, poster fallback and no document horizontal overflow.
10. Keyboard tab order, focus visibility/restoration, checkbox labels/status/error announcements, cursor controls, movie/profile/collection links and safe return destinations.

At this frontend checkpoint, public-profile review listings remained open; their subsequent implementation is recorded below. Live/provider/deployed-cookie checks, broader engine CI/performance and M4.7 integrated acceptance remain open. Do not mark M4.5/M4.6 fully accepted or prepare a separate PR; preserve the combined M4.3-M4.7 delivery.

## Public-profile review listings (PDF item 9)

**Implemented with automated verification, 2026-11-27; integrated M4.7 acceptance remains open.** Started from clean `feature/m4-social-discovery` at activity frontend checkpoint `540e19d`. Prior M4.3-M4.6 implementation is preserved. This completes the functional profile-review listing requirement; it does not declare full M4 acceptance or introduce another PR.

### Public contract and authorization

`GET /api/v1/users/{id}/reviews?page=1&per_page=20` is guest-readable, without following or activity consent. Reuses canonical public Core ID bounds `1..2147483647`, page `1..10000` (default 1), per-page `1..50` (default 20). Unknown query parameters and all GET bodies are rejected with JSON 422. The same `community-read` throttle, Retry-After, `no-store, private`, indistinguishable missing/ineligible 404 and sanitized 500 apply, even without an Accept header. Bootstrap changes extend only the two named-route conditions; unrelated endpoints retain their handlers.

SQL requires a verified, active/restricted, non-invitation-pending subject and visible reviews owned by that subject **before pagination and totals**. Hidden/deleted/other-user reviews are excluded. Order is `created_at DESC, id DESC`; edits do not bump creation order. Public reads never write settings or activity. Historical visible reviews are listed without activity backfill; disabling review activity sharing does not remove public reviews.

Exact response example (synthetic):

```json
{"data":[{"id":"901","tmdb_id":550,"author":{"id":17,"username":"movie_fan","avatar_url":null},"body":"A thoughtful film.","contains_spoilers":false,"created_at":"2020-01-01T00:00:00.000000Z","updated_at":"2020-01-01T00:00:00.000000Z","movie":null,"metadata_status":"missing"}],"meta":{"page":1,"per_page":20,"total_pages":1,"total_results":1,"metadata_unavailable":false}}
```

- `id` is a decimal **string** preserving the original database review BIGINT; Core user/TMDB IDs remain integers. Existing movie-page review DTO is unchanged.
- `author` is exactly the existing three-field public identity. `contains_spoilers` is author OR moderator flag. Nullable approved timestamps preserve creation/edit distinction.
- `movie` is the existing normalized `MovieSummary` or null: `tmdb_id`, `title`, `poster_path`, `backdrop_path`, `overview`, `release_date`, `tmdb_rating`, `tmdb_vote_count`. `metadata_status` is `available`, `missing` or `unavailable`; transport failure sets `meta.metadata_unavailable=true` while reviews/movie links remain usable.
- Explicit Resource excludes raw author/moderator spoiler flags, visibility, reports, audit/moderation notes, owner ID and private identity fields, including for an owner/admin caller.

### Enrichment, revalidation and performance

Reuses `LibraryMetadata` and the existing Catalog client. Only candidate movie IDs leave Core: deduplicated, at most 50, one summary request per nonempty page, none for empty pages. No review text/user data, per-review calls, cross-database query, Catalog change or transaction across I/O.

After enrichment, a fresh eligible public identity lookup and SQL-filtered original review-ID lookup recheck subject, existence, ownership, visibility, current body/spoilers/timestamps and identity. Metadata is bound to each original review ID **and** original movie reference; a changed reference receives null/missing metadata. Removed candidates are not replaced with newly created reviews. Fresh public-filtered totals are recomputed. Pages may therefore be short/empty after concurrent changes; this is ordinary offset pagination, not a persistent snapshot. As with existing social reads, a final-check/network-delivery race remains; already-delivered information cannot be recalled. These handlers use autocommit, not a caller's unrelated long repeatable-read transaction.

Measured endpoint/domain budget on disposable fixtures: **six SQL reads** for page sizes 1, 20 and 50, including a 50-resource serialized HTTP response; **four reads and zero Catalog calls** for an initially empty subject. Six reads are initial subject/count/page plus fresh subject/original candidates/count. No per-author lazy load. PostgreSQL 18.7 and MySQL 8.4.13 independently measured six reads/one Catalog request with transaction depth zero at HTTP transport.

EXPLAIN on **3,000 synthetic reviews across 100 subjects (30 per subject, one hidden)** used existing `reviews_user_id_tmdb_id_unique` on both engines. PostgreSQL used owner index scan plus sort; MySQL used `ref` on that index (30 estimated review rows) plus filesort. The fixture does not justify a schema/index change and is **not** a production-scale latency/capacity benchmark. High-volume single-author/deep-offset behavior and engine CI remain future verification gates. No migration added or runtime migration executed.

### Frontend and cache behavior

Public Reviews mounts only after successful public identity retrieval, separately from Shared Activity and Public Collections. Reuses read-only `ReviewCard` (no edit/delete/report callbacks), existing spoiler conceal/reveal/long-body controls, `MovieCard`/poster fallback, timestamps, `MovieState`, semantic styling and pagination. Adds invalid/loading/empty/unavailable/rate-limit/retry/metadata-degraded states; stale content is hidden during revalidation and after authoritative errors. Links are siblings, never nested.

`reviews_page` is independent from collection `page` and `activity_cursor`; pagination preserves other query parameters/return state. Existing movie-detail return whitelist already accepts profile query strings; no movie-detail behavior change was needed.

Queries use `['public-profile-reviews', subjectId, page]`, fixed frontend page size 20, cancellation signals, zero stale/GC duration, no retries, focus/navigation revalidation and no reconnect retry. API projection preserves string IDs and rejects malformed/mismatched author/movie payloads while discarding extra fields. Existing logout/account-switch cleanup includes this family.

Confirmed review create/edit/delete and profile identity writes cancel affected author reads, evict inactive entries and reset active observers before new results. Admin user changes target the affected author; moderation visibility/spoiler/resolve refreshes this public-review family because existing moderation responses provide no author ID (including empty/in-flight pages). Dismiss-only moderation does not refresh it. Unrelated ratings/recommendations/movie/collection caches are unaffected by this new helper. Existing activity invalidation is preserved; **activity privacy mutations do not invalidate public reviews**. Failed writes do not claim success or clear otherwise valid listings. Active-observer and late-response tests verify revoked content cannot be restored by a canceled request.

### Verification and acceptance

| Check | Actual result |
| --- | --- |
| New `PublicProfileReviewsTest` | **42 passed, 479 assertions** on SQLite; also included in both engine suites |
| Full ordinary disposable SQLite Core | **944 passed, 2 opt-in live Firebase skipped; 946 total, 9,755 assertions, zero failures** (baseline 902 passed/2 skipped) |
| PostgreSQL 18.7 selected regressions | **405 passed, 4,664 assertions** |
| MySQL 8.4.13 selected regressions | **405 passed, 4,664 assertions**; disposable container uses binary logging off |
| New frontend profile-review tests | **25 passed** |
| Full frontend | **421 passed across 26 files** (baseline 396/25); prior assertions preserved |
| Frontend lint / TypeScript / production build | All passed; lint emitted no warnings |
| PHP formatting/syntax | Six targeted Pint files passed; all seven changed/new PHP files passed syntax; bootstrap has the same five pre-existing Pint categories as an independently checked HEAD copy |
| Git whitespace | Passed; no staging/commit/push/branch/PR action |

Core command: `php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit` from `backend`, with process-only `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, empty `DB_URL`. The existing test safety guard and PHPUnit test-only identity settings remain unchanged. Focused command uses `tests/Feature/PublicProfileReviewsTest.php`. Each guarded network-engine suite ran this file plus `ReviewsTest`, `ModerationTest`, `PublicProfileTest`, `PublicCollectionsTest`, `PublicCollectionDiscoveryTest`, `ActivityFeedTest`, `ActivityRecordingTest`, `ActivityPrivacyTest` in temporary loopback `*_test` databases, then the index/query-budget probe. PostgreSQL temporarily loads `pdo_pgsql`. Task containers used only tmpfs, were stopped/removed afterward, and both permanent development containers and named volumes remain intact. No development records, environment, credentials, dependencies or schema were changed.

Frontend commands from `frontend`: `npm test -- --reporter=dot`, `npm run lint`, `npx tsc -b --noEmit`, `npm run build`. Focused run adds `src/features/reviews/tests/PublicProfileReviews.test.tsx`. Provider enrichment uses HTTP fakes; this is not live TMDB/Firebase/session acceptance. No additional independent-worker concurrency probe was run for this slice; deterministic mutations during enrichment and real-engine queries cover its new read path.

The **developer confirmed successful manual review, rating, collection and following activity workflows**. That evidence is separate from agent tests and does not establish acceptance of the newly added Public Reviews UI. The previous browser interruption was respected; no browser automation resumed here. Remaining restricted-account, interactive spoiler reveal/hide, cross-account isolation, responsive **390/768/1024/1440 px**, keyboard/focus/overflow, direct URL/refresh/back-navigation and integrated provider/session acceptance are explicitly deferred to **M4.7**. Test these with public historical reviews while activity sharing is off, pagination alongside collections/activity, moderator revocation, long bodies and missing posters. Do not mark M4 fully accepted before that integrated review.

### Changed-file inventory for this slice

| Files (relative to repository root) | Purpose |
| --- | --- |
| `backend/app/Http/Controllers/Api/V1/PublicProfileReviewController.php` (new); `backend/app/Http/Requests/Reviews/PublicProfileReviewsRequest.php` (new); `backend/app/Http/Resources/PublicProfileReviewResource.php` (new) | Public endpoint, existing canonical validation, explicit projection |
| `backend/app/Services/ReviewService.php`; `backend/routes/api.php`; `backend/bootstrap/app.php` | Bounded current-source listing, route, scoped errors |
| `backend/tests/Feature/PublicProfileReviewsTest.php` (new) | 42 new backend cases |
| `frontend/src/features/reviews/types/publicProfileReview.types.ts` (new); `frontend/src/features/reviews/api/publicProfileReviewsApi.ts` (new) | Public DTO and Core-only API/projection |
| `frontend/src/features/reviews/hooks/publicProfileReviewCache.ts` (new); `frontend/src/features/reviews/hooks/usePublicProfileReviews.ts` (new) | Query identity/policy and safe cancellation/reset |
| `frontend/src/features/reviews/components/PublicProfileReviews.tsx` (new); `frontend/src/features/reviews/components/public-profile-reviews.css` (new); `frontend/src/features/reviews/components/ReviewCard.tsx` | Profile section/styling; accept precision-safe read-only IDs without changing movie review DTO |
| `frontend/src/features/profile/pages/PublicProfilePage.tsx`; `frontend/src/features/movies/components/MoviePagination.tsx` | Successful-identity mount; optional pagination query name/label preserving defaults |
| `frontend/src/features/reviews/hooks/useReviews.ts`; `frontend/src/features/profile/hooks/useProfile.ts`; `frontend/src/features/admin/hooks/useAdminUsers.ts`; `frontend/src/features/moderation/hooks/useModeration.ts` | Confirmed-write synchronization |
| `frontend/src/features/reviews/tests/PublicProfileReviews.test.tsx` (new) | 25 new frontend cases |
| `PROJECT_ROADMAP.md`; `docs/api/social-contracts.md` | Functional status, exact contract, evidence and pending acceptance |

**23 files: 12 modified, 11 new; no generated artifacts or secret/configuration files proposed.** HEAD remains `540e19d`; all changes remain unstaged for developer review.

## M4.7 integrated technical audit — developer acceptance pending

The [final technical audit and consolidated manual checklist](../development/m4.7-social-acceptance-audit.md) records the 2026-11-27 review from clean public-review checkpoint `92b6775` against foundation `36f65b2`. Objectives 8/9 have implemented functional coverage; **M4.7 is not complete**. PR #41 remains open/unmerged; read-only remote `dev` is `81bda53`.

Two demonstrated defects were corrected without changing policy, schema or response fields:

- Public collection discovery/author/movie reads now freshly check original collection/membership candidates, eligibility, visibility, current creator/count/previews after Catalog enrichment. Revoked candidates are excluded/404, with no refill or extra HTTP. Exact measured budgets are discovery **8 SQL**, author listing **10 SQL**, public movie page **7 SQL**; a 50-list/three-preview fixture retains three <=50-ID batches. Detail has no external I/O. Historical four-query discovery evidence above predates this security correction.
- Admin eligibility/identity changes now cancel/reset public identity and collection discovery/author/detail/movie caches, including absent targets and unresolved reads. Eligibility changes refresh all discovery page boundaries; known unrelated creators and movie/recommendation caches are preserved. Active refresh failures do not turn confirmed writes into failures. Review/activity privacy independence is unchanged.

The checkpoint reproduced **21 failing backend cases and two failing frontend cases** before correction. Final full Core runs on disposable **SQLite, PostgreSQL 18.7 and MySQL 8.4.13 each passed 965 tests, with two opt-in live Firebase skips (967 total, 9,891 assertions, zero failures)**. Frontend **426 passed/27 files**, lint/type/build passed. Unchanged Catalog SQLite **150 passed/3 SQLite numeric-migration skips (153 total, 667 assertions)**. Forty-two combined PHP Pint targets pass; all 43 changed/new PHP files pass syntax; bootstrap retains its independently reproduced five historical Pint categories. Working/combined/new-file whitespace and scoped secret/configuration review passed; no credentials or private records were output.

Each network engine also passed **18 independent committed-writer collection probes** during transaction-free simulated Catalog I/O. Prior unchanged follow/recording/privacy/read concurrency evidence was reviewed, not unnecessarily repeated. Synthetic 3,000-list/100-owner EXPLAIN fixtures used existing indexes with sorting; user statistics were not refreshed after insertion, so these are not representative production cardinality/latency benchmarks. No index/migration was added. Exact commands, budgets and limitations are in the audit.

Read-only local Core status confirms visibility/follow/activity migrations **Ran in batches 2/3/4**, without repeating a migration. Both development PostgreSQL containers/volumes are preserved; temporary test containers were removed. No Catalog, authentication/configuration, dependency, ranking or CI change. No browser/live-account control or commit/push/PR/branch operation.

Previously developer-confirmed collection/discovery/basic activity workflows remain separate from outstanding public-review, restricted-account, interactive-spoiler, cross-account, navigation, responsive **390/768/1024/1440 px** and keyboard acceptance. MySQL CI **8.0** (local test image 8.4.13), binary-logged trigger deployment permissions, actual CI, provider/session/deployment acceptance, backups/realistic query plans and foundation integration remain open. The consolidated checklist is the developer sign-off gate for the combined M4.3-M4.7 delivery.

## Optional Social Hub enhancement (2026-11-28)

**Implemented with automated verification; expanded M4.7 developer acceptance remains open.** This is an approved optional social experience enhancement, **not an additional original university requirement**. Started from clean `feature/m4-social-discovery`, `be388aa99722b0e2ba30c09ace997c9e3455f0bf`, preserving the completed technical audit and all earlier checkpoints. No migration, dependency, Catalog, Firebase, ranking or environment change.

### Member-only directory and privacy

`GET /api/v1/me/people?q=film&page=1&per_page=20`, named `people.index`, uses existing web/Sanctum/account-access/verification middleware, shared `library-read` (120/minute/member), `no-store, private`, and scoped sanitized JSON errors. Guests receive 401; banned/deactivated/unverified/invitation-pending viewers are denied. Active/restricted eligible viewers may browse; roles do not bypass account rules. Target SQL requires active/restricted, verified, not pending, excludes the viewer and retains the existing public ID upper bound `2147483647`. Already-followed eligible targets remain discoverable.

The accepted enumeration implications include searchable public identities and filtered directory totals, **only for authenticated eligible members**. No guest directory is added. Identity discovery is independent of activity consent: a member need not share activity to appear. Following grants no private-content access.

Exact response example (synthetic):

```json
{"data":[{"member":{"id":17,"username":"film_fan","avatar_url":null},"relationship":{"target_id":17,"is_following":false,"can_follow":true,"can_unfollow":false}}],"meta":{"page":1,"per_page":20,"total_pages":1,"total_results":1}}
```

`DiscoveredPersonResource` reuses exact `PublicProfileResource` and `FollowRelationshipResource` projections. No email, bio, role/status, invitation/provider information, follower counts, ratings or activity is returned. FollowService reuses current target eligibility and capability semantics with a fresh viewer lookup. Restricted viewers can unfollow existing edges but cannot initiate follows. Existing PUT/DELETE follow routes and CSRF/session protections remain unchanged; DELETE stays 204 and does not establish new follow permission.

### Search and pagination

- Missing `q` browses eligible other members. Explicit empty/whitespace-only `q` is **422**. Present `q` is trimmed/lowercased and must be 2-30 ASCII `[a-z0-9_]` characters; unknown fields, arrays, malformed pagination and all GET bodies (including `{}`/`[]`) are rejected.
- Literal prefix matching uses bound `LIKE ... ESCAPE '!'`, reusing existing query conventions. `_` is literal, not wildcard; `%` and email/fuzzy/substring/full-text inputs are unsupported. Search does not apply registration uniqueness/reserved-name validation.
- Fixed `users.id DESC` order, no popularity/personalized/relevance score. Page 1 default, `1..10000`; per-page 20 default, `1..50`. Filtering precedes totals and pagination. Eligible empty directory yields 200 with empty data and zero total pages. Offset pages may shift under concurrent registration/eligibility changes; no snapshot guarantee.

### Activity category contract

Both `GET /api/v1/me/activity` and `GET /api/v1/users/{id}/activity` now accept optional `kind=review|rating|collection`, in addition to existing `cursor` and `per_page`. All activity **omits** `kind`; `kind=all`, plural/unknown values and arrays are 422. Existing Laravel string trimming remains in effect. DTOs, source consent, eligibility, follow scopes, spoiler projection and no-store/error behavior are unchanged.

The category predicate is applied in SQL before cursor selection and movie-ID extraction, and in fresh original-ID/source/previews revalidation after enrichment. No client filtering of a loaded page, second round/refill, recording/backfill or cursor-version change. The existing v1 token remains an exclusive ID boundary; reusing it with another category traverses that category below the boundary and confers no authorization. A revoked candidate can leave a short/empty page with the original next cursor; clients retain older/newest navigation.

### Activity hub and synchronization

The existing authenticated `/activity` route, component file and main navigation destination are retained. Heading/title now read Activity, with ordinary accessible Following/Discover People view links. Only the selected view mounts data queries. Following retains its heading/cards and adds All activity/Reviews/Ratings/Collections links. Empty states offer All activity/Discover People and explain that members choose sharing; zero cards does not imply zero follows.

Directory URL: `/activity?view=people&q=film&people_page=2`; Following URL: `/activity?kind=review&cursor=...`. Following is default (`view=following` also accepted); generated Following links omit `view`. View switching **preserves inactive view's submitted query/page/category/cursor state**. Search submission resets only `people_page`; changing category resets only private `cursor`. APIs receive only their supported fields. Unknown/duplicate hub URL fields or invalid view show an invalid-link state without mounting either list. Direct URL/history behavior uses React Router search parameters; existing safe `/activity` return whitelists retain directory queries on profile return.

Search is submitted by Search/Enter; drafts never trigger live requests. One-character draft displays a two-character hint, submission is rejected locally, and Clear omits `q` and resets people pagination. Submitting the same valid first-page search explicitly refetches. Existing AppLayout focus/scroll conventions are preserved; no per-keystroke URL/focus changes were introduced.

People cards reuse Avatar, public profile links, Button, MovieState, MoviePagination and semantic CSS. Identity link and follow control are siblings. `FollowButton` is shared with the existing public profile wrapper: the profile still owns its existing relationship query, while directory controls use only the listing relationship. No per-card relationship/count GETs. Pending mutations share existing viewer/target mutation keys; direct controls and feedback are disabled/confirmed using current policy.

People keys: `['me', viewer, 'people', normalizedQueryOrNull, page, 20]`, zero stale/GC duration, no retries, mount/focus revalidation, AbortSignals and no persistence. Confirmed follow/unfollow, profile username/avatar and admin relevant identity/eligibility changes cancel obsolete reads, evict inactive directory entries and reset active observers. Refresh covers empty pages and targets previously absent from searches. Authoritative 401/403/404 mutation failures refresh directory state; other failed writes preserve valid data. No optimistic `can_follow=true` is inferred from DELETE 204; listing revalidation supplies capabilities. Refresh failures do not turn confirmed writes into failures. Session transition cleanup and exact-session mutation guards prevent late old-account responses/feedback. Activity preference mutations do **not** invalidate people discovery or independent public reviews. No unrelated movie/library/recommendation invalidation is added.

### Actual automated evidence and limits

| Check | Result |
| --- | --- |
| New people backend | **47 passed, 380 assertions** on SQLite; included on both network engines |
| Activity filtering | **28 additional cases** in ActivityFeedTest; original 110 cases/assertions retained |
| Full Core SQLite | **1,040 passed, 2 opt-in Firebase skipped; 1,042 total, 10,674 assertions** |
| Full Core PostgreSQL 18.7 | **1,040 passed, 2 skipped; 1,042 total, 10,676 assertions** |
| Full Core MySQL 8.4.13 | **1,040 passed, 2 skipped; 1,042 total, 10,676 assertions** |
| Frontend | **462 passed / 28 files**, including 36 new hub/directory/filter/cache tests; existing 426 preserved |
| Lint / TypeScript / production build | Passed |
| Targeted PHP checks | Ten Pint targets pass; all eleven changed/new PHP files pass syntax. Bootstrap retains the same five pre-existing Pint categories as an independent HEAD copy |
| Whitespace | Working/new-file checks passed |

Network preflight verifies actual database/driver/version and disposable target before full PHPUnit; the new in-suite PDO driver/database assertions independently verify the execution target. Those two additional network database assertions explain assertion-total differences. Full suites include existing auth/review/moderation/collection/follow/recommendation/privacy regressions. Test transports are fakes, not live provider acceptance. No diagnostic clock override, skipped regression or weakened assertion was introduced.

Measured directory service budgets: nonempty sizes 1/20/50 **3 SQL** (fresh viewer/count/rows with relationship EXISTS); empty **2 SQL**. Authenticated serialized 50-row endpoint **4 SQL** in disposable session fixtures (deployment-specific session/authentication storage overhead is excluded), including middleware's fresh viewer read; no resource lazy loads. Directory makes **zero Catalog requests**. Filtered reviews/ratings on both audiences at 50 rows measure **4 domain SQL / 1 summary request**; collections **6 domain SQL / 3 bounded summary requests** for 150 distinct preview IDs. Empty filtered results send no HTTP. Provider batches are at most 50 IDs with no user/review data.

Disposable SQLite 3.53.4, PostgreSQL 18.7 and MySQL 8.4.13 EXPLAIN probes used **3,000 synthetic users and 3,000 mixed activities/100 actors**, with refreshed statistics on every involved table. Browse/search yielded the same 2,824/283 eligible totals. Directory result queries used primary-key descending/range scans and follow-pair lookup/subplans; absent-prefix count used a PostgreSQL sequential scan, SQLite primary-key scan and MySQL username index. Actor activity used the actor/order index; Following used actor/follow/source indexes with sorting on network engines and an activity scan on SQLite. The probe's repeated movie IDs yielded one batch per filtered page; distinct-ID maximum budgets are measured separately by project tests above. Bounded rows/statements do **not** guarantee bounded database work. These are synthetic functional/query-plan observations, not production benchmarks. No speculative index is added; large directories/deep offsets, prefix-selectivity/collations and sparse-category feed scans remain performance gates.

Commands from `backend`: process-only testing/memory SQLite/empty DB_URL and `php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit`; focused command adds `tests/Feature/PeopleDiscoveryTest.php tests/Feature/ActivityFeedTest.php`. Temporary network harness invocations were `& (Join-Path $env:TEMP 'vybe-social-hub-engine-verification.ps1') -Engine pgsql` / `-Engine mysql`, using verified `vybe_social_hub_test`, random loopback ports, tmpfs, in-memory generated credentials and the same full PHPUnit command (PostgreSQL adds `pdo_pgsql`). A temporary guarded SQLite TestCase ran the matching plans in memory. Task-created containers/scripts were removed afterward; both development containers/volumes and records are preserved. MySQL test image has binary logging off; MySQL 8.0/Linux CI, trigger deployment privileges, real provider/session checks and the expanded manual checklist remain open. Catalog source/configuration is unchanged; its previous 150-pass/3-SQLite-skip baseline was not rerun or newly claimed here.

Frontend commands: `npm test -- --reporter=dot`, `npm run lint`, `npx tsc -b --noEmit`, `npm run build`. No browser automation resumed and no responsive/keyboard/interactive acceptance is claimed. See the [expanded M4.7 audit/checklist](../development/m4.7-social-acceptance-audit.md#optional-social-hub-enhancement--expanded-acceptance-2026-11-28) for exact inventory, acceptance actions and final Git state. This optional enhancement does not mark M4.7 complete or authorize a commit/push/PR.

## Future M4 direction

| Phase | Direction; not an implemented contract |
| --- | --- |
| M4.2 remaining acceptance | Backend/frontend and developer-applied local migration are implemented, with developer-reported manual local acceptance. Agent browser/responsive evidence and team review/CI remain. |
| M4.3 public discovery | Minimal automatic discovery is implemented with developer-confirmed manual acceptance; agent browser geometry, representative index evaluation and team review remain pending. No search, trending or filters. |
| M4.4 follows | Backend/frontend and local migration are implemented under the approved public graph policy. Disposable SQLite/PostgreSQL/MySQL evidence is recorded above. Full engine CI, binary-logged deployment validation, manual cross-user/browser acceptance and team review remain pending. M4.4 is a local checkpoint within the combined M4.3–M4.7 social PR. |
| M4.5-M4.6 feed/privacy | Privacy, recording, authorized read backend and frontend controls/Following/public-profile activity are implemented. Local migration applied by developer and verified read-only. Subsequent profile-review work is documented above: frontend 421 tests and full Core 944 passed/2 skipped; developer-confirmed basic activity workflows are distinct from outstanding M4.7 manual/browser acceptance. No historical backfill. |
| M4.7 acceptance | Verify regression, privacy/security and responsive browser journeys incrementally; final integrated acceptance covers objectives 8 and 9. |

Remaining future decisions: integrated/manual acceptance, blocking and retention effects. Public-profile review pagination is implemented in its contract above. Frontend privacy/activity presentation is implemented and awaits visual acceptance. Activity cursor/DTO/read authorization are approved and implemented above. Qualifying creation, publication/republication and rating/review edit semantics are approved in the recording slice above. Collection/follow eligibility, graph exposure and the M4.6 foundation consent/revocation schema are already approved above. Existing movie-page review behavior remains unchanged.

No M4.1 schema/deployment change is required. Later additive migrations must preserve existing data and database compatibility, default private, and precede dependent Core/frontend releases. No cross-database relationships. Verify current Azure mapping before assigning IDs; historical #57 / S08-01 is not evidence of the current board state.

## Social notifications backend (2026-11-28)

### Ownership, storage and delivery

Core owns private recipient notifications, independently of Following Activity. Only `follow` is currently supported. `social_notifications` contains an integer ID, non-null recipient/actor user FKs, kind, original creation timestamp and nullable read timestamp; no identity copies or private payloads. See [schema](../database/schema.md#social-notifications). The approved policy is one lifetime record per `(actor_id, recipient_id, kind)`: first qualifying follow unread; idempotent follow no notification query/write; unfollow retains history; refollow preserves ID, timestamp and read state. No backfill, expiry, unfollow alert or external delivery. Future UI wording is historical: "started following you."

`FollowService::change` retains its sorted actor/target row locks, current permissions, savepoint-backed `firstOrCreate` and three-attempt transaction retry. Only `wasRecentlyCreated` edges invoke the notification writer. Notification `firstOrCreate` has an independent unique constraint and uses the same default connection/transaction. Unexpected errors propagate; notification failure rolls back the new edge. No Catalog/Firebase/mail/queue work occurs while locks are held.

### Authorization and actor eligibility

Recipients must be authenticated, verified, non-invitation-pending and active/restricted. Restricted members can read and change their own read state; initiating follows remains active-only. No client recipient ID or administrator bypass. `/me/access` retains role/status and adds boolean `can_read_notifications`, computed server-side without exposing invitation internals. Existing session revocation, CSRF and account middleware remain intact; capability is not authorization.

Actor projection reuses `PublicProfileResource`: exactly numeric Core `id`, current `username`, nullable safe `avatar_url`. Actors must be verified, non-pending active/restricted users within the existing public identity ID bound. Banned/deactivated/unverified/pending actors are hidden from history, boundary/count and read mutations. Restoration retains the original timestamp/read state. Authorized physical user deletion cascades records in either user role; deactivation retains them. No new deletion endpoint or private profile/content access.

### Exact API

All paths below start `/api/v1/me/notifications`; private no-store applies to success/errors. Static routes precede parameterized routes. Reads use `library-read` (shared 120/minute/member); PATCH uses `library-write` (shared 60/minute/member), session cookies and CSRF. Unsupported query/body fields/files, arrays and malformed identifiers return 422. IDs/boundaries are canonical decimal **strings**, range `1..9223372036854775807` (common signed 64-bit range); no signs, whitespace, zeroes, leading zeroes or exponents.

| Method/path | Input | Success |
| --- | --- | --- |
| GET `/` | Only `per_page` integer 1..50 (default 20), optional `before_id` string | Exact list envelope below |
| GET `/unread-count` | No query/body | `{"data":{"unread_count":1,"read_through_id":"145"}}` |
| PATCH `/{id}/read` | No query/body | 204; repeated reads preserve original timestamp |
| PATCH `/read-all` | Only JSON object `{"through_id":"145"}`, no query | 204; set-based update |

Synthetic list response:

```json
{"data":[{"id":"145","kind":"follow","actor":{"id":17,"username":"movie_fan","avatar_url":null},"created_at":"2026-11-28T10:00:00.000000Z","read_at":null}],"meta":{"per_page":20,"next_before_id":null,"read_through_id":"145"}}
```

Recipient ownership and actor eligibility precede SQL pagination. History orders ID descending and reads at most `per_page + 1`; `next_before_id` is the final returned ID only when another row exists. Actor identities are joined in one bounded query, never per-row queries. `read_through_id` is the highest visible ID at the boundary query, independent of the requested history page, or null for no visible records. New rows above it are excluded from that history response. The count/boundary are computed together in one aggregate statement, including read rows when finding the boundary. No total-history count is exposed.

Missing, hidden and non-owned notification IDs return the identical `404 {"message":"Not found."}`. Guests receive 401; ineligible recipients 403; CSRF 419; throttling 429 with Retry-After; unexpected failures sanitized 500/INTERNAL_ERROR. Notification exception handling is named-route-scoped and preserves unrelated endpoint behavior.

### Bulk boundary and concurrency semantics

Both read mutations lock the current recipient user via `AccountAccess::lock` inside a retried transaction. Follow creation already locks that same recipient before allocating/inserting a notification. Bulk updates currently eligible, caller-owned unread records with `id <= through_id`; it does not reset timestamps. A writer blocked on the recipient lock inserts only after release and receives a later ID. Arrivals committed after boundary observation also remain unread when above it. Refollow never reactivates an old ID, so cannot bypass this boundary.

This is an ID boundary, **not a frozen actor-eligibility snapshot**: eligibility predicates are evaluated by the read/update statements. A previously hidden actor restored before bulk execution can have an older eligible notification marked read if its ID is within the boundary. An actor still hidden at execution is untouched and may later restore as unread. History uses separate boundary/list statements and does not promise repeatable-read identities or eligibility across them. Individual availability is checked before the conditional update; subsequent concurrent eligibility changes cannot authorize an otherwise hidden update. No transaction is held across external I/O.

### Frontend handoff and extension limits

Frontend implementation remains pending: mount a viewer-keyed unread query only after the server capability succeeds; use existing Axios/AbortSignal/session cleanup, refresh on focus/reconnect, visible/online eligible-session polling around 30 seconds, on-demand recent history and the returned `through_id`. Keep private caches nonpersistent, cancel before account switching, and refresh notification lists/count after confirmed writes without treating refresh failure as write failure. Use the existing actor profile route, historical wording and separate read/navigation controls. No activity/movie/recommendation cache invalidation is needed from read-state operations. Navbar/history/responsive/manual acceptance is not verified by this backend stage.

Future Movie Night invitation/cancellation/finalization or moderation integrations require separate team-approved kinds, eligibility, source keys and deduplication design. The current actor/recipient/kind uniqueness cannot represent multiple distinct events. No generic payload/source platform, new channel, queue or teammate integration was introduced. The inspected live Movie Night branch at `7292040` explicitly uses pull-based invitations without notification delivery. Deployment requires the pending additive migration **before** enabling this writer; rollback removes notification history.

## Notification Center frontend (2026-11-28)

### Runtime evidence and compatibility

Developer-confirmed evidence supersedes the preceding backend checkpoint's pending migration status: `2026_11_28_000001_create_social_notifications_table.php` is Ran in batch 5 on local Core PostgreSQL (`127.0.0.1:55435`, `vybe_core`, existing vybe-core-postgres-dev container). Developer inspected the six columns, PK, pair/kind unique, history/unread indexes and cascading FKs; Laravel confirmed table/columns. Initial count zero is consistent with no historical backfill. This frontend stage did not repeat the migration, query/write live notification records or independently rerun the database inspection. Backup completion was not evidenced.

`frontend/src/features/notifications/` consumes only the existing credentialed Core client. The DTO preserves signed-64-bit notification IDs as decimal strings without numeric parsing. Incoming data is allowlist-projected and bounded; unsupported kinds, malformed identity/timestamps and invalid/repeated/out-of-order pagination are rejected. Public identity remains exactly id/username/avatar_url. CSRF precedes PATCH and the originating session is checked again before the write; only 204 confirms success. No backend contract or source changes.

### Navbar, recent disclosure and history

AppLayout adds one bell beside existing account controls and the Notifications page title. MovieNavigation remains unchanged. Access must have successfully resolved `can_read_notifications === true` for the current verified active/restricted session; missing/failed/false capability mounts no notification query subtree. The capability type is additive/optional for existing consumers, with missing values failing closed. Backend authorization remains authoritative.

The bell's accessible label retains the full unread count; its fixed-size trigger visually caps positive counts at 99+, hides zero badges and shows an unknown/error indicator instead of treating failure as zero. Opening the disclosure does not mark anything read. The nonmodal dialog-style panel is ordinary content, not an ARIA menu; it focuses its heading, supports ordinary Tab navigation, Escape with trigger-focus restoration, outside-pointer dismissal without stealing outside focus, and closes on focus leaving, navigation or account/access changes. Closed panels are unmounted. Actual DOM/screen-reader/browser acceptance remains pending.

Recent content fetches only while the panel is open, at per_page=5. Successful shared count refreshes revalidate a mounted recent list (without an additional polling timer); closed panels and full history do not background-poll content. Shared rows render the existing safe Avatar, escaped current username, historical "started following you." wording, localized event date/full timestamp title, read/unread label, public-profile link and separate read button. Navigation is never blocked by a failed read attempt. The current public-profile return allowlist remains unchanged; browser Back returns to notification history, while its explicit fallback may lead to Discover.

Lazy authenticated `/notifications` uses per_page=20 and optional canonical `before_id` in the URL. It supports direct links/refresh, older pages, browser history and a Newest notifications action. Invalid/duplicate/unsupported URL parameters do not mount a history request. Loading, empty, unavailable, network/retry and rate-limit states are explicit. Only follow notifications exist; no speculative tabs/kinds.

### Polling, read confirmation and private cache lifecycle

Only the eligible layout bell enables the unread timer: 30 seconds, no hidden-document/background polling, online query mode, focus/reconnect refetch. Independent recipient sessions discover new records through polling/focus, not WebSockets. No full-history timer. Authoritative 401/403 revokes cached notification capability, cancels/removes notification queries and requires successful server access re-establishment; 401 also clears the cached session. Late query/write callbacks check the originating session object. Existing account switch/logout private-query cancellation/removal is preserved.

Keys are `['me',viewer,'notifications','unread']` and `['me',viewer,'notifications','list',perPage,beforeId]`; viewer read-mutation and cooldown keys are separate private families. No placeholder previous-account data or private cache persistence. AbortSignal is passed to reads. A private shared Retry-After deadline prevents HTTP retries across count/list remounts and writes until the server deadline (seconds or HTTP-date; fallback 60 seconds); automatic focus/polling honors it. The cooldown is removed by existing session cleanup. The shared library throttles can also be consumed by other features; no independent quota is claimed.

Read operations use one viewer-scoped in-flight exclusion. No optimistic read timestamp, decrement or zeroing. Confirmed success is displayed before asynchronous authoritative refresh; refresh failure does not change a successful mutation into failure. Unavailable individual notifications trigger refresh. Read-state changes cancel/reset only the viewer's notification family, preserving unrelated movie/recommendation/library/collection/activity/review caches. Profile username/avatar writes refresh matching actor projections; admin identity/eligibility writes refresh relevant/all notification pages and counters, including empty pages where a restored actor was absent. In-flight reads are cancelled before projections reset. No fake incoming record is created in the follower's browser.

Bulk captures the current list response's `read_through_id` at the action, before CSRF; no later boundary is substituted. Missing/invalid or refreshing boundaries disable submission. New arrivals above that boundary remain authoritative server unread results. This is not a frozen actor snapshot: an older restored actor's notification can become eligible to mark read within the boundary. Future event/moderation integrations require separately approved kinds, source references and deduplication design.

## Unified notifications Phase 1: moderation

2026-11-29. This approved slice adds only `report_reviewed` to the existing `follow` inbox. No Movie Night notification producers, references, category or placeholder are implemented. Existing six-column migration remains unchanged; [new additive migration](../database/schema.md#report-reviewed-notification-extension) is pending in development. Batch 5 evidence remains historical developer evidence; no development migration or moderation/notification record write was performed by this stage.

### Persistence, creation and locking

`actor_id` becomes nullable and `report_id` is a nullable, correctly typed reports FK with cascade source cleanup. Existing actor/recipient cascading FKs, lifetime follower unique and recipient history/unread indexes are retained. New `(report_id,recipient_id,kind)` unique enforces one acknowledgement per report/recipient. Follow rows require actor/non-report; system rows require null actor/valid report. Centralized internal writers construct only these shapes. SQLite/PostgreSQL also enforce the shape CHECK; MySQL enforces kinds, FKs and uniqueness, but source-column shape is writer-enforced because CHECKs cannot reference cascading FK columns. No new trigger or generic payload is introduced.

`ModerationService::resolve` and `dismiss` discover the report's reporter, lock moderator/reporter users individually in sorted numeric ID order, then retain fresh `AccountAccess::lock(actor, true)` and moderator authorization. Resolve retains review-before-report locking; dismiss retains its report lock. Current reporter is rechecked after domain locks: a different non-null owner produces a safe conflict; a concurrently deleted reporter becomes null and receives no notification. Existing idempotent closed-state returns remain before the new writer. Only a genuine pending-to-closed transition invokes `recordReportReviewed` after its audit insert, in the same retried transaction/connection. Eligible verified non-pending active/restricted recipients receive one record; null/ineligible reporters do not. There is no later restoration backfill for skipped generation. Any unexpected notification persistence error rolls back review/report/audit changes.

Recipient serialization is acquired before any notification ID allocation, so existing observed-ID read-all semantics are preserved. The new lock prefix uses the same user order as follows; no recipient lock is added after holding review/report locks. No external/provider/Catalog calls occur inside these transactions. These guarantees cover normal domain writers, not arbitrary direct SQL or every unrelated application lock path.

### Visibility and exact API

The four existing endpoints, session/CSRF/account checks, throttles, private no-store and safe errors remain. Follow DTO remains exactly `{id,kind,actor:{id,username,avatar_url},created_at,read_at}`. Report-reviewed DTO is exactly:

```json
{"id":"145","kind":"report_reviewed","created_at":"2026-11-29T10:00:00.000000Z","read_at":null}
```

It has **no actor, report ID, moderator/resolver identity, resolution/dismissal outcome, reason, review content or administrative destination**. The report reference remains internal. System notifications render the exact text "Your submitted report has been reviewed." with a decorative shield and the shared separate read control. There is no member report-detail endpoint or new route; the row has no admin/profile/review link.

History, global count/boundary, individual read and bulk read use the same kind-specific predicates. Follow retains public actor eligibility. System requires current report ownership matching the session recipient and status resolved/dismissed; it does not join reported review visibility or moderator public eligibility. Hidden/deleted review content and an unavailable moderator do not remove a neutral acknowledgement. Source deletion cascades its notifications; ownership/status changes hide them consistently, and restoration reveals retained timestamp/read state. No administrator inbox bypass. Recipient eligibility remains verified/non-pending active or restricted.

GET history additionally accepts only optional `category=all|social|system`, default all. Apply category in SQL before descending-ID keyset pagination. `per_page`, `before_id`, next boundary and string-ID bounds remain unchanged. Unread-count accepts no category and remains global. The history `read_through_id` remains the global highest visible ID, independent of category/page; bulk PATCH still accepts only `{through_id:string}` and updates all currently eligible kinds within the observed boundary. UI explicitly labels global scope. As before, an older restored eligible source within that boundary can be marked read; eligibility is not a frozen snapshot.

### Frontend, compatibility and rollout

The DTO is discriminated `follow | report_reviewed`; system parsing explicitly projects only four fields. All/Social/System controls exist only on full history, reset before_id, preserve selected category on older/newest/back URLs and use independent viewer/category keys. The compact dropdown stays unfiltered. Existing bell placement/full-width shell, count poller, recent refresh, Retry-After, cancellation, account switching and confirmed-write/refetch-failure handling remain.

Unknown future kinds with valid common fields are not rendered as either supported type. The client keeps valid supported rows, preserves server pagination based on raw row IDs and displays an explicit newer-client/reload notice. An unsupported-only page is not described as an empty inbox. Malformed common fields or supported-kind DTOs still fail closed. This is forward-safe presentation, not implementation of another kind.

Rollout: quiesce moderation/notification writers, verify target/backup under operator policy, apply the new pending migration, deploy the compatible backend and frontend together, then resume actions and require old tabs to reload. Old strict clients do not automatically support report-reviewed rows; deploying the new frontend before the backend also makes category requests incompatible. Schema alone is additive for older follow writers, but current readers/producers require it. No rollout is performed by this task. Rollback requires quiescent writers and refuses any system/invalid-source history before DDL; once system history exists use forward recovery, not record deletion or fabricated actors. MySQL drops the report FK before its supporting unique index. Existing migration rollback tests follow reverse dependency order instead of weakening constraints or changing historical migrations.

Movie Night integration remains a separate post-prerequisite/team-approved phase. Current actor/recipient/kind plus report-specific reference is not a substitute for event-specific invitation/winner/cancellation identities or a reviewed cross-domain fan-out lock protocol.


## M5 Movie Night notifications ? backend stage (2026-12-02)

Approved backend integration reuses the four private notification endpoints and existing System category. Frontend rendering is a separate, unimplemented stage; do not deploy/enable these producers against an older schema or claim frontend/manual acceptance.

Events: `movie_night_invitation` goes to the invited user after creation; genuine accepted/declined RSVP transitions emit `movie_night_invitation_accepted` / `movie_night_invitation_declined` to the host; finalization emits `movie_night_winner_selected` to accepted invitees; cancellation and changed UTC starts_at emit `movie_night_cancelled` / `movie_night_rescheduled` to pending/accepted invitees. Exclude the acting host, declined fan-out recipients and currently ineligible recipients. Restricted verified/non-pending members retain notification read eligibility. Identical RSVP, metadata/timezone-only edits, unchanged instants, rejected/repeated terminal actions and failed mutations do not notify. Genuine RSVP toggles and repeated real reschedules are separate events. There is no historical backfill.

MovieNightNotificationService discovers potential recipients BEFORE the source transaction to avoid pinning MySQL's repeatable-read snapshot. Inside the existing three-attempt transaction it locks the complete actor/recipient user set individually in ascending ID order BEFORE AccountAccess::lock, then retains actor authorization -> parent event -> child/domain locking. Locked current invitation reads recompute recipients; a missing prelocked recipient produces 409 and rolls back the mutation, never a late user lock or omitted delivery. Follow producers already lock their actor/recipient pair in ascending order; report producers already prelock moderator/reporter in ascending order before AccountAccess; individual/bulk reads take only the recipient user lock. No changes to those producer protocols, no network I/O, queue or new poller. The 200-invitation limit bounds fan-out. Ordinary bulk insert failures roll back source changes and all deliveries. Transient DB retries remain bounded; arbitrary external SQL/lock paths are not covered.

Each qualifying transition advances movie_nights.notification_sequence under the parent lock; source and notifications share its transaction. Internal sequence updates do not alter event updated_at for invitations/RSVP. Nullable event/invitation/sequence references plus unique (movie_night_id,movie_night_event_sequence,recipient_id,kind) distinguish events and repeated transitions. All Movie Night rows have null actor_id/report_id, preserving the existing lifetime follow unique and report unique. Explicit writer guards enforce shape/actor/transition on every engine; SQL readers also enforce live source/event/invitation membership and ownership before pagination/count/read. Winner rows require finalized state and current accepted membership; pending/declined members retain only minimal projections. Historical RSVP rows do not require the current RSVP to equal the old transition kind. No location, meeting URL, votes, winner ID, invitation/source ID, moderator, actor profile or arbitrary payload is serialized.

Movie Night DTO: {id:string,kind,created_at,read_at,movie_night:{id:number,title,starts_at,timezone,status,can_view_details:boolean}}. Event data is current authorized data, not a copied historical snapshot. Existing follow/report DTOs are unchanged. System includes report_reviewed and all six Movie Night kinds; Social remains follow. Global count/read-all/captured-ID boundary semantics, throttling, sessions/CSRF, no-store and sanitized errors remain unchanged. Existing clients retain their unsupported-kind reload notice until the separately approved frontend stage.

Migration order: existing 2026_11_23 Movie Night foundation -> existing 2026_11_28 notification table -> existing 2026_11_29 report-source extension -> new 2026_12_02 Movie Night notification extension. The 2026_11_26 follows and 2026_11_27 activity migrations retain their chronological positions. No historical migration is edited. SQLite rebuild preserves old rows/IDs/timestamps/read state/indexes and AUTOINCREMENT high-water. PostgreSQL/SQLite enforce source CHECKs; MySQL enforces supported kinds, FKs and uniqueness, with source shape enforced by internal writers/read predicates because cascading FK columns cannot participate in MySQL CHECKs. No new trigger. Derived event/invitation notifications cascade on actual source deletion, without adding deletion operations or changing existing restrictive Movie Night FKs. Downgrade refuses event notification history before DDL; use forward recovery once such history exists.

Deployment requires verified Movie Night foundation and notification dependencies, target/backup review, quiescent writers and schema-first coordinated backend/frontend deployment with old-tab reload. This stage executes NO development migration. Review hidden/restored notifications remain a separate outstanding M7 task. Verification and exact inventory: [backend-stage report](../development/m5-movie-night-notifications-backend.md).


### M5 Movie Night notification frontend handoff (2026-12-02)

This supersedes the backend checkpoint's frontend-pending status for implementation only. The SPA now validates all six exact kinds and the explicit movie_night projection (positive JS-safe numeric event id, nonempty title, timestamp, timezone, known event status and boolean can_view_details); notification IDs remain signed-64-bit decimal strings. It discards extra fields instead of retaining invitation IDs, actor identity, location/meeting URL/vote/winner data or arbitrary destinations. Known kinds with malformed/missing projections fail closed through the existing recoverable list error. Unrecognized future kinds retain the existing reload notice/cursor behavior.

All six domain kinds are System, follow remains Social, report_reviewed stays neutral. Messages use the current supplied title as escaped text. can_view_details=true links to /movie-nights/:id; false links to /movie-nights?view=invitations. No access is inferred from kind, RSVP or event status. Same-tab activation checks the original session and current notification capability, then reuses purgeNight for that viewer/event plus mixed list/inbox caches before navigation. Existing generation guards reject late reads ignoring AbortSignal; other viewers/events are untouched. The existing lifecycle purge also clears stale event mutation/confirmation state. Modified/new-tab links use only the validated fixed route and start with a fresh destination app/cache.

Read operations keep their exact existing endpoints, CSRF, server-confirmed 204 feedback, global count/read-all boundary, category isolation, dropdown and paging. The bell/read hooks and poller are unchanged: no second polling mechanism. Focused notifications 97 passed, full frontend 963 passed, lint/TypeScript/build/whitespace passed. This is automated adapter/static-render/query-helper evidence, not live browser, provider or end-to-end delivery acceptance. No development migration was applied and no backend source was edited. See [frontend verification and manual acceptance](../development/m5-movie-night-notifications-frontend.md).

**Final release evidence (2026-12-02):** local runtime migration evidence and developer-confirmed notification/read/filter/isolation/navigation/responsive/keyboard acceptance are recorded separately from automated execution in the [final release handoff](../development/m4.7-social-acceptance-audit.md#final-release-preparation-and-developer-acceptance-2026-12-02). Earlier backend/frontend checkpoints retain their historical scope. Report-reviewed manual acceptance, CI and production/other-environment deployment remain unverified; no contract or authorization relaxation is introduced by release preparation.

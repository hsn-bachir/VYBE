# M8.1 and M8.2 stabilization

The approved follow-up migrates session, cache and coordination storage. [M8.2.1 Redis integration and measurements](m8-redis.md)

December 4, 2026 · `fix/m8-integration-performance`

The branch started clean at `6baa33ea070692db54e203d6c5d9c81fc1bb2d9d`, identical to fetched `origin/dev`. This incorporates the administration safeguards (#38), public profiles and sharing (#41), Movie Night (#42), Social Hub and notifications (#43), and external integrations (#44). GitHub Actions run 79 succeeded for that exact push. The worktree changes have local verification and await code review and fresh CI. [Baseline CI](https://github.com/hsn-bachir/VYBE/actions/runs/47079590092)

## Integration corrections

| Confirmed finding | Correction and evidence |
| --- | --- |
| Windows startup omitted Reverb and the two dedicated workers | The launcher reads effective Laravel/Vite configuration, checks local database readiness, origin consistency and available ports, and reports optional integration readiness. It starts the two APIs and Vite, then the enabled Reverb listener, broadcasts worker and sentiment worker. Disposable smoke checks covered HTTP/listener readiness, an occupied port, an unavailable local database, a duplicate launch and shutdown of all six owned processes with `-Stop`. |
| Recommended setup still mixed MySQL and legacy identity defaults | Both Laravel templates now target the local PostgreSQL Compose ports. Core/SPA templates select Firebase, with coordinated legacy/MySQL compatibility documented. The Core template includes Geoapify and the central guide covers every provider, queues, local shutdown and production supervision. |
| Public sentiment returned category totals for one or two analyzed reviews | Core returns `counts: null` below three analyzed visible reviews. Safe coverage totals remain. A grouped left join calculates categories and coverage in one SQL statement, avoiding different snapshots during review changes. The UI handles null counts and retains the threshold when talking to older Core. Regression tests cover zero, one, two and three analyses, uncertainty, hidden/deleted reviews, and existing consent/fingerprinting. |
| Reconnect skipped history when an initially empty room had no cursor | The client rechecks room access, refreshes the latest history page without a cursor, and uses the existing bounded after-ID pages otherwise. It ignores late results after access is lost. Mounted tests exercise empty-history recovery, multi-page deduplication and revocation cleanup. |
| PostgreSQL discussion concurrency fixture used a Unix-only stdin device | Child processes receive a closed stdin pipe on both Windows and Unix. PostgreSQL workers still use independent connections and test barriers. |

Discussion REST already supports create/join, history, send, leave and dedicated moderation writes. Core persists messages before dispatch and authorizes private presence with current account and membership state. The broadcasts queue, delivery gate, durable revocation fences and retry command already exist. Echo reconnect and REST reconciliation already deduplicate by ID/nonce, and owner-keyed state is cleared on access loss. No backend capability needed replacement. [Discussion contract](../api/discussion-rooms.md)

Core provides three moderation mutations for message hide/restore, membership mute/ban/restore and room close/reopen. The React room displays consequences of moderation, and the current moderation screens expose review/report workflows. They have no controls for those three discussion mutations. The smallest follow-up is an authorized discussion section in the existing moderation workspace with room/message/member selection, reason confirmation, existing endpoint calls and safe history labels. It needs an agreed discovery workflow and a decision on whether chat reporting is in scope. Moderation of already loaded messages while disconnected also needs manual verification. The current after-ID recovery is designed for new rows and does not by itself replay older hide/restore events.

## Dependency security

Ran Composer's locked audit in both Laravel apps and npm audit on the frontend before and after updates. Audit findings depend on the upstream feeds at run time.

| Lockfile | Before | After |
| --- | --- | --- |
| Core Composer | 21 Laravel/Symfony advisories | 0 reported |
| Catalog Composer | 29 Laravel/Symfony advisories | 0 reported |
| Frontend npm | 12 affected entries including transitive chains (1 critical, 10 high, 1 moderate) | 0 reported after a clean npm install |

Each Composer baseline included 14 medium and two low Laravel advisories. Core had five Symfony advisories with unspecified severity in the feed. Catalog had two medium, one low and ten unspecified Symfony advisories. Core uses signed verification URLs, validation and outbound mail, so those update families matter to supported workflows. Other advisories affect conditional framework features or deployment settings. Catalog shares framework packages and exposes trusted internal APIs. Updated Laravel 13.38.0 → 13.45.0 and affected Symfony components within major 8. Frontend updated Axios 1.19.0 → 1.22.0, React Router 7.18.2 → 7.18.7, and targeted redirect/WebSocket dependencies. Scoped gRPC 1.13.6 and ws 8.23.1 overrides correct the existing Firebase and Echo/Socket.IO transitive lock entries. VYBE uses Firebase Auth and Echo's Reverb/Pusher connector. Firestore and Socket.IO remain indirect exposure. All updates stayed within existing majors.

## Performance evidence

Windows, PHP 8.5.11, in-memory SQLite, array session/cache, local request-kernel or service-level samples and deterministic HTTP fakes. For You used 24,000 seeded activity rows across ratings, Watchlist, watched and collection memberships, a 200-movie fake Catalog pool, and 30 alternating matched samples per implementation/cache state. Baseline logic came from the fetched commit and ran with the same updated dependencies. The host was running test suites concurrently. Timings are comparative fixture data, not hosted latency, isolated CPU statistics or live provider measurements.

| For You service | Median / p95 ms before | Median / p95 ms after | SQL statements before → after | SQL median ms before → after | Fake Catalog calls |
| --- | ---: | ---: | ---: | ---: | ---: |
| Cold result cache | 2,000.42 / 2,808.97 | 1,247.56 / 2,021.01 | 8 → 5 | 26.89 → 15.19 | 2 → 2 |
| Warm result cache | 1,410.80 / 2,004.44 | 682.63 / 1,242.18 | 8 → 5 | 27.19 → 14.99 | 0 → 0 |

The ranked response and 4,469-byte payload were identical in all pairs. The original recheck rebuilt preferences from four complete activity reads after ranking. The replacement filters only candidate IDs in one owner-scoped SQL union against the existing four sources, after the potentially slow upstream work. Weather uses the same bounded exclusion check. Initial For You still reads complete activity to calculate its existing cache revision and initial exclusion list. Its top-50 computation now keeps at most 50 entries per discrete weight tier and preserves weight/ID ordering. Catalog request budgets, eligibility and cache invalidation stay in place. A regression test saves a movie during the Catalog fetch and confirms exclusion while preserving another account's unrelated candidate. No index or migration was added.

Representative successful Core request-kernel samples are below. Each group used 15 requests (large library fixture) or 20 (small social/provider fixtures). SQL time is cumulative query time per request, reported as the median. Fake request counts describe calls out of Core. The HTTP fakes do not measure real Catalog/TMDB/provider durations.

| Workflow | Median / p95 ms | SQL count / median ms | Catalog / other fake HTTP | Bytes |
| --- | ---: | ---: | ---: | ---: |
| Popular | 3.94 / 63.91 | 0 / 0 | 1 / 0 | 232 |
| Advanced Discover | 6.31 / 17.55 | 0 / 0 | 1 / 0 | 232 |
| Movie search | 4.91 / 9.26 | 0 / 0 | 1 / 0 | 232 |
| Movie details | 4.67 / 5.85 | 0 / 0 | 1 / 0 | 298 |
| Rating histogram | 3.32 / 17.11 | 1 / 0.13 | 0 / 0 | 108 |
| Reviews | 5.34 / 30.56 | 3 / 0.29 | 0 / 0 | 299 |
| Suppressed sentiment | 3.09 / 4.59 | 1 / 0.18 | 0 / 0 | 63 |
| Public profile | 3.70 / 4.11 warm | 1 / 0.15 | 0 / 0 | 63 |
| Public collections | 10.81 / 16.60 warm | 8 / 1.55 | 0 / 0 | 265 |
| Legacy login | 8.44 / 10.00 | 1 / 0.17 | 0 / 0 | 148 |
| Current session / access projection | 3.55 / 8.74 and 3.88 / 12.58 | 1 each / 0.14–0.15 | 0 / 0 | 149 / 81 |
| Watchlist / watched | 33.82 / 37.51 and 37.65 / 44.06 | 3 each / 0.87–0.88 | 1 / 0 | 5,010 / 5,873 |
| Private collections | 26.21 / 34.60 | 4 / 13.12 | 1 / 0 | 755 |
| Social activity | 7.00 / 8.74 warm | 4 / 0.86 | 0 / 0 | 82 |
| Notifications | 5.68 / 8.87 warm | 3 / 0.52 | 0 / 0 | 79 |
| Movie Nights listing | 5.54 / 19.85 | 2 / 0.25 | 0 / 0 | 77 |
| Weather | 9.42 / 14.90 cold, 8.97 / 14.58 warm | 2 / 0.40–0.45 | 1 / 2 cold, 1 / 0 warm | 465 |
| Cinemas | 7.52 / 11.00 cold, 5.90 / 7.38 warm | 1 / 0.14–0.15 | 0 / 2 cold, 0 / 0 warm | 318 |
| Discussion room / history | 6.65 / 8.19 and 7.72 / 10.63 | 3 / 0.38, 4 / 0.54 | 0 / 0 | 318 / 76 |
| Admin overview | 5.14 / 10.77 | 3 / 0.49 | 0 / 0 | 254 |
| Admin movie insights | 51.45 / 54.46 | 3 / 23.85 | 1 / 0 | 2,719 |
| Admin genre insights | 13.84 / 23.55 | 2 / 6.51 | 1 / 0 | 271 |
| Admin user list / report queue | 6.56 / 12.85 and 5.68 / 7.59 | 3 / 0.27, 2 / 0.24 | 0 / 0 | 627 / 77 |
| Admin local movie list | 8.06 / 12.42 | 1 / 0.15 | 1 / 0 | 400 |

These fixtures include empty/small queues and pages, plus a large library for the query-shape comparison. Local list tests already verify bounded pagination, cache-only management reads and batched metadata. Representative admin aggregates still take measurable SQL time on larger histories. PostgreSQL notification tests inspect indexed source/recipient lookups. There is no measured justification for changing schema or adding cache infrastructure during this pass.

### Frontend and infrastructure

TanStack Query keys share concurrent auth/access queries and scope private reads to the current account. Movie detail metadata loads before extras, with lazily mounted reviews and tone below the viewport. History waits for authorized room join. The browser's unread notification polling already runs in the foreground only, at 30 seconds or later with rate-limit backoff. Poster/backdrop variants and lazy route chunks are already in place. The production preview's entry chunk was 437.43 kB uncompressed and 144.18 kB gzip. Late auth consumers could refetch an expired session query in the fixture, so review freshness and account-switch behavior together before adjusting stale times.

Playwright checked suppressed and visible Community Tone, discussion history and REST fallback, Home, Discover with filters open and closed, and title search at 390/768/1024/1440 px. The checks found no horizontal overflow. A 35 ms response delay was applied to the fixtures. Each row has four observations, which gives a range and no reliable p95.

| Workflow | Dev requests and meaningful content | Production preview requests and meaningful content |
| --- | --- | --- |
| Detail, including deferred sections | 6–7 requests, title in 957–1,397 ms | 6–7 requests, title in 995–1,090 ms |
| Discussion entry | 7 requests, empty history in 1,233–1,418 ms | 6 requests, empty history in 1,046–1,075 ms |
| Home | — | 3 requests, first popular card in 296–322 ms |
| Advanced Discover | — | 2 requests, first result in 294–339 ms |
| Movie title search | — | 2 requests, first result in 274–312 ms |

The duplicate discussion CSRF bootstrap appeared in the development fixture. Production issued one bootstrap per entry. The Home trace issued one session request and independent Popular and Upcoming requests. Discover and search each issued one session request and one result request. Keep the existing authorization and query ordering until real authenticated navigation, large payloads and deployment waterfalls are measured.

Core's database-backed sessions add session lookup and write queries. Its cache adds rate-limiter queries. A separate fixture sent 20 first-party guest ratings requests per configuration through the Core kernel, alternating stores on the disposable local PostgreSQL 18 database. Each request used a new session and rate-limit key. Timing starts after Laravel bootstrap and PDO connection. Other local tests were running concurrently. Every response was 111 bytes.

| Session / cache store | Kernel median / p95 ms | SQL statements / median cumulative ms |
| --- | ---: | ---: |
| Array / array | 9.57 / 11.18 | 1 / 5.10 |
| Database / array | 49.79 / 100.14 | 4 / 45.22 |
| Array / database | 35.90 / 97.21 | 9 / 27.94 |
| Database / database | 110.83 / 138.39 | 12 / 102.06 |

The database-backed stores account for additional round trips in this fixture. Catalog database cache also coordinates locks and cooldowns across processes. Prior hosted observations of about 124–156 ms are historical. Measure connection spans, warmed session traffic and cache hit rates in an approved isolated environment before changing either store. Preserve shared atomicity, session revocation, rate limits and private cache isolation.

## Verification and branch status

Automated verification used disposable local databases and fake providers. Fresh CI on the worktree remains pending. The branch is still based on fetched `origin/dev`, with 28 modified tracked files and two new files. Existing developer environment files stayed in place. The API change is the nullable public sentiment `counts` field. Deployment has no new migration dependency. Live Firebase, SMTP, Azure, Open-Meteo, Geoapify, TMDB and authenticated two-user WebSocket acceptance remain M8.3 checks.

Run `.\start.ps1 -CheckOnly`, `.\start.ps1 -NoBrowser`, and `.\start.ps1 -Stop` from the repository root. The initial install/migrate commands, exact environment variables, separate production process and test requirements are in the [Windows setup guide](setup.md).

A separate smoke run seeded the disposable Catalog cache, used Core's public Popular route over the actual local Core-to-Catalog HTTP connection, and returned the seeded movie. Direct Catalog access without the internal service token returned HTTP 403. TMDB was disabled for this smoke run.

| Check | Local result |
| --- | --- |
| Full Core, SQLite | 1,489 passed, 79 skipped, 15,526 assertions |
| Full Core, PostgreSQL 18 | 1,566 passed, 2 skipped, 16,421 assertions, including PostgreSQL concurrency cases |
| Full Core, MySQL 8.0.46 | 1,512 passed, 56 skipped, 15,817 assertions |
| PostgreSQL discussion concurrency and broadcasting after the Windows fixture fix | 15 passed, 117 assertions |
| MySQL focused discussion, For You and sentiment | 36 passed, 308 assertions |
| Full Catalog, SQLite / PostgreSQL / MySQL | 150 passed and 3 skipped / 153 passed / 153 passed |
| Frontend test, Oxlint, TypeScript and production build | 1,017 tests passed across 49 files. Lint, type check and build passed. |
| Formatting and platform | Pint passed for touched PHP files. Both lockfiles passed Composer platform checks on PHP 8.5.11. PowerShell parse and Git whitespace checks passed. |

The first full Core run at the Windows PHP default of 128 MB exhausted memory. The first 512 MB PostgreSQL run reported two errors from a Unix-only input device in the test harness. The focused and full PostgreSQL repeats passed after switching to closed stdin pipes. The final full MySQL run used a disposable tmpfs data directory with binary logging disabled and transaction-log flush at one-second intervals. The focused Core and full Catalog MySQL checks also passed on the volume-backed container with binary logging enabled.

## Changed files

- Startup and environment — `start.ps1`, `scripts/local-runtime.php`, `backend/.env.example`, `frontend/.env.example`, `services/movie-catalog/.env.example`.
- Recommendation and weather — `backend/app/Services/Recommendations/PreferenceService.php`, `RecommendationService.php`, `WeatherSuggestionService.php`, `backend/tests/Feature/RecommendationsTest.php`.
- Sentiment — `backend/app/Http/Controllers/Api/V1/ReviewSentimentController.php`, `backend/tests/Feature/ReviewSentimentTest.php`, `frontend/src/features/reviews/components/CommunityToneSection.tsx`, `frontend/src/features/reviews/tests/CommunityTone.test.tsx`, `docs/api/review-sentiment.md`.
- Discussion — `frontend/src/features/discussions/hooks/useDiscussionRoom.ts`, `frontend/src/features/discussions/tests/DiscussionRooms.mounted.test.tsx`, `backend/tests/Feature/DiscussionRoomsPostgresConcurrencyTest.php`, `docs/api/discussion-rooms.md`.
- Dependencies — `backend/composer.lock`, `services/movie-catalog/composer.lock`, `frontend/package.json`, `frontend/package-lock.json`.
- Project guides — `README.md`, `PROJECT_ROADMAP.md`, `setup.md`, `teammate-onboarding.md`, `docs/architecture/system-overview.md`, `docs/development/setup.md`, `docs/development/teammate-onboarding.md`, and this report.

## M8.3 acceptance sequence

1. Prepare dedicated local databases and test identities. Run the setup and preflight, verify the Core/Catalog boundary, catalog caching, provider credentials and queue separation.
2. In two browser profiles, verify Firebase login/Google/GitHub, email verification/reset, SMTP invitations, cookies/CSRF, role changes, logout and cross-account revocation. Walk through Watchlist, Favorites, public/private lists, follow/privacy, notifications and Movie Nights.
3. Exercise Open-Meteo, Geoapify fallback/map, Azure opt-in and suppression across a review edit/hide, and a real TMDB metadata refresh with one controlled request budget. Validate future release .ics in a calendar client.
4. Use two real local WebSocket clients for join/presence, sending and nonce retry, first-message recovery, later catch-up, live hide/restore, disconnected moderation, mute/ban, room close/reopen, deactivation and logout. Stop and restart Reverb and the broadcasts worker to verify the durable fence, dead-letter/failed delivery reconciliation and private-state cleanup.
5. Repeat key flows at 390/768/1024/1440 px with keyboard and reduced motion. Capture cold/warm browser waterfalls, Core/DB/Catalog/provider spans and current bundle/asset transfer sizes with enough samples for p95. Record a clean-clone launch and deployment rehearsal before review.

Decisions still open are instructor acceptance of .ics export as Calendar integration, inspect/refresh as local movie data management, and self-hosted Reverb as the realtime integration. The genre ranking is a bounded top-50 watched-movie cohort with explicit coverage, so it should be presented as cohort analytics. Agree on the small discussion moderator UI and retention/reporting scope before expanding it. A hosted performance baseline, production changes and release promotion require separate authorization.

# M9.1 hosted performance and functional acceptance

- **Date** 2026-12-05
- **Branch** `fix/m9-1-performance-optimization` at base `b3daf1c`
- **Coverage** University objectives 1–11 and the M9.1 feature-freeze checks

See [M9.1.1 continuation](m9-1-1-performance-acceptance.md) for the secure role workflow, further warm-path measurements and the database versus Redis discussion comparison.

## Environment and recovery

- The Windows launcher started Core, Catalog, Vite, Reverb, the database broadcasts worker and the database sentiment worker. Both Laravel services ran PHP 8.5.11 with CLI OPcache and persisted their data in distinct Neon PostgreSQL 18.7 databases. Laravel used local Docker Redis for Core cache/session/coordination and Catalog cache/coordination. Firebase mode was enabled in Core and Vite.
- Core resolved to `vybe_core` and Catalog to `vybe_movies`, with distinct endpoint fingerprints and TLS required. Both had zero pending migrations before the demonstration writes. The pre-write inventory had two Core users, one administrator, zero ratings and Movie Nights, and 247 Catalog movies.
- Before creating accounts, `pg_dump -Fc` succeeded on both direct connections. `pg_restore --list` read 308 Core and 44 Catalog archive entries. Archives, hashes and raw timing evidence are in the operator’s private `%LOCALAPPDATA%\VYBE\m9.1` directory. Archive validation covered the table of contents. A full restore drill remains open.
- Six dedicated Firebase password identities were provisioned and verified through Firebase Admin, then registered through Core’s real Firebase ID-token and Laravel session flow. Existing users were excluded from all test writes. The current role verification and operator action for the two intended privileged accounts are recorded below.

## Hosted PostgreSQL

All timings are milliseconds. Each endpoint was warmed before measurement. Connection timing covers TCP, TLS and authentication. `SELECT 1` on a reused PDO connection used the driver’s default named statements. For each workload, p95 uses the nearest rank.

| Service / connection | Open median / p95 (n=10) | First SQL median / p95 (n=10) | Reused SQL median / p95 (n=12) | Begin/read/rollback median / p95 (n=12) |
| --- | ---: | ---: | ---: | ---: |
| Core direct | 522 / 1,863 | 204 / 633 | 191 / 1,189 | 319 / 972 |
| Core pooled | 523 / 1,912 | 213 / 357 | 192 / 667 | 320 / 1,587 |
| Catalog direct | 589 / 1,537 | 202 / 305 | 196 / 817 | 325 / 1,406 |
| Catalog pooled | 503 / 625 | 194 / 238 | 191 / 1,233 | 319 / 1,083 |

Read-only `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` results, eight samples per query:

| Query | Client median / p95 | Server execution median / p95 | Plan observation |
| --- | ---: | ---: | --- |
| Core user lookup | 201 / 204 | 0.06 / 0.10 | Index scan, four shared hits |
| Core rating/user join | 208 / 210 | 0.11 / 0.15 | Bounded aggregation |
| Core user aggregates | 196 / 328 | 0.06 / 0.06 | Aggregate over the small hosted table |
| Catalog ID batch | 201 / 223 | 0.06 / 0.09 | Bitmap heap scan, six shared hits |
| Catalog release-year aggregate | 204 / 209 | 0.22 / 0.32 | Bounded aggregation |

The initial direct probes observed four Core connections and one Catalog connection against a reported maximum of 901. These samples point to network and connection costs for the tested workload. Cold compute wake-up, saturation and production-sized data were outside the measured conditions. Both services retained their existing direct connections. Keep direct endpoints for migrations and recovery. [Neon connection pooling](https://neon.com/docs/connect/connection-pooling)

## Targeted changes

1. **Core and Catalog PostgreSQL driver.** Laravel ordinarily creates a fresh PDO statement per query. Sending the query and bound parameters in one call removes the separate named-prepare/deallocation exchanges. On a reused Catalog connection, alternating the same parameterized indexed read produced a median of approximately 198 ms with named statements and 67 ms with unnamed parameterized execution, 10 samples per mode. The PostgreSQL option applies by default, and `DB_PGSQL_USE_NAMED_PREPARES=true` is the fallback. [PDO PostgreSQL driver options](https://www.php.net/manual/en/class.pdo-pgsql.php)
2. **Core recommendation activity.** One owner-scoped `UNION ALL` reads ratings, watchlist, watched movies and collections from one snapshot. The existing input order, revision hash, candidate recheck and scorer remain in use. Hosted For You issued seven SQL statements before and four after, including two account queries and the authoritative final exclusion query. The ordered IDs in all six main sections matched across the observed warm and cold runs. The regression test asserts one activity statement and the original hash.
3. **Open-Meteo.** Core returned 503 while direct TLS measurements took 2.50 seconds for geocoding and 3.66 seconds for a forecast. The shared client now allows four seconds to connect and six seconds for the entire request. Live city search and current weather both returned 200 after the change. Warm weather returned without an upstream weather request.
4. **Browser voice upload.** During contention the authenticated browser timed out on its dedicated CSRF cookie refresh before starting the upload. Dictation now reuses an available CSRF cookie. It still refreshes a missing token and refreshes and retries once after a Laravel 419. Abort and active-account checks cover both the initial upload and retry. Mounted tests exercise current, absent and stale cookies.

The patch changes two database configuration files, two environment examples, the Core preference service and test, the Open-Meteo client, and the React dictation hook and test. It introduces no schema changes or provider credentials. Core/Catalog ownership, bound parameters, request-scoped authorization, transaction locks, and queue backends remain in use.

## Measurement method and application observations

- The HTTP probe ran Laravel kernels behind loopback-only PHP listeners on separate ports and used the effective hosted configuration. It recorded status, response bytes, wall and handler time, Laravel query counts/times, cache events and sanctioned HTTP client timings. The browser used the normal launcher with actual Vite, Core, Catalog and Reverb. HTTP timings exclude browser rendering. Browser resource timings include contention and network scheduling.
- A cold application cache sample had an observed miss in the named cache path. Persistent Catalog metadata was retained and could serve cold Redis keys. A warmed request required a successful response and the same account/cache conditions. Raw evidence separates out initial samples, provider timeouts and samples collected during suite or data-preparation activity. Small sample p95 values represent the slowest sampled observation.
- Reuse the demonstration user from the private handover for a paired run. Use a new authenticated Laravel session, repeat the same route and request fields, prime the route once, and alternate the two local configurations. The preference baseline comes from `git show b3daf1c:backend/app/Services/Recommendations/PreferenceService.php` in the transient benchmark listener. Use `DB_PGSQL_USE_NAMED_PREPARES=true` for the PDO control, recording Core and Catalog separately. For cold application behavior use a new isolated key prefix or wait for the specific key TTL. Redis databases were left intact.
- Warm popular and search required zero Core SQL statements and one loopback Catalog request. Uncached TMDB detail requests hydrated real metadata for the demo titles. Saving a movie through library workflows requires Catalog to know the TMDB ID. Opening Details first made those titles available; intermittent contention also caused some three-second summary request timeouts.
- Redis showed separate expiring keys for Core cache, sessions and coordination and Catalog cache. The observed instance had zero evictions. Global hit/miss counters include earlier workloads and are unsuitable for per-endpoint rates. Per-request Laravel instrumentation provides the hit/miss counts used in the comparison. Focused tests exercised real Redis session renewal/revocation, coordination and provider cooldowns.
- Protected requests such as `/auth/me` and `/me/access` each issued two user SQL reads. The second read participates in account revocation and fresh-access checks. Further reduction requires verifying those guarantees for each guard and runtime lifecycle. Library watchlist and watched reads used four SQL statements each. Owner collections used five, and the public feed used four with batched Catalog enrichment.

### Matched warm comparisons

| Workload | Samples per variant | Before min / median / p95 | After min / median / p95 | SQL before → after |
| --- | ---: | ---: | ---: | ---: |
| Authenticated session profile, named → unnamed PDO | 6 | 1,457 / 1,537 / 3,515 ms | 1,094 / 1,431 / 3,098 ms | 2 → 2 Core |
| Cached Interstellar Details, named → unnamed PDO | 6 | 1,674 / 1,749 / 3,915 ms | 1,364 / 1,467 / 2,763 ms | 0 → 0 Core, one Catalog call |
| For You endpoint, four activity reads → one | 6 | 1,625 / 2,115 / 5,404 ms | 1,485 / 2,155 / 7,732 ms | 7 → 4 Core |
| For You activity stage, same reused Neon connection | 8 | 531 / 860 / 1,138 ms | 125 / 206 / 768 ms | 4 → 1 |

The p95 is also the maximum for these sample counts. The endpoint comparison alternated the baseline and updated modes against the same hosted data. The activity-stage run reused one connection in both variants and alternated execution order. The activity revision, ordered section signatures and successful HTTP statuses matched. All matched For You requests had five cache hits, zero cache misses and zero Catalog calls. The SQL-stage improvement is reproducible. The end-to-end For You samples did not show a speedup under this laptop’s varying connection latency.

### Browser and build

- One Vite dev Home navigation showed the static hero in 442 ms. Auth bootstrap, Upcoming and Popular started together. Popular completed 2,745 ms after navigation. The staggered completion of the three requests on a single PHP listener is consistent with request serialization.
- Three controlled batches sent session profile, access and watchlist requests both serially and together. The serial requests spent 9–74 ms outside the handler. For the third request in each concurrent batch, client wall time exceeded handler time by 2,213–4,141 ms, with a median gap of 2,361 ms. Its total client wall time was 4,445–10,004 ms. This quantifies the impact of the single Windows PHP listener under simultaneous browser requests.
- The production assets ran in Chrome through a separate loopback static preview with a same-origin pass-through to the real Core server. At widths 390, 768, 1024 and 1440 px, the static hero appeared in 187–213 ms, all four Popular responses returned 200, and document width matched the viewport. Popular completed in 2,293–2,366 ms in three samples and 7,911 ms in the first sample. Vite's dev navigation loaded 105 script/source resources and the production preview loaded 24 JS resources. The production entry chunk was 451 kB raw and 147 kB gzip, with Firebase, discussion and admin code in lazy chunks.
- Authenticated dev browser checks opened For You, Community, Library and the scheduled Movie Night. A Movie Night navigation timed out under concurrent work and passed on retest. The Concierge panel opened and closed at 390, 768, 1024 and 1440 px without horizontal document overflow. The For You and Concierge Surprise Me controls used recommendation data.

## Frankfurt performance estimates

Both effective Neon database hosts are already in AWS `eu-central-1`. The Frankfurt scenario puts Core, Catalog, Redis, both workers and Reverb in the Frankfurt metro, with HTTPS and concurrent, warmed PHP workers. The database schema, queue driver and demo workload remain the same. Figures measure a single API request or the explicitly named milestone, including the browser network leg where applicable. Parallel requests share elapsed time up to their critical path. Dependent requests each add another browser round trip.

| Component | Laptop evidence | Frankfurt planning assumption |
| --- | --- | --- |
| PostgreSQL network and statement preparation | The same reused Catalog connection took about 198 ms per named prepared statement and 67 ms for one unnamed parameterized statement. Read-only server execution was 0.05–0.32 ms on the observed data. | Allow 2–10 ms per in-region database exchange. Model 2–3 exchanges per named statement and one per unnamed statement. Lock contention and larger query execution are separate from network time. |
| Database connection establishment | Direct connection opening had medians of 522 ms for Core and 589 ms for Catalog. Connection setup is separate from the subsequent SQL round trips. | Allow 10–55 ms per new connection when DNS is warm and Neon compute is active. The model budgets a connection for each database-using request. A measured reuse path can remove that term. Neon wake-up and TLS/DNS retry outliers are outside this envelope. |
| PHP and serialization | Core and Catalog listen separately on Windows. The third request in concurrent three-request batches spent an extra 2.21–4.14 s outside the handler. | Use 35–175 ms for Core and 20–130 ms per Catalog request for warmed PHP, authorization logic outside SQL, application logic and serialization on a lightly loaded server. The Windows single-listener delay is removed from the model. A full PHP worker pool can still queue incoming work. |
| Internal service communication | Core→Catalog traces include Catalog PHP, its database connection and queries, and any provider call. For example, warm public lists made one loopback call and counted zero SQL in either service. | Allow 2–12 ms transport per Core→Catalog HTTP exchange, then budget Catalog PHP, SQL and upstream work separately. |
| Lebanon↔Frankfurt browser network | Ten fresh HTTPS requests from the laptop network to AWS's Frankfurt regional EC2 endpoint returned 301. TCP connect after DNS was 84 ms min, 197 ms median and 3,069 ms max. Subsequent TLS setup was 83 / 174 / 773 ms. Fresh TTFB including DNS and TLS was 250 / 1,080 / 4,386 ms. | Budget 80–250 ms per reused browser round trip under ordinary conditions. Cold DNS/TCP/TLS, packet loss, audio upload, static asset transfer and painting can add to it. The EC2 hostname is a route proxy for the laptop path, and the eventual VPS ISP and users' Lebanese networks may differ. |
| External providers | Firebase, Groq, Open-Meteo, Geoapify, TMDB and Azure appeared on separate paths. Groq intent took 584–2,042 ms, Whisper took 2,686 ms for one API upload, and one Geoapify map request took 7,326 ms. | Budget provider time separately, based on the observed orders of magnitude. The Frankfurt scenario assumes no provider speedup. Cache hits avoid provider time on paths that already cache responses. |

The calculation adds the browser round trip, PHP allowance, database connection budget, sequential database exchanges and internal transport. Provider-dependent rows add a provider allowance and, where needed, upload or queue time. These are rounded **scenario ranges**, rather than measured Frankfurt p50/p95 or throughput guarantees. The Frankfurt server and user-specific access networks have yet to be measured. [Neon region and placement guidance](https://neon.com/docs/introduction/regions) · [AWS Frankfurt endpoint reference](https://docs.aws.amazon.com/ec2/latest/devguide/ec2-endpoints.html)

### Measured laptop comparisons and modeled Frankfurt request times

Times are seconds. Laptop cells report median / p95. The new paired reads alternated named PDO and the existing baseline preference implementation with the current working tree through temporary loopback listeners. The Neon data, account, route and warm state were held fixed. Unless shown otherwise, each variant has four successful samples. p95 equals the sample maximum at this size. Core/Catalog SQL counts exclude transaction boundaries and provider requests. Percentage improvement uses unrounded median values. A negative percentage means the sampled median rose.

| Workflow | Laptop before p50 / p95 | Laptop after p50 / p95 | Improvement | Core + Catalog SQL before → after | Frankfurt before, projected | Frankfurt after, projected |
| --- | ---: | ---: | ---: | --- | ---: | ---: |
| Authenticated session profile (6 each, original paired run) | 1.54 / 3.52 | 1.43 / 3.10 | 6.9% | 2+0 → 2+0 | 0.13–0.54 | 0.12–0.50 |
| Home, warm Popular | 0.54 / 0.60 | 0.53 / 0.54 | 1.7% | 0+0 → 0+0 | 0.13–0.57 | 0.13–0.57 |
| Discover, warm Upcoming | 0.53 / 0.57 | 0.54 / 0.55 | −1.7% | 0+0 → 0+0 | 0.13–0.57 | 0.13–0.57 |
| Discover, warm search | 0.59 / 0.65 | 0.60 / 0.63 | −1.0% | 0+0 → 0+0 | 0.13–0.57 | 0.13–0.57 |
| Warm Movie Details | 1.79 / 2.19 | 1.17 / 1.18 | 34.6% | 0+1 → 0+1 | 0.15–0.66 | 0.14–0.64 |
| Movie experience, cached | 0.56 / 0.57 | 0.58 / 0.58 | −3.6% | 0+0 → 0+0 | 0.13–0.57 | 0.13–0.57 |
| For You, cached ranking | 2.51 / 5.98 | 2.76 / 5.30 | −9.8% | 7+0 → 4+0 | 0.15–0.69 | 0.13–0.52 |
| Popular in Your Circle, fully hydrated (2 pairs) | 3.09 / 3.26 | 2.06 / 2.08 | 33.4% | 4+1 → 4+1 | 0.17–0.83 | 0.16–0.73 |
| Community, Everyone | 3.00 / 3.04 | 2.14 / 2.22 | 28.9% | 4+1 → 4+1 | 0.17–0.83 | 0.16–0.73 |
| Community, Following | 3.83 / 7.00 | 2.49 / 4.97 | 35.1% | 8+1 → 8+1 | 0.19–0.95 | 0.17–0.77 |
| Library, watchlist | 3.51 / 5.36 | 2.82 / 5.86 | 19.7% | 4+1 → 4+1 | 0.17–0.83 | 0.16–0.73 |
| Library, collections and favorites | 3.44 / 7.28 | 2.08 / 2.10 | 39.6% | 5+1 → 5+1 | 0.18–0.86 | 0.16–0.74 |
| Notifications | 2.10 / 5.79 | 1.33 / 3.47 | 36.5% | 5+0 → 5+0 | 0.14–0.63 | 0.13–0.53 |
| Movie Nights list | 2.21 / 2.26 | 1.29 / 1.32 | 41.5% | 6+0 → 6+0 | 0.14–0.66 | 0.13–0.54 |
| Movie Night detail | 4.52 / 4.79 | 3.04 / 4.15 | 32.8% | 7+0 → 7+0 | 0.15–0.69 | 0.13–0.55 |
| Personalized Group Match repeat (2 pairs) | 9.85 / 14.49 | 7.17 / 9.59 | 27.2% | 13+1 → 13+1 | 0.21–1.10 | 0.18–0.82 |

Two baseline Circle requests returned a reduced payload after Catalog summaries failed. Only the two complete matched pairs are shown. For repeat Group Match, two comparable pairs returned `group` with 13 Core statements, one Catalog statement and the same payload size. The normal rate limiter produced 429s in the remaining slots. Those samples and their unpaired baseline are excluded from the comparison. The two For You controls differ: the original table isolates activity consolidation with the PDO mode held fixed, whereas this table includes both optimizations. Both preserved the ordered recommendation IDs, and neither demonstrated a lower laptop end-to-end median.

### Single-run and provider-dependent workflows

`—` indicates unavailable comparable evidence. A single observed time or an observed range is explicitly marked and has no improvement percentage. SQL counts are from the available Core trace unless otherwise noted. Estimates for the baseline use the same request path where it is known, and explicitly allow the older connection, CSRF or provider behavior. Provider, device and first-connection tails can exceed these ranges.

| Workflow | Laptop before | Laptop after | Improvement | Core + Catalog SQL before → after | Frankfurt before, projected | Frankfurt after, projected |
| --- | --- | --- | --- | --- | ---: | ---: |
| Production Home static hero | — | 0.19–0.21 s across four viewports | — | 0+0 → 0+0 | 0.20–0.75 s | 0.20–0.75 s |
| Firebase browser sign-in to navigation | — | 6.67–8.92 s, two observed navigations during contention | — | — → — | 0.9–3.5 s | 0.8–3.3 s |
| Community, Discover People | — | 1.56 s, one request | — | — → 5 Core | 0.14–0.63 s | 0.13–0.53 s |
| Library watched history | — | 2.84 s, one request | — | — → 4 Core | 0.17–0.83 s | 0.16–0.73 s |
| Rating update with known Catalog title | — | 5.00 s, one observed write | — | — → 13 Core | 0.22–1.25 s | 0.18–1.00 s |
| Movie Night shortlist with metadata | — | 2.87 s, one observed request | — | — → 10 Core | 0.20–1.01 s | 0.17–0.79 s |
| Movie Night vote totals | — | 1.74 s, one observed request | — | — → 6 Core | 0.14–0.66 s | 0.13–0.54 s |
| Group Match initial personalized generation | — | 7.25 s, one observed generation | — | — → — | 0.5–4.0 s | 0.4–3.8 s |
| Release calendar download | — | 2.75 s, one observed request | — | — → 0 Core | 0.15–0.66 s on warm metadata | 0.14–0.64 s on warm metadata |
| Groq Concierge discovery | — | 7.93 s HTTP, 2.04 s Groq, one request | — | — → 2 Core | 0.8–3.5 s | 0.8–3.3 s |
| Groq Concierge contextual follow-up | — | 3.64 s HTTP, 0.58 s Groq, one request | — | — → 2 Core | 0.7–3.4 s | 0.7–3.3 s |
| Browser voice stop to composer | CSRF refresh timed out before upload | 2.34 s, one successful browser upload | — | — → — | 1.6–5.0 s with CSRF round trip | 1.5–4.6 s |
| Weather geocoding, uncached | 3.68 s to HTTP 503 | 9.56 s wall, 2.67 s handler, one HTTP 200 | — | 2 Core → 2 Core | 0.4–3.5 s if the old connect deadline is met | 0.4–4.5 s |
| Weather plus movie picks, warm | — | 5.64 s wall, 3.98 s handler, one request | — | — → 3 Core | 0.15–0.72 s | 0.15–0.66 s |
| Weather plus movie picks, uncached forecast | — | 9.50 s wall, 5.43 s handler, one request | — | — → 3 Core | 0.4–4.3 s if the old connect deadline is met | 0.4–4.4 s |
| Cinema list, warm cached provider data | — | 2.56 s wall, 1.16 s handler, one request | — | — → 2 Core | 0.13–0.54 s | 0.12–0.50 s |
| Cinema list, uncached | — | 4.72 s wall, 2.00 s handler, one request | — | — → 2 Core | 0.4–3.0 s | 0.4–3.0 s |
| Cinema map, cold / warm cache | — | 13.32 / 9.21 s wall, one request each | — | — → 2 Core per request | 1.0–8.5 s cold / 0.13–0.54 s warm | 1.0–8.5 s cold / 0.12–0.50 s warm |
| Azure sentiment worker after job claim | — | Approximately 1–2 s per observed successful job | — | — → — | 0.6–3.5 s after claim | 0.6–3.5 s after claim |
| Discussion, peer message visible | — | 5.41 s median / 6.91 s p95, 3 local samples across mixed process versions | — | — → — | 0.29–2.15 s | 0.21–1.86 s |

### Administrator and moderator page projections

The laptop columns for positive access are unavailable pending authorized hosted acceptance. Percentage improvements therefore remain unavailable. SQL budgets marked **source** are estimates from the guard, controller and Catalog path for a populated page. They exclude independent UI requests and transaction boundaries. Treat the ranges as a small-dataset Frankfurt planning baseline and revisit them with real administrator traces.

| Admin workflow | Laptop before | Laptop after | Improvement | Core + Catalog SQL before → after, source budget | Frankfurt before, projected | Frankfurt after, projected |
| --- | --- | --- | --- | --- | ---: | ---: |
| Overview metrics and recent reports | — | — | — | 4+0 → 4+0 | 0.14–0.60 s | 0.13–0.52 s |
| Users list, filter and search | — | — | — | 4+0 → 4+0 | 0.14–0.60 s | 0.13–0.52 s |
| User detail, account and role panel | — | — | — | 3+0 → 3+0 | 0.13–0.57 s | 0.13–0.51 s |
| User identity methods and confirmation | — | — | — | —, separate Firebase requests | 0.5–3.0 s | 0.5–3.0 s |
| Movie Catalog list and filters | — | — | — | 2+2 → 2+2 | 0.17–0.80 s | 0.16–0.72 s |
| Movie Catalog inspection | — | — | — | 2+1 → 2+1 | 0.16–0.77 s | 0.16–0.71 s |
| Movie Catalog explicit refresh | — | — | — | —, audited write and TMDB | 0.6–5.0 s | 0.6–5.0 s |
| Movie Insights | — | — | — | 4+1 → 4+1 | 0.17–0.83 s | 0.16–0.73 s |
| Genre Insights | — | — | — | 3+1 → 3+1 | 0.17–0.80 s | 0.16–0.72 s |
| Activity Analytics | — | — | — | 3+0 → 3+0 | 0.13–0.57 s | 0.13–0.51 s |
| Reports queue | — | — | — | 7+0 → 7+0 | 0.15–0.69 s | 0.13–0.55 s |
| Report details | — | — | — | 6+0 → 6+0 | 0.14–0.66 s | 0.13–0.54 s |
| Review moderation queue / detail | — | — | — | 5+0 / 4+0 → 5+0 / 4+0 | 0.14–0.63 s | 0.13–0.53 s |
| Action history | — | — | — | 5+0 → 5+0 | 0.14–0.63 s | 0.13–0.53 s |
| Moderator grant, restrictions and restoration | — | — | — | —, transactional and audit writes | 0.25–1.50 s | 0.20–1.20 s |
| Resolve, dismiss, hide, restore or mark spoiler | — | — | — | —, transactional and audit writes | 0.25–1.50 s | 0.20–1.20 s |

The optional identity, history and movie-enrichment requests each have a separate browser/API leg. The Firebase confirmation allowance covers provider processing and server exchange after submission. Time spent choosing a confirmation method, entering credentials or interacting with OAuth is outside this band.

Raw continuation evidence is saved in the private benchmark directory as `m91-continuation-matched-reads.json`, `m91-frankfurt-network.csv` and `m91-hosted-role-check.json`. The earlier raw evidence and regression reports remain archived there.

## Hosted functional results

| Area | Evidence |
| --- | --- |
| Firebase and Sanctum | Actual password authentication and Laravel session established for dedicated users. Verified through browser sign-in and direct API workflow. A dedicated session returned 200 before logout, 204 on logout and 401 afterward. SMTP returned a 220 greeting, accepted EHLO with 250 and negotiated STARTTLS in 1,373 ms. Google/GitHub, mailbox links, password reset delivery, and SMTP delivery still require authorized mailboxes/provider identities. |
| Home, Discover, Movie Details | Live popular and Interstellar search, details, supplemental experience, and upcoming list returned 200. The live upcoming list supplied *Avengers: Doomsday* for an RFC 5545 calendar download. Exporting an ineligible release returned 409. |
| For You and Community | Six main sections rendered from real reference and contributor data. Popular in Your Circle independently returned a title watched by two followed members. Public and Following activity, people and notifications returned 200. A peer received 404 for a private collection. |
| Library | Public/private collections, watchlist, watched and favorite membership were created and read back for the demo accounts. Duplicate adds kept the same membership. |
| Movie Nights | Scheduled event 1 remains open with two accepted invitations, three explicit match consents, two shortlisted movies and votes. An uninvited dedicated account received 404. General suggestions returned before the accounts had shared strong genre evidence. After real ratings established shared science-fiction evidence, Group Match returned the same ten-title slate in 7,251 ms on generation and 5,052 ms on repeat. |
| Concierge and voice | Both real Groq intent calls returned 200 with Catalog-verified data, including a movie-context follow-up. A locally synthesized, non-sensitive WAV returned 200 through Groq Whisper. After the CSRF change, Chrome recorded synthetic audio, cancelled a first recording, and completed a second upload in 2,335 ms with the transcription inserted into the composer. Concierge Surprise Me and conversation reset also worked. A physical microphone was outside the test. |
| Weather and cinemas | City search, forecast plus movie suggestions, cinema list and map returned 200. Warm requests reused provider cache. |
| Azure sentiment | Three dedicated reviews used explicit per-review consent and the database worker. All three returned analyzed status and the public aggregate reported coverage of three. The worker logged roughly one to two seconds for successful jobs, including Azure and persistence. |
| Administration | The dedicated Firebase identities were verified and signed in against Neon as ordinary users. Protected administrator and moderator API reads returned 403. Positive hosted acceptance depends on the supported role grants below. |

### Hosted administrator and moderator acceptance

This section records the original M9.1 checkpoint. The later hosted grants, verification and administrator timings are in [M9.1.1 administrator and moderator acceptance](m9-1-1-performance-acceptance.md#administrator-and-moderator).

| Demo identity | Core ID | Intended role | Role verified through hosted `/api/v1/me/access` | Status |
| --- | ---: | --- | --- | --- |
| `m91_admin_ac8a9f` | 7 | Administrator | User | Active, Firebase verified |
| `m91_moderator_ac8a9f` | 8 | Moderator | User | Active, Firebase verified |

For each identity, the hosted access check covered Overview, filtered User Management, demo user detail and identity methods, Catalog list and inspection, Movie Insights, Genre Insights, Activity Analytics, Reports, Reviews and Action History. All 12 requests per identity returned HTTP 403. Authorized page timings and moderation actions remain unverified.

**Moderator operator action.** Sign in locally as the existing active administrator and open [demo user 8](http://localhost:5173/admin/users/8). Verify the username is `m91_moderator_ac8a9f`, choose **Change role**, select **Moderator**, and press **Confirm role**. Confirm the badge shows **Moderator** and the account history records `user.role_changed`. The target then signs in again because Core revokes its old sessions. This dialog uses the administrator’s current session and its normal confirmation button. Password or email changes are separate workflows that require fresh Firebase identity confirmation.

**Administrator provisioning.** The role dialog and Core’s role mutation accept User and Moderator. `app:provision-admin` is a first-administrator bootstrap command and refuses a second grant. A supported second-administrator procedure is required to grant demo account 7 while preserving the current administrator and the application’s role safeguards. An authorized existing admin browser session can separately enable hosted administrator acceptance against demo fixtures while provisioning remains open.

Once an authorized session is available, record three or more serial samples of Overview, users list/search and detail, Catalog list/details, movie/genre/activity insights, reports list/detail, review queue/detail and action history. Use a labeled report against a demo review for dismissal/resolution tests and verify hide/restore and spoiler actions through the affected view and audit history. Use dedicated privacy user 6 for restriction and restoration, verify the restricted permissions, and verify both old-session revocation and fresh sign-in after restoring Active. For a Firebase confirmation test, use a dedicated password-capable target and confirm through the administrator’s own sign-in method. Verify that an invalid confirmation leaves the target unchanged and that a successful authorized change records the audit action and rejects the prior target session. Rotate any changed demo password in the private handover. These writes remain pending.

The private handover is `%LOCALAPPDATA%\VYBE\m9.1\demo-credentials.private.json`. It records the verified current role, intended role, and provisioning state separately. The other four demo identities and their preference, discussion and Movie Night data are retained.

### Provider timing

| Action | End-to-end | Provider | Other observed work |
| --- | ---: | ---: | --- |
| Concierge discovery | 7,927 ms | 2,042 ms Groq | 3,182 ms Catalog, two Core user reads |
| Concierge contextual follow-up | 3,642 ms | 584 ms Groq | 1,421 ms combined Catalog details and experience |
| Synthetic voice | 4,022 ms | 2,686 ms Groq | 657 ms Core SQL; upload, validation and other overhead combined |
| Weather geocoding retry after fix | 9,558 ms client / 2,670 ms handler | 1,427 ms Open-Meteo | Client sample was affected by local listener contention |

### Real-time discussion

Two separate authenticated Chrome contexts each acquired presence through Reverb and Core channel authorization. Three persisted messages were sent using the UI on the database-backed queue.

| Measured stage | Samples | Median | p95 |
| --- | --- | ---: | ---: |
| Composer to send response | 5,278, 3,276, 3,088 ms | 3,276 ms | 5,278 ms |
| Composer to peer socket frame | 6,856, 4,394, 5,303 ms | 5,303 ms | 6,856 ms |
| Composer to peer text visible | 6,911, 4,884, 5,410 ms | 5,410 ms | 6,911 ms |
| Peer frame to peer text visible | 55, 490, 107 ms | 107 ms | 490 ms |

The database worker claimed and executed delivery after persistence. The worker’s durable authorization gate acquires PostgreSQL locks before calling Reverb. Sender admission, persistence, queue insertion and worker polling were combined in these samples. The worker log and browser clocks do not isolate queue wait from gate execution for each message. The current evidence supports retaining the database-backed queue during deployment and instrumenting stage boundaries before considering a change.

The post-restart worker logged successful Reverb delivery jobs in approximately 0.8–1 second. During a concurrent browser retry one peer could not complete room initialization, while the sender persisted two messages. This retry establishes a responsiveness limit during contention and was excluded from the three-sample peer delivery measurement.

#### Frankfurt discussion projection

The measured sender response to peer frame offsets were 1,578, 1,118 and 2,215 ms. These include the remaining queue wait, worker authorization and transport, and can understate total job age because dispatch happens before the HTTP response finishes. The sender response took a median of 3,276 ms. The largest observed portion was on the sender side of the HTTP response, which includes Windows admission and remote database persistence.

| Stage | Likely contributor | Frankfurt before PDO change | Frankfurt after PDO change |
| --- | --- | ---: | ---: |
| Sender Core processing | Session and permission reads, locked sender/room/membership checks, nonce check, message write, author read, commit and post-commit enqueue. Assumes near-Neon PHP and an available worker. | 140–500 ms | 80–310 ms |
| Job runnable to claimed | Current one-second sleep after an empty poll, PostgreSQL reservation transaction and worker scheduling. Busy queues and retries can exceed this range. | 15–1,120 ms | 10–1,100 ms |
| Durable authorization and broadcast | Begin, global and room lock reads, revocation lookup, Reverb publish while locks are held, commit. Includes a small uncontended lock budget. | 30–180 ms | 15–100 ms |
| Reverb publish and fan-out | Local signed request through Reverb to the WebSocket send buffer. This is included in the durable-authorization band above. | 3–25 ms within gate | 3–25 ms within gate |
| Lebanon browser path and rendering | Sender uplink plus peer downlink, approximately one regional RTT combined, then dispatch and paint on the peer. Existing connection, active tab. | 100–350 ms | 100–350 ms |
| **Persisted message visible in peer browser** | Rounded envelope across the full chain under light load. | **0.29–2.15 s** | **0.21–1.86 s** |

These are modeled ranges. A prompt claim can land under 500 ms. With uniformly timed arrivals relative to a one-second idle poll, the poll alone would contribute about 500 ms median and 950 ms p95, before claim and processing. Deploy with the current architecture and measure the actual claim distribution. A queue comparison becomes useful if claim delay dominates after placement; if the sender transaction, durable locks or WebSocket/paint path dominates, switching queues leaves that bottleneck.

#### Deployment measurement checklist

Use one correlation ID per authorized demo message and synchronized clocks across Core, the worker and Reverb. Log IDs, durations and outcomes while omitting message text, session material and tokens. Use monotonic durations inside each browser and correlate the two browser clocks via a timed server request. Capture these timestamps for the same message:

1. Sender click, HTTP request start, proxy arrival, PHP handler start, and authenticated request completion. This separates browser uplink, ingress queueing and admission.
2. Database connection open or reuse, transaction begin, sender/room/membership lock wait, insert acknowledged, commit, and database job insertion acknowledged. Record statement counts and network time.
3. Job available timestamp, each empty poll, claim/lease completion, actual job start, attempts and backlog age. Compute enqueue-to-claim and claim-to-start separately.
4. Global/room gate lock wait, revocation read, publish start and acknowledgement, and database commit. Emit separate lock-hold and Reverb HTTP durations.
5. Reverb receipt, socket-frame send, peer frame receipt, and visible message paint. Capture peer RTT, active-tab state, reconnect, retries, missed events and duplicate results.

Collect at least 30 successful correlated sends per condition under an idle queue, a steady two-client workload, and a small concurrent workload. Compare p50 and p95 against 500 ms with separate cold-connection, reconnect and busy-queue cohorts. Preserve after-commit delivery and the existing revocation checks in any experiment. An alternative queue decision should show material and repeatable savings in enqueue/claim time and preserve peer delivery and authorization behavior.

## Automated verification

The following results are from the accepted implementation run. The continuation kept the existing application code and ran additional hosted timing and access checks.

| Check | Result |
| --- | --- |
| Core full PostgreSQL on disposable `vybe_core_test` | 1,598 passed, 8 skipped, 16,773 assertions. The exact disposable database name and port match the existing concurrency test guards. PHP CLI memory limit was 768 MiB. |
| Catalog full PostgreSQL on a separately disposable database | 154 passed, 3 Redis opt-in tests skipped, 680 assertions. |
| Core disposable PostgreSQL and real Redis | 12 passed, 155 assertions across runtime and transcription checks. |
| Catalog disposable PostgreSQL and real Redis | 3 passed, 37 assertions. |
| Focused Core recommendation and Weather Picks regression | 25 passed, 183 assertions. |
| Frontend | 1,029 passed, including three dictation cases. Lint, TypeScript and production build passed. |
| Formatting | Scoped Pint passed in both services. Git whitespace check passed. |

## Remaining work and deployment

| Severity | Gate |
| --- | --- |
| P1 acceptance gate | Hosted privileged timings and actions remain open. Grant the moderator role through the existing administrator’s dialog. Administrator-only acceptance needs a supported second-administrator grant or an authorized existing administrator session. |
| P2 | Real-time messaging exceeded the 500 ms peer-delivery target. The current one-second polling interval can dominate after Frankfurt placement. Collect correlated worker and browser timings before changing the queue. |
| P2 | Warm hosted page and recommendation tail latency can exceed the targets on Windows single-worker PHP. The Frankfurt ranges need validation from the chosen PHP host and Lebanese client networks under representative load. |
| P2 acceptance gate | Google/GitHub OAuth, real mailbox verification/reset, SMTP delivery, physical-microphone input and destructive lifecycle actions on dedicated accounts were not completed in hosted acceptance. |

Run the production SPA build behind a static web server and use a concurrent PHP runtime for both Laravel services. Place those workers and the sustained queue processes near Neon, size worker concurrency to expected database connections, and measure queue wait and p95 under matched production-like traffic. Keep Core and Catalog isolated and retain server-side service tokens. Validate TLS hostname trust with the production CA configuration. [PHP development server limitations](https://www.php.net/manual/en/features.commandline.webserver.php)

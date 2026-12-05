# M9.1.1 critical performance and administrator acceptance

**December 5, 2026 · `fix/m9-1-performance-optimization`**  
The starting measurements, comparison for other user-facing pages and integration results are in [M9.1 hosted performance and functional acceptance](m9-1-performance-acceptance.md).

## Hosted performance

Core and Catalog used the existing Frankfurt Neon databases. Tests used the existing Firebase demonstration identities, local Docker Redis, the Windows PHP listeners and real Catalog, Groq and Reverb where indicated. The warm read comparison alternated the M9.1 and M9.1.1 implementations in ABBA order, holding the unnamed PostgreSQL statement mode, test account and request parameters fixed. Browser wall estimates include listener scheduling. The request handler begins when PHP accepts the request. SQL timing sums Laravel query events. Standalone connection setup comes from the earlier PDO probe. HTTP calls below count outbound Core requests by destination. Sample maxima for two to six observations are reported as observed highs.

| Workflow | Original laptop p50 / observed tail, s | M9.1 laptop p50 / tail, s | M9.1.1 matched control → current p50 / tail, s | Matched median improvement | Core SQL control → current | Internal / external requests control → current | Frankfurt original → current, projected, s |
| --- | ---: | ---: | ---: | ---: | --- | --- | ---: |
| For You, warm ranking, 19 per arm | 2.51 / 5.98 | 2.76 / 5.30 | 2.90 / 6.19 → 2.73 / 5.12 | 5.6% | 4 → 3 | 0 / 0 → 0 / 0 | 0.15–0.69 → 0.13–0.51 |
| Popular in Your Circle, six per arm | 3.09 / 3.26 | 2.06 / 2.08 | 4.17 / 6.31 → 4.26 / 5.65 | −2.1% | 4 → 3 | 1 / 0 → 1 / 0 | 0.17–0.83 → 0.15–0.72 |
| Personalized Group Match repeat, two per arm | 9.85 / 14.49 | 7.17 / 9.59 | 4.38 / 4.72 → 2.92 / 3.16 | 33.3% | 13 → 6 | 1 / unmeasured → 0 / 0 | 0.21–1.10 → 0.14–0.55 |
| Personalized Group Match initial generation | — | 7.25, one sample | — | — | — | — | 0.5–4.0 → 0.4–3.8 |
| Concierge discovery | — | 7.93, one sample | — | — | — | — | 0.8–3.5 → 0.8–3.3 |
| Concierge exact Interstellar contextual request, one current sample | — | — | — → 4.57 | — | — → 1 | — → 2 / 1 | — → 0.7–3.4 |
| Voice dictation, stop to composer | Initial CSRF timed out | 2.34, one sample | — | — | — | — | 1.6–5.0 → 1.5–4.6 |

See the M9.1 report for Home, Discover, Movie Details, Community, Library, notifications, Movie Nights, weather, cinemas and sentiment. Those laptop baselines were retained. The request-local authentication saving applies where an earlier fresh session lookup is available and the existing durable version check succeeds. Current timings for the unrerun pages remain unavailable.

### For You and Circle

The 40 alternating requests completed with the same six-section ordered movie signature. One ranking miss in each arm made one Catalog call and was excluded from the warm subset. All-sample API medians were 3.00 s and 2.88 s. Warm handler medians fell 1.74 → 1.58 s and summed SQL timing fell 1.29 → 1.15 s. There were five median cache hits and zero Catalog calls in both warm modes. A request-scoped session-provider marker removes a second fresh user query for the same model and request. A guard result without that marker still reloads the user. Role, status and session-version checks remain durable. The ranking activity query, revision hashing, cached ranking and final authoritative exclusion query retain their existing semantics.

The laptop warm wall-time sample still exceeded the target of approximately two seconds. Previous direct measurements showed medians of 522 ms for Core connection opening and 589 ms for Catalog. In the current For You run the largest warm wall/handler pairs showed delays both before the handler and inside database operations. Circle still needs a separate Catalog summaries request. Its handler median decreased 3.03 → 2.89 s while its wall median increased slightly. The earlier controlled three-request Windows listener run observed 2.21–4.14 s waiting outside the handler for the third request. PHP runtime contention and remote SQL variability still need deployment traces with the intended worker pool. This run kept the existing Windows server.

Five hosted ranking-hit stage examples at the end of the alternating run recorded 94–193 ms for activity plus revision generation, 1.6–2.2 ms for the ranking-cache read, 138–164 ms for the final filter and under 0.4 ms for section assembly. In one of those examples, the preference stage reached 1.50 s with the activity portion near 106 ms. Ranking and preference cache entries expire independently. The specific Redis or Catalog contribution to that preference-stage outlier remains unverified.

### Group Match and Concierge

On repeat Group Match, the ordered payload signature and `group` mode matched in both arms. Core now preserves ranked candidates and briefly reuses only complete public movie summaries. Each read checks event visibility, eligibility, consent and the current shortlist. Catalog transport and the post-fetch revalidation are avoided on a complete warm hit. Cache misses still recheck after Catalog returns. The two current endpoint samples took 2.69 and 3.16 s. SQL timing remained approximately 2.29–2.69 s even with six statements, so this environment missed the 1–2 s target. The two-pair result is limited by the normal request throttle. The original generation result remains the available hosted first-generation sample.

A real Groq response returned six Catalog-verified movie IDs for the exact Interstellar reference. The server ran one Core account SQL statement, one Groq request (578 ms), one Catalog search (2,446 ms) and one Catalog experience request (253 ms). Handler duration was 4,559 ms, including 803 ms of SQL and approximately 478 ms across the remaining work. The independent Catalog request boundaries and the structured intent contract were retained. When a title has already been exactly matched by Catalog search, Core reuses the verified title and ID for similar-movie and contributor follow-ups. Relative runtime and genre filters still hydrate details. The current page is ignored for unrelated discovery and remains available when a request explicitly uses it. The Groq contextual sample and historical discovery sample are different workloads. Voice retained the verified M9.1 CSRF optimization.

### Ordinary interactions

The established Library, collection, follow, RSVP and voting code uses feature-scoped mutation state and targeted cache updates or visible saving feedback. A real Chrome run timed the demonstration user's Watched and Favorites adds. Pending feedback appeared in 4 ms and 5 ms, server confirmation took 5.96 s and 6.15 s, and both adds were reversed with HTTP 204. The Concierge panel opened in 20 ms. The Library and Collections requests used a separate CSRF refresh before each write in that run. They now share the discussion warm-session CSRF behavior. Each attempt still checks the signed-in account before sending a mutation. Existing M9.1 end-to-end results for other Library/social operations and Surprise Me are linked above. Fresh matched timings for rating, follow, RSVP, vote, save-to-collection and cached tab changes are unavailable.

The browser retest showed Watchlist, Watched and Favorites feedback in 9, 7 and 3 ms, with zero CSRF refreshes on those warm mutations. All three writes returned 201 and their reversals returned 204. Server confirmations were 6.53, 8.39 and 8.25 s respectively while other hosted tests were running. These single observations establish immediate feedback and the removed request. They leave confirmation latency under uncontended and concurrent conditions unresolved. Concierge opened in 24 ms.

## Discussion delivery

Two authenticated Chrome contexts on the same laptop joined the same hosted room using normal Firebase sessions. Both subscribed to Reverb over WebSocket. The experiment alternated the database and Redis queue with the same two accounts, authorization path and comparable labelled demo messages. A hash of the client nonce joins browser observations to PHP and queue timestamps. All clocks were on the same laptop. Browser frame receipt and render are tracked independently. The timestamps use wall time across processes, so small cross-process timing gaps should be treated as approximate. The logged series contains hashed identifiers, stage names and time.

| Stage median, ms | Database, before warm CSRF reuse n=4 | Redis, before warm CSRF reuse n=4 | Database, after reuse n=3 | Redis, after reuse n=3 |
| --- | ---: | ---: | ---: | ---: |
| Click → pending in sender DOM | 8 | 8 | 13 | 13 |
| Click → POST started | 974 | 550 | 17 | 17 |
| POST → PHP handler start | 1,016 | 242 | 293 | 1,538 |
| Handler start → auth complete | 1,252 | 1,248 | 1,523 | 1,269 |
| Auth complete → room authorization | 456 | 451 | 452 | 452 |
| Room authorized → persistence starts | 112 | 111 | 101 | 106 |
| Persistence starts → transaction commit | 222 | 226 | 214 | 219 |
| Queue enqueue | 137 | 40 | 134 | 30 |
| Enqueue completed → worker starts | 959 | 5 | 472 | 5 |
| Worker start → completion | 573 | 550 | 517 | 528 |
| Delivery authorization starts → global and room locks held | 355 | 324 | 267 | 313 |
| Room lock held → start Reverb request | 91 | 110 | 101 | 106 |
| Reverb publish → acknowledgment | 3 | 3 | 4 | 4 |
| Peer frame → rendered in DOM | 7 | 8 | 13 | 12 |
| Click → peer DOM | 5,563 | 3,333 | 4,016 | 4,101 |
| Click → peer DOM observed min–max | 4,636–7,872 | 3,160–5,654 | 3,498–4,531 | 3,745–4,680 |

The first comparison was 40% faster on Redis at the median. The second had more Core scheduling delay in Redis samples and similar peer medians. Across both comparisons, Redis sharply reduced queue wait and isolated the broadcast worker from remote jobs-table polling. Browser CSRF reuse removed a preceding, serialized HTTP request. The sender can keep typing with one in-flight send. Failed messages remain visible for retry using their existing nonce and reconciliation merges persisted messages by ID and nonce. Composer and document bounds were checked without horizontal overflow at 390, 768, 1024 and 1440 px in the hosted discussion.

In four two-sender bursts, both clicks occurred within 0–5 ms and all eight requests returned 201. Time from the first click until both peer frames arrived was 10.08 and 13.63 s on the database queue, and 8.48 and 9.45 s on Redis. The median for two-message completion fell from 11.86 to 8.96 s, or approximately 0.17 → 0.22 delivered peer frames per second within this small single-listener test. Core serialized the HTTP requests. Sustained throughput with concurrent Core workers and multiple rooms remains unmeasured.

PostgreSQL remains authoritative for account checks, membership, message ordering, transaction commit, history and durable revocation. The stored message now reuses the transaction's locked author row. The delivery job still obtains the global and room locks in order, checks durable revocation state and keeps both locks through bounded Reverb publication. The job gate measured approximately 0.4 s before publish in ordinary laptop samples and one Redis sample waited nearly two seconds for locks. The traces place most of the remaining delay before the worker or inside remote dispatch authorization. Reverb and browser reconciliation account for tens of milliseconds. Global lock contention across rooms remains a deployment measurement.

The supported Redis option uses DB 6 with AOF, `noeviction`, a one-second blocking read and a 90-second reservation timeout. The live local instance reported AOF enabled, last AOF write OK, `appendfsync=always` and a Docker volume mounted at `/data`. Database broadcasts remain the configured fallback, and the existing sentiment worker remains on PostgreSQL.

In a hosted browser trial, the experimental Core listener aimed its queue connection at a refused port while leaving sessions, caches and Reverb reachable. The send returned HTTP 201 and the peer received no message frame. The peer used **Check for saved messages** and recovered the persisted message from PostgreSQL in the same signed-in browser. Click-to-recovery was 11.46 s including the induced failure and the manual catch-up request sequence. In a separate trial, the first worker received a real job from Redis and failed against a refused Reverb port. A replacement worker consumed the retry from the same dedicated queue and the peer received and rendered its WebSocket message. The isolated real-Redis test also verified after-commit enqueue, isolation from cache clear and release with delayed re-reservation on attempt two.

The administrator continuation verified queue DB 6 on a disposable Redis container with `appendonly yes`, `appendfsync always`, `noeviction` and a dedicated volume mounted at `/data`. Two actual Laravel broadcast jobs were queued and one reserved. After `SIGKILL` and container restart, the ready job was claimed, and the original reservation was reclaimed on attempt two after the 90-second reservation window. The disposable test verified process restart against a surviving volume. Deployment host or storage loss remains a separate recovery case. The deployment runbook records the exact Core environment, worker commands, Reverb topology, queue isolation, cutover and recovery steps. [Deployment setup](setup.md#redis-broadcasts) · [Laravel queues](https://laravel.com/docs/13.x/queues) · [Redis persistence](https://redis.io/docs/latest/operate/oss_and_stack/management/persistence/)

## Frankfurt projection

These are scenario ranges for warm services and reused browser connections. Both Neon databases are already in AWS Frankfurt. Model roughly 2–10 ms per unnamed database exchange and 10–55 ms per new PostgreSQL connection, with repeated named statements incurring more exchanges. Model 35–175 ms for Core PHP/serialization, 20–130 ms for Catalog PHP/serialization and 2–12 ms for internal transport. Use 80–250 ms for a reused Lebanon-to-Frankfurt browser round trip. For two Lebanese peers, budget roughly one such round trip in total for sender uplink plus receiver downlink, subject to different access networks. Allow independent Groq, Firebase, TMDB and other provider time when contacted. Worker pool queues, connection setup, Neon wake-ups, lock contention, browser upload and loss/retransmission tails sit outside a warm lightly loaded estimate. [M9.1 network evidence and assumptions](m9-1-performance-acceptance.md#frankfurt-performance-estimates) · [Neon region latency reference](https://neon.com/demos/regional-latency)

| Discussion stage | Frankfurt database, projected | Frankfurt Redis, projected |
| --- | ---: | ---: |
| Sender/peer network and warm rendering | 80–270 ms | 80–270 ms |
| Core PHP, auth, room verification, transaction and commit | 60–320 ms | 60–320 ms |
| Queue write, claim and idle wake | 10–1,090 ms | 2–30 ms |
| Worker PostgreSQL connection, locks, revocation and Reverb | 20–165 ms | 20–165 ms |
| Click → peer under these assumptions | 0.17–1.85 s | 0.16–0.79 s |

The Redis projection includes scenarios both below and above 500 ms. At deployment, record per-stage p50/p95/p99 against warm and cold connections, idle and concurrent requests, and one-room and multi-room send bursts. Capture PDO setup and query round trips, queue age/reservations/retries, pending versus reserved jobs after worker restart, lock wait versus SQL execution, Reverb HTTP acknowledgement, socket receive, render and missed-frame recovery. Synchronize Core, worker and Reverb clocks and estimate cross-browser offset with a timestamp exchange. Record sender HTTP acceptance independently from message appearance. Compare at least 20 successful matched warm observations per ordinary endpoint and use more message events for tail estimates. Measure access-network RTT from Lebanon to the actual deployment and record provider work independently. Report authorization denials and delivery after revocation as correctness gates.

## Administrator and moderator

The existing user-detail Change Role interface now displays the current and proposed roles, enables eligible administrator promotion and requires a reason plus recent identity confirmation for either direction of administrator access. Core validates Firebase identity, verified email and one-operation replay protection, or checks the administrator's current password in legacy mode. Core verifies the promotion target and rechecks actor and target state inside the existing ordered administrator transaction locks. A real transition updates the session version and audit history atomically. A no-op leaves the session version intact. The first-administrator bootstrap remains separate.

The local Chrome fixture verified the role dialog at 390, 768, 1024 and 1440 px. The administrator choice revealed the reason and password confirmation fields. The existing operator then used the real secure workflow to promote the designated account. Subsequent Firebase sign-in, hosted access, Account Details and audit history confirmed that grant.

| Dedicated identity | Verified hosted role | Intended role |
| --- | --- | --- |
| `m91_admin_ac8a9f`, ID 7 | Active verified Administrator | Administrator |
| `m91_moderator_ac8a9f`, ID 8 | Active verified Moderator | Moderator |

The private handover at `%LOCALAPPDATA%\VYBE\m9.1\demo-credentials.private.json` records the verified roles and provisioning state. The reauthenticated administrator password test used the existing demo password for the dedicated test account, then verified fresh sign-in with the same credential.

The hosted moderator Overview, reports, review list/detail and action history returned 200. The User Management list/detail and identity methods, Catalog list/detail, Movie Insights, Genre Insights and Activity Analytics returned 403 as intended. An administrator role mutation submitted by the moderator also returned 403. These initial API reads had three observations per page, with one review-detail observation.

| Moderator workflow | Laptop median / observed high, s | Core SQL | Frankfurt projected, s |
| --- | ---: | ---: | ---: |
| Overview | 4.14 / 6.40 | 3 | 0.13–0.51 |
| Reports list, queue empty | 4.44 / 4.61 | 2 | 0.13–0.50 |
| Review list | 3.30 / 5.86 | 4–5 | 0.13–0.53 |
| Review detail | 3.18, one sample | 4 | 0.13–0.52 |
| Action history | 3.47 / 4.32 | 3 | 0.13–0.51 |

These moderator samples shared the PHP listener with the protected-read benchmark and occasionally its M9.1 auth control. A subsequent serial live acceptance session measured 1.48 s for the review list, 1.36 s for review detail, 1.69–1.71 s for report detail and 1.34 s for review audit. Fresh Chrome navigations including visible page heading and associated API took 7.15 s for Overview, 7.47 s for Reports, 7.35 s for Report Detail, 8.30 s for Reviews and 7.02 s for Action History. These visits loaded the Vite SPA and authentication again, so they include startup and listener scheduling.

The moderator dismissed one report and resolved another with the spoiler action against a verified demo-owned review. The review was hidden, restored to visible and returned to its original spoiler state. The review audit confirmed the hide, restore and spoiler-clear actions. Report mutations took 2.95–3.16 s and review writes took 2.01–2.14 s. All writes were limited to dedicated demo content. The two labeled reports remain in terminal audit state.

### Hosted administrator safeguards and writes

| Check | Result |
| --- | --- |
| Privileged grant and removal | The demo Administrator promoted the demo Moderator and restored the Moderator role using distinct fresh Firebase confirmations. The target's pre-change session returned 401 after each change. A fresh elevated session accessed User Management. A fresh demoted session could access the moderator dashboard and received 403 from User Management. |
| Authorization and confirmation | Ordinary and moderator role grants returned 403. Self-demotion and self-deactivation returned 409. Missing CSRF returned 419. Missing reason or proof and legacy proof under Firebase returned 422. Proof from another verified demo identity returned 403. Reused proof returned 409. The restricted target returned 409. The ordinary and administrator no-op role changes preserved the target sessions. |
| Last verified active administrator | The focused disposable PostgreSQL run exercised the last-administrator status and identity guards and two simultaneous cross-demotions. The race allowed one change, rejected the other with 403 and left exactly one verified active administrator with one role-change audit. Hosted self-demotion/deactivation checks used the demo administrator while the established operator account remained available. |
| Restriction and restoration | Dedicated account 6 became Restricted and returned to Active. Both old sessions returned 401, a fresh restricted session received 403 on a community write, and a fresh restored session succeeded. Audit history recorded the transitions. |
| Account edit and password | Dedicated account 6 temporarily changed username and was restored. Both writes appeared in audit history. The password API required Firebase confirmation and returned 204 with the existing demo password. The preceding session returned 401, a new Firebase sign-in succeeded and audit history recorded request and completion. The test listener routed the advisory notification to in-memory mail. |
| Invitation and reset contracts | Duplicate creation returned 422, resend for the verified account with no pending invitation returned 404 and reset for the demo administrator returned 409. The disposable suite covered successful invitation creation, resend and reset delivery with provider or transport fakes. New hosted invitation fixtures and live email delivery remain unverified. |
| TMDB metadata refresh | The administrator refreshed the demo title Interstellar, ID 157336, in 8.07 s. Catalog returned the same ID and a valid current fetch timestamp. Core recorded `movie.refreshed` for the acting administrator. The moderator received 403 on the refresh endpoint. |
| Review and discussion moderation | The hosted review and report writes above cover the shared moderator routes. The demo administrator hid and restored a new labeled discussion message, muted and restored the demo moderator's room membership, and verified rejection of a send while muted. The room status endpoint returned 200 for the current state. The disposable suite covered actual room closing and reopening. |

### Administrator performance

Each authenticated API timing includes the Core handler and loopback transport, with the same selected hosted data and a separate instrumented Core and Catalog listener. No historic positive hosted administrator baseline was collected. The observations below establish the available administrator baseline and use maxima for the small samples. Report and review list trials include fixture selection reads with the same endpoint and filters. The existing Frankfurt table gives the modeled ranges. [M9.1 administrator projections](m9-1-performance-acceptance.md#administrator-and-moderator-page-projections)

| Workflow | n | Laptop p50 / maximum, s | Core + Catalog SQL | Internal Catalog calls |
| --- | ---: | ---: | ---: | ---: |
| Overview | 3 | 1.28 / 1.46 | 3 + 0 | 0 |
| User Management search | 3 | 1.13 / 1.39 | 3 + 0 | 0 |
| Account details | 3 | 0.99 / 1.15 | 2 + 0 | 0 |
| Firebase identity methods | 3 | 2.09 / 4.25 | 3 + 0 | 0 |
| Reports | 5 | 1.37 / 2.66 | 6 + 0 | 0 |
| Report detail | 3 | 1.19 / 1.43 | 5 + 0 | 0 |
| Review moderation list | 5 | 1.21 / 5.88 | 4 + 0 | 0 |
| Review detail | 3 | 1.11 / 1.84 | 3 + 0 | 0 |
| Action history | 3 | 1.33 / 4.10 | 4 + 0 | 0 |
| Movie Management search | 3 | 4.17 / 9.01 | 1 + 2 | 1 |
| Movie metadata inspection | 3 | 1.82 / 5.80 | 1 + 1 | 1 |
| Movie Insights | 3 | 2.20 / 5.06 | 3 + 1 on completed Catalog calls | 1 |
| Genre analytics | 3 | 1.85 / 4.25 | 2 + 1 | 1 |
| Activity Analytics, 30 days | 3 | 1.13 / 4.04 | 2 + 0 | 0 |
| Movie summary enrichment | 3 | 2.07 / 3.86 | 1 + 1 | 1 |

Activity also returned the expected 7- and 90-day UTC series in 2.26 and 1.87 s. Hosted role writes took 5.83 s to promote and 2.64 s to demote. Restriction and restoration took 8.44 and 2.41 s. The password confirmation and Firebase credential write took 10.41 s. These mutations are individual observations.

The 9.01 s movie search recorded 7.71 s in Core's single account SQL operation. The 5.80 s metadata inspection recorded 4.22 s in Catalog's single SQL operation. Query event timers include first-connection overhead. The completed Movie Insights samples took 1.96 and 2.20 s. A third sample timed out on metadata hydration and returned the existing aggregate-only fallback in 5.06 s. The current measurements point to remote SQL, connection, provider and scheduling time as the contributors to the observed tail.

Hosted Chrome timing measures navigation through the visible page and response from its primary API. Fresh-document page visits reused the authenticated cookie and allowed the SPA to load and recheck access. The Admin User Detail result includes identity methods and audit history.

| Chrome page | Observed navigation, s |
| --- | ---: |
| Administration | 13.47 |
| User Management | 11.28 |
| Account details and identity methods | 16.05 |
| Reports | 9.42 |
| Report detail | 9.72 |
| Review Management | 16.19 |
| Action History | 14.29 |
| Movie Management | 8.54 |
| Movie metadata | 15.84 |
| Activity Analytics | 17.32 |
| Movie and Genre Insights, in-app navigation | 10.86–12.56 |
| Activity Analytics, in-app navigation | 4.04 |

The first full-page Movie Insights run had one cancelled request. Both in-app retests received 200 from both insights APIs. The final visual pass showed 12 ranked movie cards, five genre rows and the genre coverage section with full metadata responses. Rechecking the Vite SPA session, frontend request scheduling and serial Windows Core handling contribute to the difference between page and endpoint timings. Report and review enrichment requests were cancelled when the smoke test immediately left those pages. Core's batched summaries endpoint succeeded in separate timed probes. The hosted Create Account dialog opened with username and email fields and closed on cancellation. The Firebase-backed hosted role dialog rendered and closed at 390, 768, 1024 and 1440 px with no horizontal overflow.

## Verification and evidence

The disposable PostgreSQL Core run completed 1,611 tests with 16,829 assertions and eight opt-in skips. A separate PostgreSQL and isolated Redis run passed seven tests and 120 assertions, including the simultaneous administrator cross-demotion race. The new Redis broadcast retry test passed separately with 23 assertions. Focused Core SQLite ran 92 tests and 915 assertions. A later Concierge and Discussion run passed 27 tests and 200 assertions, including the exact-title boundary and persistence after enqueue failure. The full frontend run passed 1,030 tests across 52 files, lint, TypeScript checking and the production build. Local preflight verified both the remote Core database and the Redis broadcasts connection.

After the administrator grant, the focused disposable PostgreSQL suite ran 144 tests and 1,365 assertions across administrator, Firebase, moderation and discussion coverage. Hosted preflight confirmed the Redis broadcasts connection and the database jobs table for sentiment and fallback. A final hosted check found all three demo accounts active and verified in their intended roles, no pending revocation for those accounts and an empty database broadcasts queue.

Private evidence is under `%LOCALAPPDATA%\VYBE\m9.1`. Administrator run artifacts include `m911-admin-read-acceptance.json`, `m911-admin-insights-visual.json`, `m911-admin-security-acceptance.json`, `m911-admin-password-acceptance.json`, `m911-admin-reconciliation.json` and `m911-redis-aof-proof.json`. The directory also retains the earlier recommendation, Concierge, moderation and correlated queue traces. The local Node and Chrome acceptance scripts in that directory read the private handover at runtime and record statuses, timings and assertion outcomes.

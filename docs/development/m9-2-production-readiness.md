# M9.2 production readiness and performance

**December 5, 2026 · `fix/m9-2-production-readiness`**  
The control uses the accepted M9.1.1 work on base `b3daf1c`. Earlier measurements are in [M9.1 hosted acceptance](m9-1-performance-acceptance.md) and [M9.1.1 continuation](m9-1-1-performance-acceptance.md). The versions, configuration templates, operator actions and rollback are in the [production deployment runbook](vybe-production-runbook.md).

## Runtime and verified boundaries

The seven-service Compose stack uses Nginx for the React build, public Core API and WebSocket ingress. The second Nginx listener is private and forwards authenticated internal HTTP to Catalog. Separate PHP-FPM pools use PHP 8.5 and the existing Laravel locks and database ownership. Core and Catalog keep their existing direct Neon accounts. Reverb, Redis broadcasts and database sentiment have supervised processes. Redis selects DB 6 for broadcasts and retains DBs 1–5 for existing cache, session and coordination duties.

```mermaid
flowchart LR
    Browser --> Tunnel[Cloudflare Tunnel]
    Tunnel --> Nginx[VYBE Nginx]
    Nginx --> SPA[React static assets]
    Nginx --> Core[Core PHP-FPM]
    Nginx --> Reverb
    Core --> Private[Private Catalog listener]
    Private --> Catalog[Catalog PHP-FPM]
    Core --> CoreDB[Core Neon]
    Catalog --> CatalogDB[Catalog Neon]
    Core --> Redis
    Catalog --> Redis
    Redis --> Broadcasts[Broadcasts worker]
    Broadcasts --> Reverb
    Broadcasts --> CoreDB
    CoreDB --> Sentiment[Sentiment worker]
```

The local project uses a loopback-only HTTPS origin at port 18443 and its own volumes. The Windows launcher and ports remain available. Both PHP services connected with libpq `sslmode=verify-full` and the system CA. A controlled nonexistent CA file caused a TLS error. Neon's internal PostgreSQL session reported `pg_stat_ssl=false` for the proxy's separate hop. Host verification was enforced by the client connection setting, readable CA and negative test.

Both existing milestone archives were restored into a disposable PostgreSQL 18 container and queried. The Core archive included Neon-specific column options that upstream PostgreSQL rejected. The drill transformed only generated pre-data SQL for the local target and restored data and post-data from the original archive. The backups and hosted databases were preserved.

The restored Core archive contained 33 migration records and two users. Catalog contained four migration records and 247 movies. These counts belong to the archived snapshots. Take fresh backups before release so the recovery point includes current demonstration data.

## Application changes

- Admin Account Details starts the Firebase identity-method lookup when the existing password or reset action is opened. Core still confirms provider methods and authorizes each write. The details, history and role controls are independent of the optional identity request.
- For You keeps the profile used to rank and explain the recommendation slate alongside that slate. A warm ranking hit can serve its explanations even when the separate legacy preference key has expired. Older entries still work with the existing preference path. The owner-scoped activity revision and authoritative exclusion query remain in the request.
- Popular in Your Circle caches only public Catalog movie summaries for the existing recommendation TTL. The current viewer's rankings, contributor counts, opt-ins, follow relationships and exclusions remain authoritative in PostgreSQL. The response still rechecks social permissions after the metadata step.
- The HTTPS ingress routes real avatar URLs under `/avatars/` to a read-only mount of the Core-managed volume. It keeps immutable static assets separate from the SPA entry and prevents internal Catalog paths and unknown API paths from serving SPA HTML.

## Measurement method

The Windows control used the accepted M9.1.1 recommendation classes with direct loopback PHP and the existing Catalog listener. The Docker control used the same accepted application logic and hosted data with concurrent FPM in both services. The final Docker image uses the M9.2 application changes on that topology. Each measured runtime had its own isolated Redis state. Both read controls used the same demo identity per route, same input and priming reads. They alternated environments for matched endpoint samples.

Laravel diagnostics were enabled only for the local measurement listeners. They logged timing and counts for PHP handling, SQL, Catalog, aggregate provider calls and cache events. Browser timing records navigation and the primary response. SQL timings include PDO setup where the first statement acquires a connection. Standalone direct-connection probes and the earlier M9.1 round-trip evidence separate that component. Firebase SDK transport is outside the Laravel HTTP event listener.

Provider-dependent and rate-limited runs use smaller sample sizes. Reported tails for small runs are observed highs. The historical evidence covers different conditions and serves as context for this run.

### Runtime control findings

The three five-user control waves returned 15 successful responses on each runtime. The per-request median fell from 5.33 s on Windows to 3.56 s on Docker. The largest fell from 11.73 s to 7.48 s. Delivered throughput across these bounded waves was 0.61 versus 0.87 responses per second. The aggregate Core handler and upper tails varied with the remote database during concurrent requests. The API limits and live server scope kept the rehearsal to five concurrent requests. This is a small application workload sample.

The Docker control browser passed Firebase password sign-in and confirmed a Secure/HttpOnly session cookie and a Secure XSRF cookie. Fresh-document navigation took 7.56 s for Overview, 6.51 s to an actionable Account Details page, 6.16 s for Movie Management and 4.09 s for Movie and Genre Insights. Account Details then fetched Firebase identity methods even when no password action opened. The final browser check verifies that lookup happens on demand.

One matched route and account across operating systems can still produce a different recommendation slate when each runtime starts from its own Catalog cache. In this control, Windows and Docker produced different ordered For You signatures. The results quantify the observed runtime workloads. Ordered equivalence for the cache change is checked with the same ranking snapshot and authoritative exclusions in regression tests.

### Hosted comparisons and Frankfurt ranges

Times are in seconds. Historical values are available original laptop medians from M9.1. The Windows and Docker columns show p50 / observed p95 / maximum for the new runs. For three observations the p95 is simply the maximum. Every request in this table received HTTP 200. The Frankfurt column is a planning projection for warm DNS and Neon, 2–10 ms per unnamed PostgreSQL exchange, 10–55 ms per new database connection, 2–12 ms for internal transport and 80–250 ms for a reused Lebanon-to-Frankfurt browser round trip. Provider delays are separate. [Historical sources and placement assumptions](m9-1-performance-acceptance.md#frankfurt-performance-estimates)

The model retains 35–175 ms for Core execution and serialization and 20–130 ms for Catalog when called. Bounded local Redis reads and short Reverb publication add low single-digit to low tens of milliseconds, with a separate queue term for contention. Browser connection establishment, PHP admission queues, Neon wake-up and externally hosted processing create additional tails. The ranges model endpoint requests. A full page can require several browser trips and gates.

| Workflow | Original laptop p50 | Accepted Windows | Docker control | Docker final | n each | Final Core + Catalog SQL | Frankfurt projected |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Home Popular | 0.54 | 0.56 / 0.63 / 0.88 | 0.03 / 0.04 / 0.04 | 0.03 / 0.04 / 0.04 | 20 | 0 + 0 | 0.12–0.55 |
| Discover Upcoming | 0.53 | 0.60 / 0.60 / 0.60 | 0.04 / 0.04 / 0.04 | 0.03 / 0.03 / 0.03 | 3 | 0 + 0 | 0.12–0.55 |
| Movie search | 0.59 | 0.58 / 0.64 / 0.64 | 0.03 / 0.03 / 0.03 | 0.03 / 0.03 / 0.03 | 3 | 0 + 0 | 0.12–0.55 |
| Movie details | 1.79 | 1.16 / 3.09 / 3.30 | 0.80 / 2.93 / 2.98 | 0.70 / 1.71 / 2.51 | 20 | 0 + 1 | 0.14–0.64 |
| Movie experience | 0.56 | 0.56 / 0.57 / 0.57 | 0.03 / 0.03 / 0.03 | 0.03 / 0.03 / 0.03 | 3 | 0 + 0 | 0.12–0.55 |
| Public Community | 3.00 | 4.84 / 7.00 / 7.00 | 4.72 / 5.03 / 5.03 | 1.69 / 6.17 / 6.17 | 3 | 4 + 1 | 0.16–0.73 |
| Library Watchlist | 3.51 | 2.15 / 5.80 / 8.79 | 1.49 / 5.67 / 5.88 | 1.45 / 5.96 / 6.43 | 20 | 3 + 1 | 0.16–0.73 |
| Collections | 3.44 | 2.35 / 4.94 / 4.94 | 6.13 / 6.96 / 6.96 | 5.39 / 5.40 / 5.40 | 3 | 4 + 1 | 0.16–0.74 |
| For You | 2.51 | 1.60 / 6.78 / 8.16 | 1.60 / 3.78 / 3.85 | 0.86 / 4.76 / 8.88 | 20 | 3 + 0 warm | 0.13–0.51 |
| Popular in Your Circle | 3.09 | 2.11 / 6.18 / 8.15 | 1.57 / 7.50 / 7.80 | 0.80 / 2.81 / 5.12 | 20 | 3 + 0 warm | 0.13–0.53 |
| Movie Night detail | 4.52 | 1.27 / 1.40 / 1.40 | 0.98 / 1.06 / 1.06 | 0.98 / 1.09 / 1.09 | 3 | 6 + 0 | 0.13–0.55 |
| Group Match repeated access | 9.85 | 1.37 / 2.70 / 2.70 | 1.03 / 2.02 / 2.02 | 0.97 / 2.02 / 2.02 | 3 | 6 + 0 warm | 0.14–0.55 |
| Admin overview | — | 1.11 / 2.98 / 4.22 | 0.81 / 3.63 / 5.84 | 0.84 / 2.71 / 2.86 | 20 | 3 + 0 | 0.13–0.52 |
| Admin Movie Management | — | 1.98 / 2.96 / 2.96 | 1.43 / 1.51 / 1.51 | 4.56 / 4.80 / 4.80 | 3 | 1 + 2 | 0.16–0.72 |
| Admin Movie Insights | — | 4.01 / 4.69 / 4.69 | 2.45 / 4.08 / 4.08 | 4.10 / 5.36 / 5.36 | 3 | 3 + 1 | 0.16–0.73 |
| Admin genre analytics | — | 2.23 / 5.02 / 5.02 | 2.36 / 4.39 / 4.39 | 1.37 / 1.42 / 1.42 | 3 | 2 + 1 | 0.16–0.72 |
| Account profile bootstrap | 1.54 | 0.89 / 0.90 / 0.90 | 0.65 / 0.69 / 0.69 | 0.79 / 2.22 / 2.22 | 3 | 1 + 0 | 0.12–0.49 |
| Notifications list | 2.10 | 1.21 / 1.23 / 1.23 | 0.90 / 0.91 / 0.91 | 3.13 / 4.95 / 4.95 | 3 | 4 + 0 | 0.13–0.53 |

The observed application change from Docker control to final cut For You median wall time from 1.60 to 0.86 s and reduced median cache hits from five to four. All observed Docker control and final responses for that account had the same ordered recommendation signature. Both phases still encountered ranking misses. The largest final outlier took 8.88 s with 3.30 s in Core SQL and two Catalog calls totaling 5.46 s. A separate warm result took 4.76 s, including 4.74 s in Core SQL and no Catalog call. These cases preserve the cold ranking and remote database tails. The old preference-expiry regression has a dedicated assertion in addition to the wall-clock comparison.

The matched control shows the runtime and application changes separately. Windows to Docker control improved median Movie Details by 31%, Library by 31%, Circle by 26% and Admin Overview by 27%. Docker control to final improved For You by 46% and Circle by 49%. The five-user median improved 33% in the runtime step and another 37% in the final app step. These percentages use observed medians and include variance from hosted connections.

Circle median fell from 1.57 to 0.80 s and the sample p95 fell from 7.50 to 2.81 s. The final median path issued zero Catalog calls. The largest final request was a summary miss at 5.12 s, with 2.74 s in Core SQL and 2.35 s in Catalog. Group Match kept the one-release rule. The observed populated repeat served from its public summary cache in about one second. Expired-summary reads made one Catalog call and revalidated eligibility. The existing 7.25 s first-generation result is historical. A matched hosted first-generation measurement remains unavailable for the already released event.

Final Collections still took 5.39 s at the median, with 3.00 s in Core SQL and 2.36 s in internal Catalog time at the respective stage medians. Admin Movie Management took 4.56 s across three observations, with variable Catalog time. Its 4.56 s request spent 3.70 s in Catalog and 0.81 s in Core SQL. Admin Movie Insights took 4.10 s with 2.00 s Core SQL and 2.07 s Catalog on that request. Notifications made zero Catalog calls and its SQL timing was 3.11 s median. These small-sample regressions and the busy Library tails require follow-up measurement in the deployment topology. The traces locate the delay in remote data access and first-connection costs. For the required hosted API path, authorization and live membership checks continue to use the database.

### Paced concurrency

Each condition ran three waves. The 1-, 2- and 5-user workloads used the same fixed role and endpoint mix across runtimes. At five users the mix included For You, Movie Details, Movie Night detail, Library and the admin overview. Higher hosted concurrency was left outside this bounded rehearsal.

| Users per wave | Successful per configuration | Windows p50 / max | Docker control p50 / max | Docker final p50 / max |
| ---: | ---: | ---: | ---: | ---: |
| 1 | 3 | 1.23 / 3.35 | 0.87 / 2.34 | 3.96 / 6.13 |
| 2 | 6 | 3.73 / 10.34 | 2.21 / 7.78 | 1.96 / 2.51 |
| 5 | 15 | 5.33 / 11.73 | 3.56 / 7.48 | 2.25 / 4.03 |

The five-user final run delivered approximately 1.3 successful responses per second, versus 0.9 in the Docker control and 0.6 on Windows. The single-user final waves sampled slower PostgreSQL activity and one of the preference-pipeline misses. The serial primary read set gives the larger single-user comparison.

### Resource observations

The Docker host available to the rehearsal reported four CPUs and 6.2 GB RAM. A control snapshot with ordinary activity showed 60 MiB Core, 54 MiB Catalog, 42 MiB Reverb, 12 MiB ingress, 14 MiB Redis and 36/40 MiB for the broadcasts and sentiment workers. The snapshot totals about 259 MiB. The seven configured memory ceilings sum to 2,112 MiB and include space for more requests and Redis growth. A separate VPS inventory is required to allow for Dawrak, Docker and operating system usage. VYBE's logical Redis databases share the memory and persistence budget of its dedicated instance.

The final readiness-only snapshot totaled approximately 192 MiB. Sampled final active memory peaks by service were 66 MiB Core, 56 MiB Catalog, 43 MiB Reverb, 9 MiB ingress, 14 MiB Redis, and 36/41 MiB for the workers. Sampled Core and Catalog CPU peaks were about 8% each at these rates. Redis reported approximately 2 MiB allocated and 2.6 MiB peak before final active sampling against its 128 MiB allocation ceiling. Docker's image-size display reported 867 MB Core, 811 MB Catalog and 95 MB ingress. Shared image layers reduce the aggregate storage cost.

The private FPM status probe observed two active Core processes and a one-request maximum listen queue during the sampled serial runs. It reported zero `max children reached` events in that interval. This partial sample does not establish a safe production concurrency limit.

## Browser and administrator acceptance

Headless Chrome exercised the compiled app over local HTTPS with the existing Firebase demonstration administrator. Interactive sign-in took 6.55 s in the final run and set a Secure, HttpOnly session cookie and a Secure CSRF cookie. The browser navigated directly to all eleven administration screens. Every primary API returned HTTP 200. Times below include initial document navigation through the later of the primary API response and the first page heading. Each run sampled one visit.

| Screen | Docker control | Docker final |
| --- | ---: | ---: |
| Dashboard overview | 7.56 s | 2.94 s |
| Users | — | 4.03 s |
| Account details | 6.51 s | 2.40 s |
| Reports | — | 5.62 s |
| Report detail | — | 3.44 s |
| Reviews | — | 2.44 s |
| Audit history | — | 2.42 s |
| Movie Management | 6.16 s | 6.38 s |
| Movie metadata | — | 5.04 s |
| Movie and genre insights | 4.09 s | 4.04 s |
| Activity analytics | — | 2.43 s |

The Account Details page made zero Firebase method calls until opening the password dialog. Chrome observed one identity-method request across four successive opens. The open and closed states were exercised at 390, 768, 1,024 and 1,440 px with the loaded dialog inside the viewport and no horizontal document overflow. The first browser pass used the wrong accessible dialog name and the corrected probe passed. The smaller end-to-end differences are sensitive to database variability. In the final repeat, for example, the Account Details audit response arrived independently of the earlier page heading. The Home and ordinary account timing samples use the same hosted data as these admin screens.

The dedicated administrator and moderator both authenticated with the existing credentials. The moderator could read the reports and was denied account management. M9.1.1's hosted administrator promotion/demotion, session invalidation, audit and moderation evidence remains the live write baseline. The final real PostgreSQL and Redis focus covers access safeguards, last-administrator concurrency and durable discussion authorization. Live role changes were avoided during this rehearsal to preserve the established demo setup. [Hosted role and moderation verification](m9-1-1-performance-acceptance.md)

After removing the timing overlay, the regular production containers passed their hosted TLS preflights. Chrome confirmed real routes, secure CSRF enforcement and logout, with direct entry into the production SPA. A hashed bundle returned immutable caching, the document returned `no-cache`, and the internal Catalog path and unknown public API route returned 404. The latter returned JSON. A final Chrome session also subscribed to a private WSS channel after recreating the Core process group with discussion tracing disabled. The timed final navigations below include the first heading and successful primary request. The clocks reflect separate browser runs, some with a freshly reloaded session.

| Ordinary production page | Ready time |
| --- | ---: |
| Home | 3.20 s |
| Discover with Upcoming filter | 0.36 s |
| Title search | 3.88 s |
| Movie Details | 2.17 s |
| For You | 9.58 s |
| Watchlist | 3.05 s |
| Collections | 2.52 s |
| Following activity | 2.79 s |
| People | 3.58 s |
| Movie Night | 2.47 s |
| Notifications | 7.49 s |
| Account | 1.90 s |

In the warm SPA, the Surprise Me dialog opened in 81 ms and returning to the loaded For You view took 83 ms. The normal-runtime checks confirmed four active, verified members and the active, verified administrator and moderator in the existing private handover. The personalized results, existing released Group Match, collection and social data, and secure discussion remained usable. The private handover needed no role or credential change.

## Hosted mutations and providers

The timings below are HTTP confirmation times from final Docker against hosted Neon. Each operation used a demonstration account. Newly written watchlist, watched, Favorites, rating and follow fixtures were removed and removal succeeded. RSVP and vote repeated the same existing choices. The database counts are Core query events per request.

| Operation | Confirmation | Core SQL |
| --- | ---: | ---: |
| Watchlist add / remove | 1.69 / 0.92 s | 5 / 3 |
| Watched add / remove | 1.69 / 0.88 s | 5 / 3 |
| Favorites membership add / remove | 1.81 / 0.95 s | 7 / 4 |
| Private custom collection membership add / remove | 1.93 / 0.97 s | — |
| Rating submit / remove | 1.97 / 1.16 s | 10 / 7 |
| Follow / unfollow | 1.45 / 1.17 s | 9 / 5 |
| Repeat existing RSVP / vote | 1.48 / 1.76 s | 10 / 8 |
| Simultaneous watchlist adds on two accounts | 1.83 and 4.52 s | 5 each |

The two simultaneous adds both returned 201 and the two removals both returned 204 in 0.92–0.96 s. Ordinary additions including one Catalog movie check took 1.69–1.97 s. The custom membership was verified and removed in the normal runtime without diagnostic query counts. The server observations separate durable confirmation from optimistic UI feedback. Core query time for measured first additions was 0.86–1.20 s, with a further 0.59–0.60 s in Catalog. Warm additions and removals should be remeasured against the 1 s goal in Frankfurt. The near-region HTTP planning range for an ordinary mutation is 0.18–0.80 s with an already open browser connection and no busy database or provider miss.

| Integrated path | Final local measurement | Verified outcome |
| --- | ---: | --- |
| Groq discovery | 2.35 s | AI interpreter and Catalog movie IDs. SQL 0.59 s, outbound HTTP 1.70 s across two provider calls and one Catalog call. |
| Groq contextual | 1.18 s | AI interpreter resolved Interstellar as the reference. SQL 0.60 s, outbound HTTP 0.55 s across one provider call and two Catalog calls. |
| Groq transcription | 2.14 s | A nonempty transcript from a synthetic WAV. Groq HTTP 1.50 s. |
| Open-Meteo geocoding / weather picks | 1.32 / 2.78 s | Real city lookup and weather response. The weather path spent 2.03 s in outbound HTTP, including three provider calls and Catalog. |
| Geoapify cinema list / map cold | 1.36 / 4.50 s | The list returned separately and the map was a 258 KB PNG. External HTTP took 0.70 / 3.85 s. |
| Geoapify cinema list / map warm | 0.62 / 0.62 s | No provider calls on either repeat. Approximately 0.59 s was Core SQL on each. |
| Upcoming release calendar | 1.27 s | Calendar returned HTTP 200 for a genuine upcoming release. The tested released movie correctly returned 409. |
| Sentiment and other member reads | 0.73 s for sentiment | Existing sentiment display data, People, public and following activity, profile and notifications returned HTTP 200. |
| Avatar upload / restore | 1.29 / 1.15 s | Uploaded image was served as WebP on the canonical URL. The file digest and authenticated Redis session survived a local Redis/Core/ingress restart. The demo avatar state was restored. |

These provider checks used one sample each. The Concierge projections add the measured provider work to 0.14–0.65 s of modeled browser, Core and Catalog time. For the first cinema map, budget roughly 4.0–4.6 s with the observed provider plus similar response transfer. Warm cache reads have no external provider term. Azure display used existing data and did not issue a new external classification.

## Live secure discussion delivery

Two signed-in Chrome contexts subscribed to private rooms through actual `wss://localhost:18443`. The run sent three sequential messages in one room, two simultaneous messages in that room and two simultaneous messages across two rooms. All seven reached the peer by WebSocket and received HTTP 201. The browser observation and worker traces were joined by a hash of the existing message nonce. This is a rehearsal sample with observed ranges.

| Stage | Measured laptop range | Reading |
| --- | ---: | --- |
| Sender click to optimistic text | 4–14 ms | All seven under the 100 ms objective. |
| Click to request / request to Laravel | 5–19 / 0–2 ms | No material local ingress wait in these sends. |
| Core start to authenticated | 618–5,159 ms | Includes session and first database connection effects. |
| Authenticated to room authorization | 267–2,399 ms | Includes room and membership database work. |
| Room authorization to persistence start | 68–789 ms | Includes database work before insert. |
| Insert / insert end to commit | 69–752 / 66–1,011 ms | PostgreSQL is authoritative. |
| Commit to Redis enqueue | 4–21 ms | The queue used AOF and the configured dedicated database. |
| Enqueue to worker start | 3–1,529 ms | Serial 3–11 ms. Busy pairs observed 287 and 1,529 ms on the second item picked up. |
| Worker authorization entry to global lock acquired | 132–2,388 ms | Includes the transaction, PostgreSQL contact and any lock wait. |
| Global lock acquired to room lock acquired | 67–409 ms | Includes the room-lock query and network. |
| Room lock acquired to Reverb request | 68–603 ms | Durable revocation gate before publication. |
| Reverb request to acknowledgment / peer socket | 2–15 / approximately 0–2 ms | One socket receipt timestamp preceded HTTP acceptance by 1 ms. |
| Peer socket to peer rendering | 2–11 ms | Actual frame and DOM observation. |
| Click to sender HTTP confirmation | 1.12–9.61 s | Separate from immediate local rendering. |
| Click to peer rendering | 1.40–11.38 s | Median 6.46 s across seven sends. |

The slowest serial sample spent 9.61 s reaching sender HTTP confirmation, including 4.94 s authenticating and 2.40 s through room authorization. The same-room pair took 6.46 and 8.48 s to peer rendering. The separate-room pair took 1.40 and 1.74 s. Two peer deliveries completed in 8.48 s in the measured same-room pair and 1.74 s across rooms, approximately 0.24 and 1.15 messages per second for those bursts. Different database conditions across these small groups prevent a causal throughput or contention comparison. The global-lock interval includes round trips and does not isolate actual lock wait. The worker remained single-consumer and the durable global and room fences were preserved.

While the dedicated broadcasts worker was stopped, a new send returned 201 and the peer had no message frame. Starting the same worker delivered the saved Redis job by WSS. Refreshing the recipient also recovered the message from PostgreSQL history. The isolated safety suite and the earlier live failure trials cover delayed reservations, failed enqueue with REST catch-up, failed Reverb publication and retry, and fail-closed revocation. [Prior live failure and recovery evidence](m9-1-1-performance-acceptance.md#discussion-delivery)

The Frankfurt planning estimate is **0.16–0.79 s from click to peer** for lightly loaded Redis delivery. It assigns 80–270 ms to the two browser network legs and peer rendering, 60–320 ms to Core and PostgreSQL persistence, 2–30 ms to Redis, and 20–165 ms to worker database authorization and Reverb. Connection spikes, a busy worker or lock contention can exceed the range. These results do not establish the 500 ms objective. [Projection inputs and earlier database-queue comparison](m9-1-1-performance-acceptance.md#frankfurt-projection)

In M10, run at least 20 serial warm sends and 20 each in same-room and different-room pairs, then a bounded busy test. Record p50, p95, p99 and maximum with request identifiers, wall-clock alignment, measured browser RTT and server-to-Neon connection and statement timings. Capture PostgreSQL lock waits independently from SQL execution, Redis ready and reserved age, Reverb acknowledgment and the frame/apply split. Repeat after forced worker restart and authorized revoke/ban in an isolated one-Reverb deployment. Verify zero unauthorized delivery and REST catch-up before considering any lock or worker change.

## Deployment gates

- Verify the selected VPS has enough capacity for VYBE and Dawrak together. The runbook lists host inventory and stack caps. Confirm the actual Cloudflare route, HTTPS and public WSS under the chosen hostname in M10.
- Use authorized Google and GitHub identities and an accessible demonstration mailbox to accept live OAuth and invitation or password recovery. Use a physical microphone to accept permission, start, stop, cancellation, transcription and track release. These require operator-controlled identities or hardware.
- Isolate revocation and room-ban crash drills from the two live rehearsal instances sharing hosted data. Production retains one Reverb instance with durable, fail-closed authorization. Keep AOF persistence, backups and a restore path for its dedicated Redis and the avatar volume.
- Recheck cold For You, Collections, admin Catalog pages and Notifications with the actual VPS network path. The current traces attribute the dominant timing to Core or Catalog's remote PostgreSQL work, with an application cache-miss path in For You. The initial notification bootstrap and serialized session gates still contribute to full-page readiness. Cinema-map misses depend on the external map provider.

## Delivery scope

This milestone adds `compose.production.yml`, the HTTPS local override, `deploy/` images and configuration templates, and the restricted Docker build context. Application changes are limited to recommendation ranking and summary caches and the Account Details identity lookup. Scoped tests cover the cache behavior. The roadmap and development setup link to the deployment runbook. Earlier working-tree changes and the Windows launcher were retained. Git remained on `fix/m9-2-production-readiness` with uncommitted work, and no VPS or Dawrak changes were made.

## Automated verification

Core completed 1,612 PostgreSQL cases with 16,836 assertions and nine skips in the standard run. Its Redis, administrator race and discussion focus then passed 22 cases with 237 assertions. Catalog completed 157 PostgreSQL cases with 680 assertions and three opt-in skips, then passed all three real Redis cases with 37 assertions. Frontend passed 1,030 tests, lint, TypeScript checking and the production build. Scoped Core Pint, Compose quiet validation, Docker builds and Git whitespace checks passed.

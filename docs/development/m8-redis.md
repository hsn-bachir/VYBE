# M8.2.1 Redis integration

Windows PHP 8.5.11 had no PhpRedis extension. Both Laravel services use the same Composer-managed Predis client. Local Docker runs Redis 8.12.0 on `127.0.0.1:56379`, with a dedicated volume, a 128 MiB `maxmemory` threshold, `noeviction`, and AOF with `appendfsync always`. The container needs memory headroom for client buffers, AOF rewrites and allocator overhead. [Laravel Redis](https://laravel.com/docs/13.x/redis) · [Redis persistence](https://redis.io/docs/latest/operate/oss_and_stack/management/persistence/)

| Logical DB | Connection and role | Redis key prefix |
| --- | --- | --- |
| 1 | Core `cache`. For You results and preferences, weather and cinema results | `vybe-core:` |
| 2 | Core `sessions`. Laravel cookie-backed Sanctum sessions with a server-side TTL | `vybe-core:sessions:<epoch>:` |
| 3 | Core `coordination`. Rate limiters and Redis cache lock storage | `vybe-core:` |
| 4 | Catalog `cache`. Ordered listings, candidate pools, genres, experience and credits | `vybe-catalog:` |
| 5 | Catalog `coordination`. Detail/experience locks and TMDB/refresh cooldowns | `vybe-catalog:` |

A configured `REDIS_URL` can supply transport, host, port and credentials. The URL's path and query database cannot override the service's explicit DB allocation. Unset the URL for the local Compose setup. Predis uses the service prefix above, with Laravel's existing cache prefix further separating repository keys. Logical DBs and prefixes provide operational isolation. Limit access to the dedicated server and its administrative commands. Ordinary `php artisan cache:clear` in Redis mode clears only DB 1 or DB 4. Keep coordination databases untouched. Use individual keys for troubleshooting and preserve their expiry.

Core and Catalog use their existing bounded TTLs for disposable entries. Core weather/cinema caches expire in 10 minutes to one day. Catalog listing snapshots normally expire in 15 minutes. Credits and experience entries expire after 30 days, with separate shorter freshness windows where configured. Rate limit counters, sessions and Catalog cooldown/lock leases expire independently. The Core recommendation revision remains derived from current SQL activity, and the final response uses the existing owner-scoped recheck.

PostgreSQL retains accounts, remember tokens and session versions, collections, ratings and reviews, invitation/consent and moderation state, message and revocation records, persistent movie metadata, and both `broadcasts` and `sentiment` queues. Administrator confirmation consumption remains an atomic reservation in the existing PostgreSQL cache table for at least the configured confirmation window. Ordinary Redis cache clearing therefore cannot erase a used proof. Laravel's existing database-session deletion remains active in database compatibility mode. Every access check continues to use the durable account version. It applies to documents left behind in Redis after administrative revocation.

The Redis client has bounded timeouts and no storage fallback. Application Redis connection and server errors return a private 503 on Core and a safe 503 on Catalog. Catalog rechecks the lock owner before updating movie metadata. Already-fresh SQL metadata can still be served without contacting a provider. Reverb still uses the Core database fence and its existing PostgreSQL delivery/authorization locks. Redis exhaustion can refuse new sessions, rate-limit writes and coordination. Monitor `INFO memory`, `INFO persistence`, rejected commands, 503s and connection latency. Graceful restart reloads the AOF, including unexpired keys and acknowledged removals. For storage loss, suspected corruption or restore from a prior snapshot, pause all cooperating processes, use a new session cookie epoch and resume only after validating Redis and the database.

## Cutover and rollback

1. Stop all Core and Catalog HTTP, worker and scheduler processes and drain any in-flight refresh or queue work. Start Redis using the command below. Install the reviewed Composer locks in both services.
2. For an existing file/array-cache install, leave administrator writes paused for the configured Firebase fresh-auth window before enabling writes with the durable replay store. This lets confirmations consumed by the old process age out. Existing database-backed confirmations already occupy PostgreSQL.
3. In both ignored Laravel environment files set `CACHE_STORE=redis`, `REDIS_CLIENT=predis`, `REDIS_HOST=127.0.0.1` and `REDIS_PORT=56379`. In Core set `SESSION_DRIVER=redis` and choose a new `SESSION_COOKIE_EPOCH`. Keep both dedicated queues on `QUEUE_CONNECTION=database`. Preserve provider keys, database credentials and the session cookie base. Clear any cached Laravel configuration before checking the new configuration. Preflight validates the actual databases, eviction policy and a bounded test write.
4. Restart the cooperating processes together. Browsers reauthenticate. The encrypted session cookie name incorporates the storage driver and epoch. Old database and file cookies are outside the new namespace. Existing cache and session tables stay in place, and obsolete data is not copied.
5. For rollback, stop and drain all processes again, set both cache stores and Core's session driver to `database`, and choose an entirely new `SESSION_COOKIE_EPOCH`. Clear any cached config and restart together. If rolling back to code predating cookie epochs, give `SESSION_COOKIE` a new unique base as well. Never reuse a previously deployed cookie namespace. This also applies when restoring Redis data from backup. PostgreSQL account versions and remember-token rotations remain authoritative during rollback.

```powershell
docker compose -f compose.postgres-dev.yml up -d --wait redis
.\start.ps1 -CheckOnly
.\start.ps1 -NoBrowser
# In a second terminal
.\start.ps1 -Stop
docker compose -f compose.postgres-dev.yml exec redis redis-cli INFO memory
```

## Production

Use a dedicated private standalone instance with authenticated access, verified TLS, controlled data persistence, a memory operating margin and monitoring. Both services need the same reviewed connection endpoint. Preserve their logical databases and service prefixes. Server plans that only expose DB 0 cannot use this allocation. Protect administrative commands and back up the dedicated volume according to the operating policy. Schedule any persistence restore with a new session epoch. Keep the queue-worker, Reverb, PostgreSQL and secret management requirements from the [setup guide](setup.md#production-runtime-requirements).

## Verification

The network integration suites opt in with `VYBE_DISPOSABLE_REDIS=1` and require a dedicated instance at `127.0.0.1:56380`. CI uses dedicated service containers, preserving the SQLite, MySQL and PostgreSQL matrices. Local fault probes and load samples use independent Redis/PostgreSQL fixtures and simulated providers. These observations apply to the tested Windows workstation.

After selecting a disposable PostgreSQL database for the service, use a separate terminal with the [test environment settings](setup.md#disposable-tests).

```powershell
docker run --rm --detach --name vybe-redis-test --publish 127.0.0.1:56380:6379 redis:8.12.0-alpine
if ($LASTEXITCODE -ne 0) { throw 'Unable to start a dedicated test Redis container.' }
$env:VYBE_DISPOSABLE_REDIS = '1'
$env:REDIS_URL = ''
$env:REDIS_HOST = '127.0.0.1'
$env:REDIS_PORT = '56380'
$env:REDIS_CLIENT = 'predis'
$env:CACHE_STORE = 'redis'
$env:CACHE_PREFIX = 'vybe-redis-run-' + [guid]::NewGuid().ToString('N') + ':'
php artisan test --filter=RedisRuntimeTest
docker stop vybe-redis-test
```

Use each Laravel service as the working directory with its own disposable PostgreSQL database. Standard regression suites keep array storage unless the Redis job opts in.

The original configuration supported database-backed sessions and caches. The current development checkout had Core file/file and Catalog database caching before cutover. Only Redis and session settings in the two ignored environment files were changed. Local preflight selected Redis for both caches and Core sessions. A real HTTP CSRF bootstrap returned 204 and created one Redis session key. A subsequent ratings GET returned 200 and created two rate-limit keys. Catalog completed a write/read/delete through its default cache in DB 4. The smoke stopped the three launched application processes and left development Redis running.

Four independent PHP processes signed in a disposable Core user, authenticated the session, committed a ban, restore and role change with remember-token rotation, then rejected the original cookie with 401. The integration tests also use actual Redis storage for session TTL, logout, cookie namespace cutover and rollback, a lock raced by a second PHP process, rate limit visibility, and cache clearing with preserved peer and coordination keys. The Catalog suite proves stale fallback and a forced refresh blocked by a peer-held lock, then a successful refresh and cooldown after ordinary cache clear.

A disposable Redis restart restored live TTL keys and preserved acknowledged deletions in DBs 2, 3 and 5. With `noeviction` and a deliberately exhausted memory limit, Core's CSRF bootstrap and ratings throttle and Catalog's forced refresh all returned 503 `REDIS_UNAVAILABLE`. The persisted movie row was retained. The memory limit was restored after the test. Launcher preflight also rejected an unavailable loopback endpoint. A conflicting database in the URL path and query left all five effective database selections correct.

| Check | Passed | Skipped |
| --- | ---: | ---: |
| Full Core, SQLite | 1,489 | 79 |
| Full Core, PostgreSQL, including concurrency | 1,566 | 2 |
| Full Core, MySQL 8.0.46 | 1,512 | 56 |
| Full Catalog, SQLite | 150 | 3 |
| Full Catalog, PostgreSQL | 153 | 0 |
| Full Catalog, MySQL 8.0.46 | 153 | 0 |
| Core Redis/PostgreSQL regression, including six new Redis cases | 56 | 0 |
| Catalog Redis/PostgreSQL integration | 3 | 0 |
| Frontend Vitest | 1,017 | 0 |

The standard matrix ran before the opt-in Redis cases were added. The Core Redis regression ran 421 assertions and Catalog ran 37. The full MySQL run used disposable tmpfs data with binary logging disabled. Frontend Oxlint, TypeScript and build, scoped Pint, PowerShell parsing and Git whitespace passed. Both Composer lock audits reported zero advisories and both platform checks passed. Predis 3.8.0 was added without changing the stabilized framework package versions.

## Performance measurements

Windows, PHP 8.5.11, disposable local PostgreSQL 18 and Redis 8.12.0 with `noeviction` and AOF `always`. Timings use the Laravel HTTP kernel after application boot and connection establishment. The ratings comparison uses 20 matched requests per mode and state, with a new session and throttle key on each cold request and an existing session and throttle key on warm requests. Responses were all 111 bytes. SQL and Redis column timings are median cumulative time per request. Redis counts come from Laravel command events and exclude connection setup. Cache hits and misses are Laravel repository events and can include session reads and rate-limit state. Provider calls were faked. The earlier 110.83 ms observation was from a separate run.

| Ratings state and session/cache | Kernel median / p95 ms | SQL count / cumulative ms | Redis count / cumulative ms | Cache hits / misses |
| --- | ---: | ---: | ---: | ---: |
| cold DB/DB | 49.20 / 63.23 | 14 / 40.21 | 0 / 0.00 | 1 / 1 |
| warm DB/DB | 33.97 / 40.24 | 9 / 25.35 | 0 / 0.00 | 2 / 0 |
| cold Redis/DB | 45.92 / 50.63 | 11 / 33.29 | 2 / 3.88 | 1 / 2 |
| warm Redis/DB | 31.42 / 37.05 | 7 / 19.47 | 2 / 3.90 | 3 / 0 |
| cold DB/Redis | 30.99 / 36.50 | 4 / 15.22 | 5 / 10.89 | 1 / 1 |
| warm DB/Redis | 25.06 / 28.76 | 3 / 13.46 | 5 / 5.98 | 2 / 0 |
| cold Redis/Redis | 24.38 / 28.69 | 1 / 5.08 | 7 / 14.61 | 1 / 2 |
| warm Redis/Redis | 20.04 / 25.36 | 1 / 5.18 | 7 / 9.87 | 3 / 0 |

The representative Core workload set used 12 matched requests per configuration and authenticated existing sessions where applicable. The Home measurement covers its Popular API. Login excludes the preceding CSRF bootstrap and uses a low-cost fixture password hash. The small private fixtures include empty Watchlist, For You and Social payloads. The result applies to this fixture and does not estimate full-browser timings or provider latency.

| Core workflow | DB/DB median / p95 ms | Redis/Redis median / p95 ms | SQL count | Redis count / cumulative ms | Fake HTTP calls |
| --- | ---: | ---: | ---: | ---: | ---: |
| Legacy login | 67.29 / 71.32 | 39.81 / 45.28 | 23 → 1 | 13 / 27.05 | 0 |
| Session initialization | 19.26 / 30.16 | 16.19 / 32.66 | 4 → 2 | 2 / 4.50 | 0 |
| Home Popular | 27.21 / 33.37 | 14.33 / 23.44 | 3 → 1 | 2 / 4.36 | 1 |
| Search | 18.79 / 35.44 | 14.75 / 29.35 | 3 → 1 | 2 / 4.51 | 1 |
| Details | 21.65 / 35.53 | 14.37 / 27.96 | 3 → 1 | 2 / 4.35 | 1 |
| Watchlist | 46.00 / 58.01 | 29.78 / 39.88 | 11 → 3 | 7 / 10.18 | 0 |
| For You | 63.60 / 74.59 | 40.68 / 56.74 | 16 → 6 | 9 / 11.35 | 0 |
| Social Hub | 61.49 / 77.15 | 45.17 / 61.37 | 13 → 5 | 7 / 10.49 | 0 |
| Notifications | 51.58 / 66.48 | 38.51 / 50.34 | 12 → 4 | 7 / 12.34 | 0 |
| Movie Nights | 48.93 / 58.87 | 36.22 / 45.98 | 11 → 3 | 7 / 15.27 | 0 |
| Admin overview | 70.13 / 94.58 | 46.02 / 73.95 | 20 → 4 | 12 / 20.34 | 0 |
| Weather | 55.77 / 77.95 | 36.63 / 48.29 | 13 → 3 | 9 / 11.63 | 1 |
| Cinemas | 41.61 / 55.37 | 24.89 / 37.33 | 12 → 2 | 9 / 13.13 | 0 |

Catalog used 20 requests per condition. Cold Popular used uncached pages and one mock TMDB response each. Warm Popular made no upstream requests. Fresh details used Catalog's persisted metadata.

| Catalog workflow | DB median / p95 ms | Redis median / p95 ms | SQL count | Redis count / cumulative ms | Fake TMDB calls |
| --- | ---: | ---: | ---: | ---: | ---: |
| Cold Popular snapshot | 24.87 / 28.21 | 19.69 / 22.30 | 5 → 1 | 4 / 8.09 | 1 |
| Warm Popular snapshot | 7.95 / 8.80 | 3.56 / 4.11 | 1 → 0 | 1 / 0.85 | 0 |
| Fresh SQL-backed detail | 7.58 / 9.87 | 7.76 / 8.54 | 1 → 1 | 0 / 0.00 | 0 |

The local development smoke observed 1,828,904 bytes Redis `used_memory` and 24,502,272 bytes RSS. The benchmark instance observed 1,891,928 bytes used, 2,672,968 bytes peak and 25,149,440 bytes RSS. The configured cache accounting ceiling was 134,217,728 bytes. These fixtures give low-volume usage measurements. Track peak growth and latency under realistic load during M8.3.

Session initialization had a lower median and a higher p95 in this sample. The legacy login, numerical query counts, and Catalog cache hits measure distinct paths. Hosted PostgreSQL latency was outside the scope of the run.

## Scope and remaining acceptance

The cache audit found optional recommendation and provider cache entries in Core. Auth, access, social, notification, administrator metrics and discussion visibility resolve authoritative SQL state. The rate limiter and framework cache locks share Redis coordination across cooperating processes. Existing database queue and scheduler configuration stays on its documented operational path. No Redis queue was enabled. Catalog detail and experience share a per-movie lease and recheck freshness, cooldown and ownership under the lock. Ordered listing caches keep their existing TTL and may still perform duplicate provider work on simultaneous cold misses. The current check treats this separately from the verified detail and forced-refresh lock.

The original 30 stabilization changes are preserved on `fix/m8-integration-performance`. The combined worktree contains 45 modified tracked files and five new files. Redis changes are in `compose.postgres-dev.yml`, `start.ps1`, `scripts/local-runtime.php`, both environment templates and Composer manifests/locks, the Core and Catalog cache/database configs and bootstrap files, and the Core session config. Behavior and coverage changed in `FirebaseAdminIdentityService`, `MovieService`, `MovieExperienceService`, `TmdbClient`, the Redis runtime tests, the identity and weather fixtures, and `.github/workflows/ci.yml`. Setup, onboarding, architecture, roadmap and stabilization documentation record the rollout and recovery procedures. Existing session/cache tables are retained. Local real-provider and interactive WebSocket acceptance remain M8.3 work alongside reviewer approval and fresh CI. [M8.3 acceptance sequence](m8-stabilization.md#m83-acceptance-sequence)

# Integrated VYBE setup on Windows

Use Git, Composer, PHP 8.4.1 or newer with PDO PostgreSQL, mbstring, bcmath, XML, GD and EXIF, Node 22.12+ or a supported newer release, PostgreSQL 18 and Redis. Composer installs Predis in both services. Docker Desktop can run the two databases and dedicated Redis instance. [System architecture](../architecture/system-overview.md)

## Install and configure a local checkout

Run these commands from the repository root. The existing local environment files take precedence.

~~~powershell
docker compose -f compose.postgres-dev.yml up -d --wait
foreach ($app in 'backend', 'services/movie-catalog', 'frontend') {
    if (-not (Test-Path "$app/.env")) { Copy-Item "$app/.env.example" "$app/.env" }
}
composer --working-dir=backend install
composer --working-dir=services/movie-catalog install
npm --prefix frontend ci
~~~

For the bundled development Compose file, use DB host 127.0.0.1, username vybe_dev and password vybe_local_only in the ignored local files. Core uses port 55435 and vybe_core. Catalog uses port 55436 and vybe_movies. Keep their roles/databases independent when using native PostgreSQL. MySQL compatibility remains available via DB_CONNECTION=mysql, the local MySQL port and separate databases. Confirm DB_DATABASE and DB_URL point to your own local databases before running migrations.

| Capability | Configure in ignored environment files |
| --- | --- |
| Laravel identities and origins | Generate a distinct APP_KEY for each Laravel app if empty. Set backend APP_URL=http://localhost:8000, FRONTEND_URL=http://localhost:5173 and SANCTUM_STATEFUL_DOMAINS=localhost:5173,localhost:8000. Set Catalog APP_URL=http://localhost:8001 and frontend VITE_API_URL to the backend origin. Use the same browser hostname spelling throughout. |
| Core to Catalog and TMDB | Set backend MOVIE_CATALOG_URL to Catalog's origin, and MOVIE_CATALOG_TOKEN and Catalog CATALOG_INTERNAL_TOKEN to the same generated secret. Set TMDB_TOKEN in Catalog only. |
| Firebase | Both templates select firebase. Set backend FIREBASE_PROJECT_ID and FIREBASE_CREDENTIALS to the test project and absolute native Windows service-account path outside Git. Set frontend VITE_FIREBASE_API_KEY, AUTH_DOMAIN, PROJECT_ID and APP_ID (all prefixed VITE_FIREBASE_) for that same project. Enable Email/Password, Google and GitHub in Firebase, register the OAuth callback and authorized local domain, and point Firebase email action templates at FRONTEND_URL/auth/action. Keep OAuth client secrets in provider configuration. Legacy mode requires AUTH_IDENTITY_PROVIDER and VITE_AUTH_IDENTITY_PROVIDER both set to legacy. |
| Open-Meteo and Geoapify | Open-Meteo uses Core's configured integration and requires no key. Set GEOAPIFY_API_KEY in Core for nearby cinema search and the static map proxy. |
| Azure | Set AZURE_LANGUAGE_ENDPOINT to the HTTPS Cognitive Services endpoint, AZURE_LANGUAGE_KEY and AZURE_LANGUAGE_API_VERSION=2025-11-01 in Core. The database worker runs sentiment jobs after author consent. Without working Azure configuration, skip submitting test analyses. |
| Reverb and Echo | Set DISCUSSION_REALTIME_ENABLED=true and BROADCAST_CONNECTION=reverb, plus the database connection and broadcasts queue in DISCUSSION_BROADCAST_QUEUE_CONNECTION and DISCUSSION_BROADCAST_QUEUE. Configure REVERB_APP_ID/KEY/SECRET, the REVERB_SERVER_HOST/PORT listener and the REVERB_HOST/PORT/SCHEME publishing origin. REVERB_ALLOWED_ORIGINS takes exact lowercase hostnames such as localhost. Match the public key, host, port and scheme in VITE_REVERB_APP_KEY/HOST/PORT/SCHEME. Avoid the same queue as sentiment. |
| Redis and queues | Set CACHE_STORE=redis, REDIS_CLIENT=predis, REDIS_HOST=127.0.0.1 and REDIS_PORT=56379 in both Laravel apps. Set SESSION_DRIVER=redis and choose a fresh SESSION_COOKIE_EPOCH in Core. SESSION_DOMAIN=null, SESSION_SECURE_COOKIE=false and SESSION_SAME_SITE=lax suit same-host local HTTP. Keep QUEUE_CONNECTION=database and the existing framework tables. [Redis configuration and cutover](m8-redis.md) |
| SMTP | Set MAIL_MAILER=smtp, MAIL_SCHEME/HOST/PORT/USERNAME/PASSWORD and MAIL_FROM_ADDRESS for the chosen transport. Use a dedicated inbox for acceptance. Firebase verification/reset delivery is configured at Firebase. The local log mailer does not deliver invitations. |
| Avatars | Run Core storage:link for the public avatar disk. Preserve backend/storage/app/public across restarts and use GD/EXIF for image handling. |

Configure only public web identifiers in VITE_* variables. Keep database credentials, Firebase service-account JSON, Azure/Geoapify/TMDB keys, SMTP credentials, the internal Catalog token and Reverb secret in server configuration.

~~~powershell
Push-Location backend
php artisan key:generate # only if APP_KEY is empty
php artisan migrate
php artisan storage:link # if the public link does not already exist
Pop-Location
Push-Location services/movie-catalog
php artisan key:generate # only if APP_KEY is empty
php artisan migrate
Pop-Location
.\start.ps1 -CheckOnly
.\start.ps1 -NoBrowser
~~~

Omit -NoBrowser to open the SPA. Keep the launcher terminal open. Press Ctrl+C there or run `.\start.ps1 -Stop` from another terminal to stop the processes it started. The launcher checks the configured database connections and required tables with read-only queries, verifies Redis connectivity and writable state when enabled, and reports HTTP readiness for Core, Catalog and Vite. Optional workers start when their local configuration and database queue are ready. On Windows the launcher rejects another PHP worker that explicitly names an enabled VYBE queue, since its command line does not reliably identify its workspace. Reverb readiness is a listener check. Provider connectivity, authentication, mail delivery and WebSocket membership are separate acceptance checks. The launcher prints the directory for its local process logs and leaves infrastructure containers running.

For already migrated Neon databases, keep the existing Core and Catalog `DB_URL` values and start only the local Redis service with `docker compose -f compose.postgres-dev.yml up -d --wait redis`. Use `.\start.ps1 -CheckOnly` and `.\start.ps1` directly. Each application still serves a loopback HTTP origin. If Windows marks a reviewed copy of the launcher as downloaded, `Unblock-File -LiteralPath .\start.ps1` clears that mark for the launcher alone.

If another program owns port 8080, choose a free port for `REVERB_SERVER_PORT` and `REVERB_PORT` in Core and set the same `VITE_REVERB_PORT` in Vite. For example, the local Neon smoke test used 18080. Check that the Core and Vite public Reverb keys match and that Core has its Reverb app ID and secret before restarting.

For manual terminals, use the same ports as your environment files. Start the optional Reverb and workers only after local configuration and migrations are ready. Each worker takes its own terminal.

~~~powershell
# Repository root, separate terminals
.\scripts\serve-api.ps1 -Service core -Port 8000
.\scripts\serve-api.ps1 -Service catalog -Port 8001
npm --prefix frontend run dev -- --host localhost --port 5173 --strictPort
# backend, separate terminals
php artisan reverb:start --host=127.0.0.1 --port=8080
php artisan queue:work database --queue=broadcasts --tries=5 --timeout=12 --sleep=1
php artisan queue:work database --queue=sentiment --tries=3 --timeout=12 --sleep=1
~~~

Restart processes when configuration changes. If the Laravel app has cached stale local configuration, use config:clear in that service first. If auth or CSRF fails, check exact React/Core origins, secure-cookie settings and Sanctum stateful domains. If discussion REST works without realtime, check browser-public Reverb settings, exact origin allowlists, the listener and the dedicated broadcasts worker. Run `php artisan package:discover` in Core if dependencies were installed with Composer scripts disabled and the Reverb command is missing. [Discussion acceptance](m6.5-discussion-rooms-acceptance.md)

## Disposable tests

Normal PHP test commands use in-memory SQLite. For full PostgreSQL suites, start the isolated test containers. Export these variables in a separate PowerShell terminal and keep them out of the development shell.

~~~powershell
docker compose -p vybe-test -f compose.postgres-test.yml up -d --wait
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'pgsql'
$env:DB_URL = ''
$env:DB_HOST = '127.0.0.1'
$env:DB_USERNAME = 'vybe_test'
$env:DB_PASSWORD = 'local_test_only'
$env:DB_SSLMODE = 'disable'
$env:VYBE_DISPOSABLE_TEST_DB = '1'
$env:VYBE_LIVE_FIREBASE_ID_TOKEN = ''
$env:DB_PORT = '55433'
$env:DB_DATABASE = 'vybe_core_test'
Push-Location backend
php artisan migrate --force
php -d memory_limit=512M vendor/bin/phpunit --no-progress
Pop-Location
$env:DB_PORT = '55434'
$env:DB_DATABASE = 'vybe_movies_test'
Push-Location services/movie-catalog
php artisan migrate --force
php artisan test --compact
Pop-Location
~~~

For disposable MySQL, follow the equivalent CI database setup and use DB_CONNECTION=mysql and two loopback *_test databases. Test guards require the explicit disposable marker. The discussion concurrency tests require PostgreSQL. Some Windows PHP installations default to 128 MB, which can be too small for full Core runs. Frontend checks are npm test, npm run lint (Oxlint), npx tsc -b --noEmit and npm run build. [CI configuration](../../.github/workflows/ci.yml)

## Production runtime requirements

Use independently supervised Core HTTP, Catalog HTTP, Reverb, broadcasts and sentiment processes. Serve the built React SPA over HTTPS. Terminate WSS at the reverse proxy, configure the public Reverb key/host/scheme for Echo, enforce exact allowed origins and keep internal publish credentials server-side. Configure graceful worker stop/restart after deployments and a retry-after greater than the worker timeout. Persist Core avatar storage and use shared atomic cache, durable database queues and revocation records. Confirm the Reverb revocation topology and connection-termination path before enabling multiple realtime instances.

Assign separate PostgreSQL credentials and databases. Use verified TLS with trusted certificates, a direct migration endpoint and an explicitly reviewed pooler/connection mode for runtime. Keep Catalog and Redis on private service networks. Protect internal HTTP transport and configure HTTPS origins, CORS, CSRF and secure cookies together. Establish backups, monitored worker failures, health checks and provider acceptance before rollout. [Production Redis requirements](m8-redis.md#production)

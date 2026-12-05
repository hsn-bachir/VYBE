# VYBE production deployment runbook

Production entry is Cloudflare Tunnel → VYBE Nginx → the React production build, Core PHP-FPM or Reverb. Core calls the private Catalog HTTP origin at `http://ingress:8081` using the existing service token. The Nginx Catalog listener forwards to Catalog PHP-FPM. Core and Catalog connect separately to their existing Neon databases. Standalone Redis, avatars and workers belong to the VYBE Compose project. The existing applications have no scheduled workload requiring a cron or scheduler service.

## Local HTTPS rehearsal

Use private env files based on the production examples and reuse the configured development provider credentials. Set `VYBE_PUBLIC_HOST=localhost`, `VYBE_PUBLIC_PORT=18443`, `VYBE_ORIGIN_PORT=18443`, Core's app and frontend URLs to `https://localhost:18443`, and `SANCTUM_STATEFUL_DOMAINS=localhost:18443`. Use a distinct cookie name such as `vybe_m92_local_session`, `REVERB_ALLOWED_ORIGINS=localhost`, and dedicated Redis and avatar volumes under project `vybe-m92-local`. The hosted acceptance DSNs use the existing Core and Catalog hosts with `sslmode=verify-full`. Set `MAIL_MAILER=array` for rehearsal unless a live mailbox test is authorized. Keep the test certificate, key and provider configuration outside the checkout.

~~~sh
openssl req -x509 -newkey rsa:2048 -sha256 -nodes -days 30 -subj /CN=localhost \
  -addext subjectAltName=DNS:localhost,IP:127.0.0.1 -keyout localhost-key.pem -out localhost.pem
~~~

Set the absolute `VYBE_LOCAL_TLS_CERT` and `VYBE_LOCAL_TLS_KEY` in the private Compose env file. Use the certificate as the explicit local test CA for HTTP probes. Keep the existing Windows launcher and its services on their normal ports.

~~~sh
local_vybe() { docker compose -p vybe-m92-local --env-file /PRIVATE_LOCAL_CONFIG/compose.env -f compose.production.yml -f compose.production.local.yml "$@"; }
local_vybe config --quiet
local_vybe up -d --build --wait
local_vybe exec core php /usr/local/lib/vybe/preflight.php core
local_vybe exec catalog php /usr/local/lib/vybe/preflight.php catalog
curl --cacert /PRIVATE_LOCAL_CONFIG/localhost.pem https://localhost:18443/up
~~~

When the Windows and Docker Reverb processes both use the same hosted Core database, reserve cross-room revocation and ban drills for a disposable Core database and one Reverb instance. Each live Reverb instance serves its own sockets. In production use one instance behind the VYBE origin, as exercised by the dedicated worker.

## M10 read-only VPS preflight

Run this inventory before choosing the deployment paths, project limits or origin port. Keep the results private if they identify another service.

~~~sh
nproc
free -h
swapon --show
df -h
docker info --format '{{.NCPU}} CPUs / {{.MemTotal}} bytes'
docker ps --format '{{.Names}}	{{.Ports}}	{{.Status}}'
docker stats --no-stream
docker network ls
docker volume ls
docker system df
ss -lnt
systemctl is-active cloudflared
~~~

If cloudflared itself runs in Docker, verify its container and inspect the established tunnel through the authorized Cloudflare dashboard. Leave Dawrak's ingress rule, Redis, Compose project, volumes and networks in place. Choose an available loopback origin port. Measure available CPU, memory and disk at Dawrak's ordinary peak before placing VYBE. Initial VYBE caps sum to about 2.1 GiB for the seven running containers and allow sharing CPU. Allow additional space for Docker, image builds, operating system and Redis AOF rewrite. A constrained host can start with two Core FPM children and two Catalog children, then size from the measured application work and queueing.

## Prepare the release

1. Retrieve the already approved release in a VYBE-specific directory such as `/srv/<VYBE_RELEASE_PATH>`. Record its Git ref and image digests in the release record.
2. Create a protected configuration directory outside the checkout. Copy `deploy/compose.env.example`, `deploy/core.env.example` and `deploy/catalog.env.example` into it as `compose.env`, `core.env` and `catalog.env`. Populate the absolute private paths and the actual public hostname. Set a unique image tag. Restrict the directory and env files to the deployment operator. Make the Firebase file readable inside Core through its Compose secret mount.
3. Use each service's existing Neon role and verified TLS DSN. Choose the known direct runtime endpoints initially. Retain direct migration and backup DSNs and preserve the established application keys on upgrades. Generate any first-use application key only inside the private configuration workflow. Avoid exporting environment dumps or container configuration containing credentials.
4. Supply existing Firebase server credentials, both copies of the matching internal Catalog token, TMDB, Groq, Azure, Geoapify and SMTP settings. Configure Firebase authorized domains and the production HTTPS action URL `https://<VYBE_HOST>/auth/action`. Preserve the Firebase provider redirect URI rules and existing account mappings. The ingress build uses solely the Firebase web SDK settings and public Reverb key.
5. Check that the VYBE origin port is available. Use the VYBE-specific default Compose project or set it explicitly to `vybe-production`. Compose namespaces networks and volumes. The Docker host publishes only ingress port 8080 to the selected loopback port.

Use the operator-approved commit or tag in a new release directory. Replace each placeholder before running these commands.

~~~sh
VYBE_RELEASE=/srv/VYBE_APPROVED_RELEASE_DIRECTORY
VYBE_REPO=VYBE_APPROVED_GIT_REMOTE
VYBE_REF=VYBE_APPROVED_TAG_OR_COMMIT
git clone "$VYBE_REPO" "$VYBE_RELEASE"
cd "$VYBE_RELEASE"
git checkout --detach "$VYBE_REF"
git rev-parse HEAD
git status --short
~~~

Run the following from that release. Set `VYBE_CONFIG` to the actual private directory.

~~~sh
VYBE_CONFIG=/PRIVATE_VYBE_CONFIG
vybe() { docker compose -p vybe-production --env-file "$VYBE_CONFIG/compose.env" -f compose.production.yml "$@"; }
vybe config --quiet
vybe build
vybe run --rm --no-deps core php artisan migrate:status
vybe run --rm --no-deps catalog php artisan migrate:status
~~~

Review the pending migrations and verified backup records before making any change. Run each approved additive migration once against its owned database with direct verified TLS credentials. Pause writes for changes that require it. Run `vybe run --rm --no-deps core php artisan migrate --force` or the corresponding Catalog command only after approval. Container startup runs no migrations.

~~~sh
vybe up -d --wait
vybe exec core php /usr/local/lib/vybe/preflight.php core
vybe exec catalog php /usr/local/lib/vybe/preflight.php catalog
vybe ps
~~~

The preflight requires a successful libpq connection with `sslmode=verify-full` and a readable CA bundle, then checks required tables, runtime settings and the actual Redis database selections. Neon terminates the verified client connection at its proxy. The SQL `pg_stat_ssl` view describes the proxy's hop to PostgreSQL. Verify Catalog token pairing using an ordinary Core movie-detail request. Keep separate service credentials and independent backups. Nginx and PHP-FPM serving checks measure process readiness. An authenticated application and two-recipient discussion probe check real dependencies.

## Add the VYBE tunnel origin

Use the existing authorized tunnel configuration and add just one VYBE public-hostname rule. For a host-installed cloudflared, the rule points to `http://127.0.0.1:<VYBE_ORIGIN_PORT>`. For a containerized connector, either use a VYBE-specific shared ingress network with an explicit ingress DNS name and no host publication, or a verified connector path to the loopback-only origin. Attach only the connector and VYBE ingress to an optional shared ingress network via a reviewed deployment override. Keep PHP-FPM, Reverb management and the Catalog HTTP listener on VYBE's private application network. The existing Dawrak route keeps its original target and ordering.

Preserve the public Host header or explicitly configure the VYBE hostname. Confirm the exact Docker source address seen from cloudflared and set `VYBE_CLOUDFLARED_SOURCE` to that source before relying on `CF-Connecting-IP`. The ingress rejects other Host values. Core receives its HTTPS scheme from its private origin configuration. Nginx bounds the request size, forces private/no-store API responses and routes public WebSocket upgrades to Reverb. Cloudflare Cache Rules must bypass API, Sanctum, broadcasting, socket, avatar and SPA entry paths. Keep immutable asset caching for hashed production assets. Keep the origin inaccessible to public clients outside the tunnel.

Exercise the public site over HTTPS. Check direct SPA navigation, a JSON API 404, CSRF bootstrap, verified Firebase sign-in and sign-out, both secure cookies, public movie detail, protected Library, demo roles, a Catalog-dependent admin view, avatar retrieval and a real authenticated WebSocket upgrade. Verify a sent discussion reaches a second account. Inspect worker status and the configured persistence health before enlarging traffic. Use existing dedicated accounts and authorized mailboxes. Keep the physical-microphone check for a real headset or built-in input. Confirm consent, start, stop, cancellation, editable transcription and track release. [Cloudflare Tunnel routing](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/routing-to-tunnel/) · [Nginx WebSocket proxying](https://nginx.org/en/docs/http/websocket.html)

~~~sh
origin=https://VYBE_PUBLIC_HOSTNAME
curl --fail --proto '=https' "$origin/up"
curl --fail --proto '=https' "$origin/movies/157336"
curl -sS -D - -o /dev/null -H 'Accept: application/json' "$origin/api/v1/absent-m10-smoke"
curl -sS -D - -o /dev/null "$origin/api/internal/v1/movies/157336"
~~~

Expect 200 on health and the direct movie page, JSON 404 with private/no-store on the absent API route and 404 on the internal path. Verify a 101 upgrade for the browser request to `wss://<VYBE_HOST>/app/<PUBLIC_REVERB_KEY>` and a 200 `/broadcasting/auth` during an authorized live discussion. Check role boundaries with both demo roles and complete a real cross-browser send. Review secure and HttpOnly cookie attributes in browser storage without sharing the cookie values.

### Operator-dependent provider checks

1. Add the final hostname in Firebase Authorized Domains. Confirm the Google and GitHub provider redirect URI shown in the Firebase configuration. In a fresh browser profile, use one authorized test identity per provider. Finish username setup if prompted, confirm the VYBE session and intended role, sign out, and confirm the protected APIs require sign-in again. Repeat sign-in to confirm the same account is recovered. Switch to the other identity and confirm the previous account's Library and role are gone. Exercise connection linking through Account Connections using an approved disposable identity before relying on account recovery.
2. Use an accessible, dedicated test mailbox. From the demo administrator's session, send an invitation and resend it once. Verify both messages arrived and the latest action link reaches the expected HTTPS host and completes onboarding. Request one password reset on a dedicated account with permission to change its password. Verify delivery, link action, rejection of the prior session and sign-in with the new password. Record only timings and outcomes. Keep existing demo credentials out of mail and screenshots.
3. In Chrome on the HTTPS origin, grant microphone permission and say a short sentence in Concierge. Stop recording, confirm a transcript appears, edit it, and submit. Start again and cancel. Confirm no text was added by cancellation and the browser microphone indicator clears after stop, cancel and leaving the page. Repeat once with permission denied and confirm typed Concierge is still usable.

## Monitoring and tuning

- Inspect `vybe logs --tail=100 ingress core catalog reverb broadcasts sentiment redis`. The ingress access log uses request ID, path, HTTP status and request/upstream time. Exclude query text, bodies and authentication material from any additional instrumentation. For a bounded discussion measurement set `DISCUSSION_TRACE_LATENCY=true` and `LOG_LEVEL=info` in the private Core env, then use `vybe up -d --no-build --wait` to reload it. Restore the regular logging settings and reload after capture.
- Use `vybe exec redis redis-cli INFO memory`, `vybe exec redis redis-cli INFO persistence` and `vybe exec core php artisan queue:failed`. For queue monitoring sample ready, delayed and reserved structures for DB 6 using the application Redis prefix and `broadcasts` queue key. Inspect Core PostgreSQL sentiment queue age separately. Treat growing pending realtime revocations as an authorization incident. Follow the fail-closed recovery procedure.
- Take `docker stats --no-stream` during representative workloads. Track CPU pressure, PHP worker occupancy and per-child RSS, Neon new connections and wait time, and Redis RSS versus its container cap. Increase workers gradually after measuring remote connections and the busiest interval with Dawrak.
- Repeat the measured flows over the public hostname. Separate browser RTT, admission, PHP, database setup and round trips, Catalog, providers, Redis and Reverb. Confirm p95 plus observed maxima with warm and concurrent samples. [Redis broadcasts and recovery](setup.md#redis-broadcasts) · [PHP-FPM settings](https://www.php.net/manual/en/install.fpm.configuration.php)

## Back up and restore

Use separate direct Neon URLs held privately and verified TLS when making `pg_dump -Fc` backups. Keep distinct Core and Catalog archives and checksum manifests. Review `pg_restore --list` without publishing the archive contents. Restore each archive into a separately named disposable database on an isolated local cluster, then verify migrations and selected record counts. Keep the hosted DSNs outside the restore shell. Test the restore command against the disposable target before approving a migration.

In a protected backup directory, with the existing direct PostgreSQL connections configured as private libpq services and passwords in a protected password file, run the following with a PostgreSQL client at least as new as the server. The service names below are local aliases chosen for this procedure. Use fresh archives per release.

~~~sh
umask 077
PGSERVICE=vybe_core_direct pg_dump -Fc -f core.dump
PGSERVICE=vybe_catalog_direct pg_dump -Fc -f catalog.dump
sha256sum core.dump catalog.dump > SHA256SUMS
sha256sum -c SHA256SUMS
pg_restore --list core.dump > core.contents
pg_restore --list catalog.dump > catalog.contents
~~~

The accepted Core archive includes Neon-specific `ALTER COLUMN ... SET (pg_attver=...)` statements. For an upstream PostgreSQL restore drill, generate the pre-data SQL and remove only those column options from the disposable copy. Then restore data and post-data from the original archive. Keep the source archive and its checksum. One compatible dry-run sequence is below. Verify that `DISPOSABLE_DSN` points to the explicitly created local drill database before use.

~~~sh
pg_restore --section=pre-data --no-owner --no-privileges -f pre-data.sql CORE_ARCHIVE
sed -E '/^ALTER TABLE ONLY .* ALTER COLUMN .* SET \(pg_attver=[0-9]+\);$/d' pre-data.sql > upstream-pre-data.sql
psql -X "$DISPOSABLE_DSN" -v ON_ERROR_STOP=1 -f upstream-pre-data.sql
pg_restore --data-only --exit-on-error --no-owner --no-privileges -d "$DISPOSABLE_DSN" CORE_ARCHIVE
pg_restore --section=post-data --exit-on-error --no-owner --no-privileges -d "$DISPOSABLE_DSN" CORE_ARCHIVE
~~~

Archive the dedicated avatars volume, production environment and service identity material in protected storage. Keep the approved Git ref and image digests with those backups. To back up Redis AOF, quiesce producers and workers, record persistence health and copy the complete Redis data directory including its multipart AOF manifest. Test recovery into a separate Compose project with separate volumes before trusting any archive. PostgreSQL remains the source of truth for messages and audits. Redis recovery restores queued delivery work and sessions from the selected AOF point. A volume surviving a container restart is distinct from a volume backup and host recovery.

At the first cutover, copy existing managed avatar files from Core's `storage/app/public/avatars` into the VYBE avatar volume's `avatars/` directory. Preserve the owner and filename hierarchy. The application stores managed avatar references relative to the public origin. Use the container's `www-data` ownership for writable files and allow Nginx read access through its read-only mount. Verify an existing managed avatar before public traffic.

## Stop, update or roll back

1. Put the VYBE public origin in maintenance or remove its routing while leaving Dawrak available. Drain active HTTP requests and queue work. Keep the old database or Redis broadcasts worker available until its queue and revocation work are drained.
2. For a routine release, keep the previous approved images. Build the new tag and run migrations only when approved. Recreate Core, Catalog, ingress and workers together. Reverb reconnects clients through the existing REST catch-up path. Restart workers gracefully after any code or configuration change. Validate live dependencies before restoring tunnel traffic.
3. To stop locally use `vybe stop`. Keep VYBE volumes. For rollback, select the previous approved image tag and private settings, confirm schema compatibility, then recreate the same VYBE services and verify readiness. Handle schema incompatibility through an approved forward fix or documented isolated restore plan. Application rollback leaves durable database records in place.
4. Redis broadcast rollback switches the Core queue connection and worker command to the existing `database` broadcasts queue, with sentiment retaining its separate queue. Drain the old connection during the switch. A durable revocation fence stays authoritative throughout the change. [Broadcast cutover and recovery](setup.md#redis-broadcasts)

For the same Compose configuration and compatible schema, use the previous approved private environment and existing image digests. Set `VYBE_IMAGE_TAG` to the previous approved tag and verify the tag points to the recorded digests. Use the earlier release's Compose file if its topology differed.

~~~sh
VYBE_IMAGE_TAG=VYBE_PREVIOUS_APPROVED_TAG
export VYBE_IMAGE_TAG
vybe config --quiet
vybe up -d --no-build --wait
vybe exec core php /usr/local/lib/vybe/preflight.php core
vybe exec catalog php /usr/local/lib/vybe/preflight.php catalog
vybe ps
~~~

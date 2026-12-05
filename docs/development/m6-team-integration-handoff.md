# M6 external integrations — team integration handoff

**Branch:** `feature/m6-external-integrations`
**Target:** reviewed PR into `dev`; never merge from an uncommitted working tree.
**Scope:** M6.1 weather, M6.2 nearby cinemas, M6.3 sentiment, M6.4 calendar export and M6.5 real-time movie discussions.

## Commit and ownership map

| Slice | Local checkpoint | Runtime owner | Persistent change |
|---|---|---|---|
| M6.1 Open-Meteo weather suggestions | `5a12490` | Core + React; Catalog supplies bounded movies | None |
| M6.2 Geoapify nearby cinemas/static map | `45d59e7` | Core + React | None |
| M6.3 Azure review sentiment | `6c9695f` | Core + React + `sentiment` queue | `review_sentiments` |
| M6.4 RFC 5545 release calendar | `8b263ba` | Core + React; Catalog supplies movie detail | None |
| M6.5 Reverb discussion rooms | this feature-branch changeset | Core + React + Reverb + `broadcasts` queue | Four additive migrations; five operational/domain tables |

Catalog receives no Core user or location data. React calls only Core. Discussion rooms are movie-based and deliberately independent of unfinished M4 social and M5 Movie Night schemas.

## Nonsecret configuration names

Never copy values into documentation, chat, source or Vite variables. Keep real files ignored.

- Core/Catalog boundary: `MOVIE_CATALOG_URL`, `MOVIE_CATALOG_TOKEN`; matching Catalog `CATALOG_INTERNAL_TOKEN`.
- M6.2: server-only `GEOAPIFY_API_KEY` plus the documented bounded radius/cache settings.
- M6.3: server-only `AZURE_LANGUAGE_ENDPOINT`, `AZURE_LANGUAGE_KEY`, `AZURE_LANGUAGE_API_VERSION`; `QUEUE_CONNECTION=database`.
- Reverb Core: `BROADCAST_CONNECTION`, `DISCUSSION_REALTIME_ENABLED`, `DISCUSSION_BROADCAST_QUEUE_CONNECTION`, `DISCUSSION_BROADCAST_QUEUE`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`, `REVERB_ALLOWED_ORIGINS`.
- Reverb browser-public only: `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME`. **Never add the Reverb secret to Vite.**

Enable discussion realtime only when Core, Vite, Reverb and the worker share the same app key/host settings. Reverb 1.14 compares only the hostname parsed from the browser `Origin`; `REVERB_ALLOWED_ORIGINS` must therefore contain exact lowercase hosts such as `localhost,127.0.0.1`, never schemes, ports, paths or wildcards. Incomplete or unsafe configuration fails closed.

## Database rollout

Back up and verify the target before migration. The normal local Core target is the dedicated `127.0.0.1:55435/vybe_core`; teammates must verify their own environment and must not use shared/Neon/production data for rehearsal.

M6.5 adds, in order:

1. `discussion_rooms` — unique canonical TMDB room and status.
2. `discussion_room_members` — unique room/user membership and moderation state.
3. `discussion_messages` — bounded plain text, stable cursor and unique room/user/client nonce.
4. `discussion_realtime_revocations` migration — durable revocation fences plus singleton `discussion_realtime_delivery_locks`.

Use `php artisan migrate:status` first. On an approved verified target, deploy all new application code and migration-aware workers together, run normal additive `php artisan migrate --force`, then restart/drain old Core and queue workers. Never use `migrate:fresh`, `db:wipe`, truncation or manual fence deletion. A nonempty revocation table is a security/operations alert; recover with the bounded command after Reverb is healthy.

## Local process layout

From `backend/`, with PostgreSQL and Catalog already healthy:

```bash
php artisan reverb:start --host=127.0.0.1 --port=8080
php artisan queue:work database --queue=broadcasts --tries=5 --timeout=12 --sleep=1
php artisan queue:work database --queue=sentiment --tries=3 --timeout=12
php artisan discussion:retry-realtime-revocations --limit=100
```

Run exactly one development Reverb process and one worker per named queue. Never let a generic worker accidentally consume both queues during controlled acceptance. Start Core with its established process-only Catalog URL override if Catalog remains on port `18001`; do not rewrite `.env` solely for that port conflict.

Production requires supervised Core, Reverb and separate queue workers; HTTPS/WSS; a reverse proxy forwarding `Upgrade`/`Connection`; secure cookies; exact allowed origins; coordinated worker restarts; and monitoring of connection count, failed jobs, queue age/depth and pending revocation fences. The current single-node design intentionally has no Redis scaling dependency.

## Smoke test sequence

1. Verify Core, Catalog, frontend, PostgreSQL, queue tables and migration status.
2. Recheck M6.1 manual city selection/weather while normal For You ranking and exclusions remain unchanged.
3. Recheck M6.2 explicit city selection, cinema list, static-map fallback, attribution and Google Maps links without location persistence.
4. Recheck M6.3 with fakes by default. A live Azure request requires a new review's explicit, current-body consent; never resend historical text automatically.
5. Download one future-release `.ics`, inspect headers/content and import manually without inventing time, location or attendees.
6. With two active verified disposable local sessions, join one discussion room, send once, observe the other session without refresh, replay the nonce, disconnect/reconnect and verify ordered `after_id` catch-up.
7. Exercise mute, ban, leave, logout, hide/restore and close/reopen. A ban/logout must terminate existing sockets, reject reconnect and prevent server delivery after the revocation serialization point. Already-accepted pre-commit socket data cannot be retracted.
8. Verify room access loss removes rendered messages/drafts/private query cache. Inspect browser traffic/payloads for absence of email, Firebase UID, reasons, hidden text and credentials.
9. Check 390, 768, 1024 and 1440 px plus keyboard-only send/retry/history navigation and screen-reader announcements.

## Bounded performance test plan

Use disposable users/rooms and retain cleanup IDs. Do not benchmark against provider APIs, shared accounts or production.

- **Connections:** ramp 1 → 10 → 25 → 50 local sockets; record Reverb connections, file descriptors, CPU/memory, authentication `429`s and reconnect rate. Stop on repeated disconnects, error growth or host saturation.
- **Messages:** begin at the documented per-user/room throttle rather than bypassing it. Record REST p50/p95, database transaction time, `broadcasts` queue wait/age, delivery failure/retry count and duplicate nonce count.
- **History:** test initial 30, maximum 50, older `before_id` and reconnect `after_id`; inspect PostgreSQL plans for `discussion_messages_room_visibility_index` and stable ID ordering. Reject unbounded scans or per-message author queries.
- **Joins:** exercise simultaneous first joins for one TMDB ID and multiple users. Confirm one room, unique memberships and at most one Catalog validation race outcome.
- **Revocation:** measure fence age and termination latency during a controlled ban. A pending room fence pauses that room; a global fence pauses all discussion broadcasts. REST persistence must remain available.
- **Cleanup:** hide or retain test messages according to the approved policy, remove only explicitly disposable local accounts through existing safe flows, and never manually delete audits/fences to make metrics look clean.

## Shared-file integration risks

Likely conflicts with M4/M5 or newer `dev`: `backend/routes/api.php`, `AuthController`, `User`, `AppServiceProvider`, `bootstrap/app.php`, `frontend/src/App.tsx`, Movie Details, dependency manifests/locks and `PROJECT_ROADMAP.md`. Preserve both teams' behavior; do not resolve conflicts by taking an entire file wholesale. M6.5 must not acquire follow/block, Movie Night invitation, RSVP or voting relationships.

Before integration: commit the complete M6.5 slice locally, fetch current `origin/dev`, inspect the range/diff, coordinate shared-file ownership, then open a reviewed PR. Do not rebase/merge/push as an implicit handoff action.

## Open decisions and limitations

- Instructor confirmation that self-hosted Reverb satisfies the real-time integration requirement.
- Instructor confirmation that `.ics` satisfies Calendar Integration; direct Google/Outlook OAuth is absent.
- Production host support for persistent supervised Reverb/WSS.
- Team approval of restricted-member read behavior, moderator entry, rate limits, retention/account erasure, hidden-content access, chat reporting and admin-history UI.
- Reverb 1.14 termination is per user, not per channel; allowed rooms reconnect and catch up after a room-only revocation.
- Browser/live provider evidence must remain distinct from fakes and automated tests.

Detailed contracts and acceptance evidence live under `docs/api/` and `docs/development/m6.*-acceptance.md`.

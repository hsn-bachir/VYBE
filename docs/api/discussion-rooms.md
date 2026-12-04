# M6.5 real-time movie discussion rooms contract

**Status:** Durable Core, Reverb security infrastructure and the React/Echo client merged into `dev` in PR #44. M8.4 verified authenticated local Reverb with two isolated browser contexts. Production operations remain a release gate. [M8.4 evidence](../development/m8-4-acceptance.md)
**Requirement:** PDF item 7 / roadmap M6.5.
**Approved direction:** Laravel Reverb + Laravel Echo, authenticated presence channels, PostgreSQL persistence in Core, and one canonical room per TMDB movie.
**Approval gates:** policies marked **Team approval required** and the instructor questions at the end must be resolved before release.

## Scope and ownership

Laravel Core owns rooms, memberships, messages, moderation, authorization, REST APIs and broadcasts. The React SPA calls only Core and uses Echo only to receive server-authoritative events. Catalog remains unchanged; Core uses the existing bounded Catalog detail boundary only to validate a TMDB ID when first creating its canonical room.

The delivery is split into four phases:

1. **Phase 2 — durable backend (implemented on the feature branch):** additive schema, policies, REST join/history/send/leave/moderation APIs, audit records, throttles and tests. No browser may publish an authoritative message through a WebSocket.
2. **Phase 3 — real-time backend (implemented on the feature branch):** Reverb configuration, authenticated presence-channel authorization, three after-commit server events and durable server-side access revocation on a dedicated `broadcasts` database queue.
3. **Phase 4 — React/Echo client (implemented on the feature branch):** authenticated route and Movie Details entry, Echo lifecycle, accessible persisted history/composer, optimistic reconciliation, bounded reconnect catch-up and fail-closed private-state cleanup on access loss.
4. **Phase 5 — acceptance and operations:** production WSS/process configuration, two-browser Safari testing, responsive/accessibility checks and failure recovery.

This slice excludes arbitrary/private rooms, direct messages, attachments, reactions, typing indicators, read receipts, author edit/delete, notifications, M4 follow/block behavior and M5 Movie Night rooms. Those features must not be anticipated with speculative polymorphic schemas. A later additive association may connect a settled M5 event contract to a room.

## Persistence contract

All tables live in the Core database. IDs are internal unsigned big integers; public movie references remain positive signed-32-bit TMDB IDs. Migrations must use the repository's portable PostgreSQL/MySQL/SQLite patterns and must be tested on disposable databases.

### `discussion_rooms`

| Column | Contract |
|---|---|
| `id` | Primary key |
| `tmdb_id` | Unsigned integer-equivalent, unique, indexed; one canonical room per movie |
| `created_by` | Nullable FK to `users`, `nullOnDelete`; attribution only, never authorization |
| `status` | `open` or `closed`, default `open` |
| `closed_at` | Nullable timestamp |
| `closed_by` | Nullable FK to `users`, `nullOnDelete` |
| timestamps | Laravel `created_at`, `updated_at` |

The unique `tmdb_id` constraint, not an existence check, resolves concurrent first joins. A losing transaction reloads the canonical row.

### `discussion_room_members`

| Column | Contract |
|---|---|
| `id` | Primary key |
| `discussion_room_id` | FK, cascade on room deletion |
| `user_id` | FK, cascade on user deletion only if the team approves user hard deletion; otherwise normal retention applies |
| `status` | `active`, `muted` or `banned`, default `active` |
| `joined_at` | First/current join timestamp |
| `left_at` | Nullable voluntary-leave timestamp; active presence is not persisted here |
| `moderated_at` | Nullable timestamp |
| `moderated_by` | Nullable FK to `users`, `nullOnDelete` |
| `moderation_reason` | Nullable, maximum 1,000 characters; privileged output only |
| timestamps | Laravel timestamps |

Unique `(discussion_room_id, user_id)` prevents duplicate membership. Index `(user_id, status)` supports user-scoped access checks. Rejoining updates the existing row rather than inserting another. A user cannot self-clear `muted` or `banned`.

### `discussion_messages`

| Column | Contract |
|---|---|
| `id` | Primary key and stable cursor |
| `discussion_room_id` | FK, indexed with `id`; cascade only if an approved room-deletion feature is added |
| `user_id` | Nullable FK to `users`, `nullOnDelete`, preserving retained discussion history |
| `body` | Plain text, 1–1,000 Unicode characters after normalization |
| `client_nonce` | UUID supplied by the client for retry reconciliation |
| `visibility` | `visible` or `hidden`, default `visible` |
| `hidden_at` | Nullable timestamp |
| `hidden_by` | Nullable FK to `users`, `nullOnDelete` |
| `moderation_reason` | Nullable, maximum 1,000 characters; privileged output only |
| timestamps | Laravel timestamps; messages are ordered by `(id)` |

Unique `(discussion_room_id, user_id, client_nonce)` makes repeated submissions idempotent. Index `(discussion_room_id, visibility, id)` supports bounded visible history and reconnect queries. Message bodies are not copied to audit details or logs.

### `discussion_realtime_revocations`

This operational outbox/fence records a pending Reverb connection revocation. `scope_key` is unique and deterministic, `user_id` identifies the numeric presence user, nullable `discussion_room_id` distinguishes room-scoped from account-wide loss, and `attempts` plus `last_error_code` support safe monitoring. It stores no email, session, message, reason, IP address or credential. `user_id` intentionally has no foreign key so an account deletion cannot erase the instruction to terminate an already-open socket; the nullable room foreign key cascades because a deleted room cannot emit more events.

The same fourth migration creates the singleton `discussion_realtime_delivery_locks` operational table. Its global row and the relevant `discussion_rooms` row are PostgreSQL transaction locks, not product data. They serialize the final revocation-fence check and bounded Reverb delivery with global or room-scoped revocation commits.

**Team approval required:** retain messages indefinitely for the university slice, with moderator hiding instead of hard deletion. Automated expiry, author deletion and account-erasure behavior remain product/privacy decisions.

## Authentication and authorization

Every endpoint and channel uses the current Sanctum session, `EnsureAccountAccess`, `EnsureVerifiedAccount` and a fresh database user. Client-supplied user IDs never establish ownership.

| Actor | Discover/read room | Join/leave | Send | Presence channel | Moderate |
|---|---|---|---|---|---|
| Guest | No (`401`) | No | No | No | No |
| Active, verified user | Only after membership | Yes | Yes while active member and room open | Yes while active member | No |
| Restricted, verified user | Existing membership only | Leave only; cannot join/rejoin | No (`403 ACCOUNT_RESTRICTED`) | Existing membership only, read-only | No, even if role is moderator/admin; existing privileged route middleware returns `403 FORBIDDEN` |
| Banned/deactivated user | No (`403`) | No | No | No | No |
| Active, verified moderator | Member access; may enter any room for moderation | Yes | Yes | Yes | Hide messages, mute/ban members, close/reopen rooms |
| Active, verified administrator | Same as moderator | Yes | Yes | Yes | Same room moderation authority |

Unverified users receive the existing verification `403`. Room-banned members receive `403 ROOM_MEMBERSHIP_BANNED` and cannot read history or authorize a channel. Muted members can read and receive events but cannot send. Closed rooms are read-only to members and moderators.

**Team approval required:** restricted accounts retain read access only to rooms they had already joined; moderators may enter a room without a prior ordinary membership. These rules extend existing account semantics and need product confirmation.

## Message safety, idempotency and limits

- Accept JSON `{ "body": string, "client_nonce": UUID }`; derive user and room from the authenticated route context.
- Normalize CRLF to LF, trim surrounding whitespace and reject empty content, invalid UTF-8, NUL and unsafe C0/C1 controls except embedded LF. Store and return plain text; do not accept HTML, Markdown, links-as-rich-content or uploads.
- React renders `body` as text. API resources explicitly allowlist fields and never serialize models wholesale.
- Provisional development throttles are 10 messages/minute per user+room and 30/minute per IP, 20 joins/hour per user and 60/hour per IP, and 120 history/details requests/minute per user. **Team approval required:** final production limits.
- The first accepted nonce returns `201`; a replay by the same user in the same room returns the existing safe DTO with `200` and `meta.idempotent_replay=true`. A nonce cannot overwrite content. A replay with a different body returns `409 MESSAGE_NONCE_CONFLICT`.
- A message transaction commits before any broadcast is dispatched. Broadcast/queue failure never rolls back or deletes the message.

## REST API

All routes are under `/api/v1`, use `Cache-Control: no-store, private`, and return JSON except Laravel's normal empty `204`. Static routes must precede greedy parameters.

| Method and path | Purpose | Success |
|---|---|---|
| `POST /movies/{tmdb_id}/discussion-room/join` | Validate/create the canonical room and activate membership | `200` existing or `201` created membership with room DTO |
| `GET /discussion-rooms/{room}` | Room, current membership and connection metadata | `200` |
| `GET /discussion-rooms/{room}/messages?before_id=&after_id=&limit=` | Initial, older or reconnect history | `200`; default 30, maximum 50 |
| `GET /discussion-rooms/{room}/messages?ids[]=42&ids[]=43` | Recheck already loaded messages after reconnect | `200` with current room and visibility checks, maximum 50 distinct IDs |
| `POST /discussion-rooms/{room}/messages` | Persist an idempotent message | `201` or replay `200` |
| `DELETE /discussion-rooms/{room}/membership` | Voluntarily leave; does not erase messages | `204` |
| `PUT /admin/discussion/messages/{message}/visibility` | Hide/restore with required reason | `200` |
| `PUT /admin/discussion/rooms/{room}/members/{user}/status` | Set `active`, `muted` or `banned`, with reason for restrictions | `200` |
| `PUT /admin/discussion/rooms/{room}/status` | Close/reopen with required reason when closing | `200` |

`before_id` and `after_id` are mutually exclusive positive integers. Initial history returns the latest page in chronological order; `before_id` returns the preceding page in chronological order; `after_id` returns newer rows in ascending ID order. Responses include `meta.has_more`, `meta.next_before_id` and `meta.latest_id`. Hidden content is excluded from ordinary history; moderator views receive a tombstone and metadata, not hidden body text.

Safe room DTO:

```json
{
  "data": {
    "id": 42,
    "tmdb_id": 27205,
    "status": "open",
    "membership": { "status": "active", "can_send": true },
    "realtime": {
      "configured": false,
      "transport": null,
      "channel": null,
      "connection_state": "disabled"
    }
  }
}
```

Safe message DTO and event projection:

```json
{
  "id": 501,
  "room_id": 42,
  "visibility": "visible",
  "body": "A plain-text message",
  "client_nonce": "8c70a9d6-b683-4af9-833d-1bd5d72de688",
  "created_at": "2026-11-28T18:30:00Z",
  "author": { "id": 7, "username": "viewer", "avatar_url": null }
}
```

Never expose email, Firebase UID, credentials, session/auth fields, moderation reasons to ordinary members, or a hidden message body.

`realtime.configured` becomes true only when the operator enables discussion realtime, selects the Reverb broadcaster and supplies a complete server configuration. It is not a claim that a particular browser socket is connected: `connection_state=client_required` requires Phase 4 to report the actual Echo lifecycle. Disabled or incomplete configuration returns no channel. Errors use `{ "message": "...", "code": "STABLE_CODE", "errors": {} }` where field errors apply. Required behavior includes `401` unauthenticated; `403` unverified/account/room restriction; `404` `MOVIE_NOT_FOUND` or enumeration-safe `DISCUSSION_ROOM_NOT_FOUND`; `409` closed room or nonce conflict; `422` validation; `429` throttle with `Retry-After`; and the existing safe `503 UPSTREAM_UNAVAILABLE` Catalog translation only while validating a first room. A created room never depends on Catalog availability for history or messaging.

## Reverb contract

Channel: authenticated presence channel `discussion.room.{roomId}` through `POST /broadcasting/auth`. The authorization route uses the existing Sanctum session, account/verification checks and a dedicated 60/user/minute plus 120/IP/minute limiter. The callback reloads the user, room and membership, applies the REST account and room-ban rules, and returns only `{ id, username, avatar_url }`. Muted and restricted existing members may subscribe read-only; active moderators may subscribe without an ordinary membership. It never trusts a room, role or user supplied by the client. Allowed origins must be explicit; wildcard production origins are forbidden.

Server-authoritative events:

| Event | Payload |
|---|---|
| `.discussion.message.created` | The exact safe message DTO |
| `.discussion.message.hidden` | `{ room_id, message_id, hidden_at }`; no body |
| `.discussion.room.updated` | `{ room_id, status, updated_at }` |

Core creates explicit event DTOs and dispatches `DeliverDiscussionBroadcast`, which implements `ShouldQueueAfterCommit`, through the configured database connection on the dedicated `broadcasts` queue. Delivery retries at most three times with a 10-second job timeout. Message nonce replays do not enqueue a second created event. Queue insertion and Reverb delivery failures do not roll back the already committed REST mutation; history remains the recovery source.

Clients must not use whispers or WebSocket client events for authoritative messages, membership or moderation. Reverb is configured with `accept_client_events_from=none`; REST is the only mutation path. Hidden-message restoration requires a bounded history refresh in the initial client.

### Revoking an existing subscription

Reverb 1.14 does not expose a supported API to evict one user from only one channel. It does expose the signed Pusher-compatible `terminateUserConnections(user_id)` operation, which disconnects every Reverb connection whose authenticated presence `user_id` matches. VYBE uses that supported server operation and does not rely on a cooperative browser unsubscribe:

1. A room ban or leave creates a room-scoped revocation fence in the same transaction as the membership change. Muting does not create a fence because muted members retain read access.
2. Account ban/deactivation, verification loss, moderator read-authority loss, session-version revocation and explicit logout create an account-wide fence.
3. After commit, an idempotent job on the `broadcasts` queue asks Reverb to terminate all connections for that numeric user ID. Reconnect authorization reloads current state and rejects access that remains revoked.
4. Until termination succeeds, queued application events are dropped for the fenced room. An account-wide fence suppresses discussion broadcasts globally because a privileged user may have subscribed without a stored membership. Persistence and moderation audit records remain authoritative and unaffected.
5. On success the fence is removed. All of that user's sockets are disconnected, including sockets for rooms they may still read; the Phase 4 client reconnects to allowed rooms and catches up through REST. On failure the fence remains, bounded queue retry applies, and an operator can safely requeue it with `php artisan discussion:retry-realtime-revocations`.

This is deliberately fail closed. A pending room fence delays realtime for every participant in that room; a pending account-wide fence delays realtime for every room. REST remains available and no persisted message is lost. Presence member lists can be stale until termination completes and must never be treated as an authorization source. Deployments must restart/drain old Core and queue workers together so every broadcasting worker executes the fence check.

The delivery worker holds the global delivery row and room row locks through the last fence check and the bounded Reverb publish request. A revocation therefore commits either after an already-authorized publish finishes or before the worker checks the new fence, in which case delivery is dropped. This closes the application-side check-to-send race. It cannot retract bytes Reverb accepted before revocation committed; live acceptance must distinguish that already-accepted in-flight case from a forbidden server publish after the revocation serialization point.

## Client consistency and reconnect

1. The SPA submits REST with a newly generated nonce and adds one optimistic item keyed by that nonce.
2. The REST response replaces the optimistic item with its database ID.
3. A broadcast carrying the same ID/nonce is merged, not appended.
4. On presence subscription recovery the client checks room access and rechecks up to 250 previously loaded message IDs in batches of 50. The ID lookup accepts IDs alone. Ordinary members receive only visible messages in that room. The client redacts a previously loaded ID missing from the response and restores its body if the server returns it after a later restore. The client then requests the latest history page when it has no confirmed ID or fetches up to 20 ascending `after_id` pages of at most 50 messages. It discards requests that complete after access is lost.
5. Deduplication is by server ID first and `(author.id, client_nonce)` second. Sorting is by server ID; optimistic rows remain after confirmed rows until reconciled.
6. Reverb outage shows `reconnecting`/`updates delayed` but does not claim a persisted REST write failed. REST failure leaves the draft available for an explicit retry with the same nonce.
7. Logout, account loss, route change and component unmount leave the presence channel, cancel room queries and remove owner-scoped private cache entries.

Presence is ephemeral and advisory. Do not persist online status, IP address, heartbeat, device location or connection identifiers as product data.

## Moderation and audit

Moderation mutations require an active verified moderator/administrator and the existing privileged write semantics. Each state change and its `administrative_actions` record are written in one transaction:

- `discussion.message_hidden` / `discussion.message_restored`, target `discussion_message`;
- `discussion.member_muted` / `discussion.member_banned` / `discussion.member_restored`, target `discussion_member`;
- `discussion.room_closed` / `discussion.room_reopened`, target `discussion_room`.

Audit details contain only safe IDs and before/after states, never message bodies, email addresses, credentials, Firebase UIDs or presence data. Repeated requests that make no state change are idempotent and do not create misleading duplicate audit entries. Broadcast the safe state change only after the moderation transaction commits.

The existing reports table is review-specific. Phase 2 must not broaden it or alter teammate-owned moderation UI. **Team approval required:** whether member reporting of chat messages is required before release and whether discussion actions must appear in the existing admin history UI.

## Privacy, retention and abuse prevention

- Rooms are authenticated community surfaces, not public or search-engine-readable. Membership is explicit and is not inferred from watchlist, reviews, M4 follows or M5 invitations.
- Store the minimum durable data: room/movie reference, membership state, plain text, safe author reference and moderation metadata. Do not store presence or connection telemetry as domain data.
- Escape on output, use parameterized Eloquent queries, validate route IDs and never accept provider/service URLs from a request.
- Use bounded cursor pagination and indexed queries; no unbounded room roster/history responses.
- Application logs include IDs and safe error codes only, not message bodies. Reverb/event payloads use explicit DTOs.
- CSRF protects REST mutations; Sanctum session/channel authorization protects subscriptions. Same-site cookies remain the identity boundary; no WebSocket bearer token is stored in the browser.
- Phase 2 provides throttling, duplicate prevention, mute/ban/close controls and retained audit history. Automated toxicity scanning, attachments and cross-room spam reputation are out of scope.

## Operations and configuration boundary

The feature uses `laravel/reverb` 1.14 server-side and Laravel Echo 2.2.6 with `pusher-js` 8.6 client-side. Environment examples document names, never values:

- `DISCUSSION_REALTIME_ENABLED`, which remains false until every process is configured;
- server-only `REVERB_APP_SECRET` and Reverb application ID/key;
- `REVERB_SERVER_HOST`/`REVERB_SERVER_PORT` for the listening process, separately from public `REVERB_HOST`/`REVERB_PORT`/`REVERB_SCHEME`;
- comma-separated exact lowercase hostnames/IPs in `REVERB_ALLOWED_ORIGINS` (for example `localhost,127.0.0.1`), without schemes, ports, paths or `*`; Reverb 1.14 compares only the hostname parsed from the browser `Origin` header;
- `DISCUSSION_BROADCAST_QUEUE_CONNECTION=database` and `DISCUSSION_BROADCAST_QUEUE=broadcasts`;
- browser-safe public app key/host/port/scheme only through `VITE_*` (the secret must never be exposed);
- `BROADCAST_CONNECTION=reverb`; existing `QUEUE_CONNECTION=database` remains valid.

Local development requires Core, Vite, the dedicated Core PostgreSQL database, Reverb and one worker restricted to `broadcasts`. Catalog is needed only when the first room for a movie is created. Sentiment keeps its separate `sentiment` worker.

```bash
php artisan reverb:start --host=127.0.0.1 --port=8080
php artisan queue:work database --queue=broadcasts --tries=5 --timeout=12 --sleep=1
php artisan discussion:retry-realtime-revocations --limit=100
```

Production requires TLS/WSS, a reverse proxy that forwards `Upgrade` and `Connection` headers, an explicit HTTPS frontend origin, secure cookies, separate supervised Reverb and broadcast-worker processes, graceful coordinated `reverb:restart`/worker restart deployment procedures, pending-revocation/failed-job/queue-depth monitoring and bounded file-descriptor/connection limits. Reverb and Core must use the same application credentials. A non-empty revocation table is a security alert, not ordinary lag; do not clear it manually. Do not enable Reverb debug output where real message bodies could be logged. Single-node Phase 3 has scaling disabled and needs no Redis process; the package's optional scaling dependency does not authorize a Redis deployment. Horizontal scaling requires a separately approved design. Never use `php artisan serve` as the production WebSocket host.

The React client exposes only the public Reverb key/host/port/scheme to Vite, authenticates with cookies and CSRF against Core, models connecting/live/reconnecting/offline from Echo, deduplicates by ID/nonce, and catches up bounded `after_id` pages after recovery. It leaves the presence channel and clears rendered messages, drafts and owner-scoped private queries on logout, account loss, route change and unmount. Historical pagination never enters the live-message announcement region.

## Risks and unresolved decisions

1. **Instructor:** confirm self-hosted Reverb satisfies the PDF's real-time/third-party integration expectation.
2. **Operations:** confirm the target host supports persistent supervised processes and WSS proxying; otherwise choose an approved managed WebSocket provider before implementation.
3. **Team:** approve restricted-user history access, moderator room-entry behavior, message/join rate limits and indefinite retained history.
4. **Team/privacy:** define user/account erasure, author deletion, automated retention and whether hidden content may be viewed by privileged moderators.
5. **Team/moderation:** decide whether a member report workflow and discussion actions in the existing admin UI are release requirements.
6. **M4/M5 owners:** reserve shared route, `User`, provider, lockfile, Movie Details and auth-cache edits; do not add follows, blocks, invitations or Movie Night coupling in M6.5.
7. **Product:** decide whether reopening a room and restoring hidden messages/members are allowed in the UI; the contract permits auditable reversal but does not require controls in the first UI.
8. **Realtime operations:** live two-browser acceptance must prove Reverb's all-connections termination, reconnect rejection, fence recovery and catch-up behavior. The implemented mechanism is broader than room-targeted eviction and temporarily suppresses affected broadcasts on failure; targeted single-channel eviction is not supported by Reverb 1.14.

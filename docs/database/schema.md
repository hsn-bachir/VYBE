# Milestone 1 database schema and ownership

**Current social audit (2026-11-27):** public collection visibility, follows, activity privacy/recording/read paths and independent public-profile reviews are implemented on the unmerged social branch. M4.7 adds no schema/index change. Read-only verification on the existing local Core connection confirmed visibility/follow/activity migrations **Ran in batches 2/3/4**; no migration was repeated. Full disposable Core suites on SQLite, PostgreSQL 18.7 and MySQL 8.4.13 each passed **965 tests, 2 opt-in Firebase skips, 9,891 assertions**, including migration defaults/constraints/upgrade/down/reapply tests. No development records/volumes were modified. Prior checkpoint descriptions below are historical; [integrated audit](../development/m4.7-social-acceptance-audit.md) records current code, query plans, acceptance and deployment gates. MySQL 8.0 CI, binary-logged trigger privileges and production-like plans remain unverified. Rollback of graph/activity/visibility removes new consent/data and is not a data-preserving production undo.

## M4.6 activity privacy backend foundation (local migration applied; other deployments pending)

**Local runtime update (2026-11-27):** developer reports the existing activity-sharing migration applied to Core PostgreSQL `127.0.0.1:55435` / `vybe_core` in 88.33 ms, with direct checks of defaults, PK/FKs/cascades, kind CHECK, unique source and actor index, and both new tables initially empty. Agent read-only target/connection verification and `migrate:status` independently confirmed **batch 4, Ran**, and both tables present; no migration was repeated. Backup completion and before/after source-table counts were not evidenced. Historical no-agent-migration/pending-deployment statements below describe the original backend checkpoints; other deployments still need independent target/backup/role checks. Frontend integration adds no schema change. See [frontend audit and manual acceptance](../api/social-contracts.md#m45-m46-frontend-integration-and-final-audit).

Core-only additive migration `2026_11_27_000001_create_activity_sharing_tables.php` introduces:

| Table | Columns and constraints |
| --- | --- |
| `user_activity_settings` | `user_id` BIGINT PK/FK to users, cascade on actual deletion; non-null `share_reviews`, `share_ratings`, `share_collections` booleans DEFAULT false; nullable framework `created_at`, `updated_at` timestamps |
| `social_activities` | `id` BIGINT generated PK; non-null `user_id` FK to users, cascade on actual deletion; non-null `kind` enum/CHECK in `review`, `rating`, `collection`; non-null BIGINT `source_id`; non-null server-default `occurred_at` timestamp |

SQLite uses its native integer PK representation, PostgreSQL BIGINT and MySQL unsigned BIGINT, matching existing source PK conventions. Reviews, movie_ratings and collections use generated BIGINT IDs. `source_id` is a logical polymorphic reference, not a cross-table or cross-service FK; later writers/readers must enforce source ownership and live eligibility. No copied review body, rating, movie/collection metadata or user information is stored. No activity `updated_at`, consent epoch, counters, historical settings or backfill.

Settings PK enforces at most one row per user; a missing row means all categories disabled. Read does not insert. Activity unique index `social_activities_kind_source_id_unique` enforces one current entry per `(kind, source_id)`, independent of actor; same numeric source IDs in different kinds are distinct. `social_activities_user_id_id_index` on `(user_id, id)` supports actor-scoped future queries and actor/category purge through its leading user column. MySQL may supply its implicit FK index; no speculative additional index is added.

Laravel enum abstraction enforces kind through SQLite/PostgreSQL CHECK and MySQL native enum under existing strict SQL mode. Kind has no FK, so its constraint does not encounter the cascading-FK/CHECK conflict from M4.4. Both user FKs cascade only on actual user deletion; temporary ineligibility leaves rows intact.

Explicit category disabling atomically updates preferences and deletes only the actor's selected category rows under the actor user-row lock, with bounded transaction retries. Source records, reports and audits are retained. Enabling creates no activity and cannot resurrect revoked rows. Future transactional source writers must use that same user-row lock before reading consent and recording. Future public/feed readers must SQL-filter actor/source eligibility on every read.

Explicit sharing is approved for followers' feed **and everyone/guests on public-profile activity**; future controls must disclose this public audience. This schema began as the privacy backend foundation; transactional recording is implemented in the subsequent M4.5 slice below. That foundation checkpoint introduced no feed, public activity/review endpoint or frontend controls; those are now implemented in the subsequent social slices recorded in the integrated audit above. See [privacy contract](../api/social-contracts.md#m46-activity-privacy-backend-foundation).

Deploy this migration to the verified Core database before dependent endpoints, with a backup and role/engine checks. No Catalog migration or configuration change. No development/shared migration was run in this task. Down drops `social_activities` before `user_activity_settings`, leaving preexisting data intact but removing consent/index data; do not use rollback as a data-preserving production undo. Disposable-engine validation and remaining gates are recorded in the linked contract.

## M4.5 transactional recording invariants (same schema)

The second activity backend slice reuses the two M4.6 tables without a migration. `ActivityService` records only qualifying new visible reviews, new/meaningfully changed ratings and public custom collection creation/publication. Source IDs are actual Core Review/MovieRating/Collection PKs. Meaningful rating changes replace the index row with a new ordering ID and server occurrence time; identical repeats, review edits, collection metadata/membership changes and redundant public updates do not create/reorder activity. Withdrawal/deletion removes the actor/kind/source reference within the source transaction. Favorites and every other system key are excluded.

Recording, replacement and cleanup require the original source transaction and shared actor user-row lock, with freshly locked actor/source/consent reads. Privacy revocation uses that same lock and shared `SocialActivity::PRIVACY_SETTINGS` mapping. Missing settings remain disabled without writes. All activity/source changes commit or roll back together; no asynchronous recording or content copy. Review moderation can retain temporarily hidden references; restoration does not republish/reorder. Source reports, audits, aggregates and visibility semantics are unchanged.

Activity occurrence time is assigned by the application server for recordings (schema default remains a server-side fallback). Unique `(kind, source_id)` remains the final cardinality authority. Logical references have no polymorphic FK: future reads must SQL-check current actor/consent/source existence, ownership and source visibility, including moderation. No new schema/index, retention worker, backfill or read endpoint is added. The existing privacy migration must precede deployment of these integrations; no development migration was run. See [recording contract and verification](../api/social-contracts.md#m45-transactional-activity-recording-backend).

## M4.4 follow graph addition (backend implementation; deployment pending)

Core migration `2026_11_26_000001_create_user_follows_table.php` adds only `user_follows`: BIGINT primary key `id`, non-null `follower_id` and `followed_id` referencing Core users with cascade deletion, and non-null server-assigned `created_at`. There is no `updated_at`, cached counter, relationship status, backfill or Catalog reference. Existing users, collections and memberships are untouched.

Named constraints/indexes: `user_follows_pair_unique` on `(follower_id, followed_id)`; `user_follows_no_self` CHECK on unequal IDs; `user_follows_follower_fk` and `user_follows_followed_fk`; `user_follows_following_order` on `(follower_id, created_at, id)` and `user_follows_followers_order` on `(followed_id, created_at, id)`. SQLite declares the CHECK/FKs at table creation; PostgreSQL uses the existing additive DDL pattern. List ordering follows relationship creation time and ID descending. Counts are derived from eligible users, never stored.

**Approved MySQL exception:** MySQL prohibits referential actions on columns used in CHECK constraints ([official restriction](https://dev.mysql.com/doc/refman/8.4/en/create-table-check-constraints.html)). The developer explicitly approved equivalent database enforcement through `user_follows_no_self_insert` and `user_follows_no_self_update` BEFORE triggers, each rejecting equal IDs with SQLSTATE 45000. The literal `user_follows_no_self` CHECK remains on SQLite/PostgreSQL; cascading FKs remain on all engines. MySQL deployment needs TRIGGER privilege. SQLite and an independent disposable PostgreSQL 18 container passed 44 follow/migration tests with 924 assertions each; PostgreSQL also passed a 30-worker, five-scenario concurrency probe. Subsequent final verification on disposable MySQL 8.4.13 passed the same 44 follow/migration tests (924 assertions), 73 social regressions (1,069 assertions), both named trigger metadata checks and a 30-worker/five-scenario concurrency probe. The official test image used temporary storage, a random loopback-only port and binary logging disabled; its owned containers were removed. Full engine CI, binary-logged deployment validation and broader stress tests remain pending. Binary-logged servers can impose additional trigger-creation privilege requirements ([MySQL documentation](https://dev.mysql.com/doc/refman/8.4/en/create-trigger.html)); validate the intended deployment role/provider policy rather than changing global security settings automatically.

Temporary ineligibility preserves edges but hides them from public lists/counts. Restored eligibility restores visibility. Actual user deletion removes incoming/outgoing edges through FKs; no user-deletion endpoint or audit-retention change is added. Eligible follower/following graphs are public by approved policy; the frontend now explicitly discloses this. See [M4.4 contracts](../api/social-contracts.md#m44-followunfollow-backend).

During agent backend verification no development migration was executed. In the subsequent frontend/resume handoff, the developer confirmed that the existing local PostgreSQL Core migration was successfully applied as batch 3: table, both ordered indexes, unique pair, no-self CHECK and cascading foreign keys verified; initial relationship count zero. This is developer-performed local migration evidence, separate from disposable-engine tests. The agent did not repeat it. For other environments, validate the chosen disposable engine (including MySQL trigger privileges if applicable), verify the deployment connection and backup, and apply the migration before deploying dependent Core/frontend functionality. Rollback drops follow relationships, so it is not a data-preserving production undo.

Phase 3 PostgreSQL compatibility keeps the same two database owners and API contracts. Catalog's additive `2026_11_10_000001_expand_movie_numeric_columns.php` widens `runtime` to an unsigned MySQL integer / signed PostgreSQL integer and `tmdb_vote_count` to an unsigned MySQL bigint / signed PostgreSQL bigint. Named checks on MySQL and PostgreSQL preserve the accepted ranges (0–65535 minutes and 0–4294967295 votes). No existing movie row is removed; rollback refuses to narrow columns when values exceed the former engine-specific limits. See [the Phase 3 report](../development/neon-phase-3-report.md) for disposable test setup and verification.

Phase 2C Google/GitHub sign-in reuses `users.firebase_uid` and the existing username/email constraints. It adds no provider table or migration. Provider linking changes a Firebase identity's sign-in methods and preserves its mapped SQL user ID and relationships.

Phase 2D administrator identity operations add no migration. A newly provisioned Firebase-mode invitee has a reserved `firebase_uid`; an invitee who already owns an unlinked Firebase identity has `firebase_uid=NULL` until dual-proof acceptance. Both have `password=NULL`, `invitation_pending=true`, and no verified SQL email until one-use invitation acceptance. The existing `account_invitations` hash/expiry table and `password_session_version` support activation and revocation. Existing numeric IDs and user relationships remain intact. Provisioning failures leave a visible pending SQL reservation for authorized resend/reconciliation; no Firebase identity is deleted automatically.

Phase 2A adds nullable, unique `vybe_core.users.firebase_uid VARCHAR(128)`. Existing integer user IDs and all relationships remain unchanged. Firebase-only users have a null SQL password; neither Firebase passwords nor refresh tokens are stored in Core. The additive migration does not link existing users by email or change Catalog data. Phase 2B needs no further schema change: registration uses this UID column, trusted Firebase email and verification sync use existing `email`/`email_verified_at`, and password-reset session revocation rotates existing `password_session_version`. Explicit linking preserves existing primary keys and relationships.

**Status:** Approved schema. Core users adjustments are implemented as an additive migration. The two Laravel apps never query each other's database. M2.1 adds Core watchlist_entries/watched_movies; M2.2 adds collections/collection_movies; M2.3 adds movie_ratings with independent owner/movie uniqueness and a checked 1–5 range; M2.4 adds independent reviews with owner/movie uniqueness, spoiler flag and movie/creation ordering index. See the [M2 schema](milestone-2-schema.md) for implemented migrations and constraints.

```mermaid
erDiagram
  CORE_USERS {
    BIGINT id PK
    VARCHAR username UK
    VARCHAR email UK
    VARCHAR password "nullable"
    VARCHAR avatar_url "nullable"
    TIMESTAMP email_verified_at "nullable"
    VARCHAR remember_token "nullable"
    TIMESTAMP created_at
    TIMESTAMP updated_at
  }
  CATALOG_MOVIES {
    BIGINT id PK
    BIGINT tmdb_id UK
    VARCHAR title
    VARCHAR original_title "nullable"
    TEXT overview "nullable"
    VARCHAR poster_path "nullable"
    VARCHAR backdrop_path "nullable"
    DATE release_date "nullable"
    INT runtime "nullable; 0..65535"
    VARCHAR original_language "nullable"
    JSON genres "nullable"
    DECIMAL tmdb_rating "nullable"
    BIGINT tmdb_vote_count "nullable; 0..4294967295"
    TIMESTAMP metadata_fetched_at "nullable"
    TIMESTAMP created_at
    TIMESTAMP updated_at
  }
```

## Core — `vybe_core.users`

Implemented by the additive `2026_10_23_000001_align_users_with_auth_contract` migration; the original migration history is preserved. It checks existing names and normalized-email collisions before changing schema, and normalizes existing emails. It refuses rollback when null-password accounts exist. No social tables or personal access token tables are introduced.

The additive `2026_10_23_000002_replace_name_with_username` migration preserves existing accounts, derives deterministic lowercase usernames from legacy names, resolves collisions using IDs, adds a unique constraint and removes `name`. It refuses rollback because original names cannot be reconstructed. Back up Core before applying it to shared data.

| Column | Type / constraint |
| --- | --- |
| `id` | BIGINT unsigned, PK, auto-increment |
| `username` | VARCHAR(30) NOT NULL UNIQUE; normalized lowercase |
| `email` | VARCHAR(255) NOT NULL UNIQUE; normalize for registration/login |
| `password` | VARCHAR(255) NULL; hashes only; required in email/password registration |
| `avatar_url` | VARCHAR(2048) NULL |
| `email_verified_at` | TIMESTAMP NULL |
| `remember_token` | VARCHAR(100) NULL; never expose |
| `created_at`, `updated_at` | TIMESTAMP |

Keep standard Laravel sessions, password-reset, cache and jobs tables as actually needed by Core. Social accounts, reviews and watchlists are deferred. Never duplicate a `users` table inside Catalog.

## Catalog — `vybe_movies.movies`

| Column | Type / constraint |
| --- | --- |
| `id` | BIGINT unsigned, PK, auto-increment |
| `tmdb_id` | BIGINT unsigned, NOT NULL UNIQUE |
| `title` | VARCHAR(255) NOT NULL |
| `original_title` | VARCHAR(255) NULL |
| `overview` | TEXT NULL |
| `poster_path`, `backdrop_path` | VARCHAR(255) NULL, TMDB-relative paths |
| `release_date` | DATE NULL |
| `runtime` | MySQL INT unsigned / PostgreSQL INT NULL; checked 0–65535 minutes |
| `original_language` | VARCHAR(10) NULL |
| `genres` | JSON NULL; array of `{id, name}` objects |
| `tmdb_rating` | DECIMAL(4,2) NULL (0–10 provider range) |
| `tmdb_vote_count` | MySQL BIGINT unsigned / PostgreSQL BIGINT NULL; checked 0–4294967295 |
| `metadata_fetched_at` | TIMESTAMP NULL; only for *full detail hydration* |
| `created_at`, `updated_at` | TIMESTAMP |

The Catalog owns its framework `cache` and `jobs` tables. Its migration **must not** include the Laravel starter `users` or `password_reset_tokens` tables. Session driver can be `file` or `array` because Catalog does not authenticate browsers.

## Persistence invariants

- `tmdb_id` is the stable **external movie identifier** in all public and internal movie URLs. The DB auto-increment `id` is internal to Catalog.
- List summary updates may add fields but must not set `metadata_fetched_at`, overwrite known runtime/genres, or null out previously hydrated detail when upstream omits fields.
- Refresh full-detail only when missing/stale (7-day configurable TTL); keep provider-ordered lists in separate short-lived cache (15-minute default), keyed by page and normalized search query.
- MySQL unique constraints, not in-process existence checks, enforce duplicate prevention. Migrate each DB independently and test both on disposable MySQL instances.
- Local XAMPP may use MariaDB, whose JSON handling may differ from MySQL 8; test the exact target engine before release.

## Future cross-service associations

M2 design now specifies Core-owned user-generated records with logical TMDB IDs and no cross-database FKs. See the [proposed M2 schema and ERD](milestone-2-schema.md); no M2 migrations are introduced in M2.0.

Future review/watchlist records may reference user ID and TMDB ID as logical external identifiers. There are no cross-database foreign keys in Milestone 1; cross-service integrity needs a future contract decision.

M2.5 adds nullable users.bio through an additive migration and stores relative managed image references in existing avatar_url. No profiles table or cross-service data is added; see the [implemented M2 schema](milestone-2-schema.md).

## M5.0 Movie Night foundation (task branch)

Core adds four private event tables with existing SQL user references and logical TMDB IDs. The vote composite FK enforces same-event shortlist membership; unique keys enforce one invite per user, one nomination per movie, and one vote per user/event. Restrictive deletion preserves referenced records. PostgreSQL timezone-aware timestamps and state/range checks are included. See [schema, state machine and proposed API](../api/movie-nights.md). No Catalog schema or existing user data changes; no event endpoints are registered in M5.0.

M5.0 UTC review fix: the four Movie Night models use a shared scoped timestamp concern to write explicit UTC offsets to PostgreSQL and decode timestamp values as UTC. This includes event/RSVP and automatic audit timestamps and requires no schema or global connection changes. See the [UTC persistence contract](../api/movie-nights.md#utc-persistence-fix-m50-review).

## Social notifications

**Migration scope:** the table and index description below records the original follower-only `2026_11_28` migration. The report and Movie Night extensions described in subsequent sections are present in this checkout and extend that initial shape; read those sections for the current schema. Local application is verified below; production and other environments remain unverified.

Backend-only optional social enhancement, 2026-11-28. Additive migration: `backend/database/migrations/2026_11_28_000001_create_social_notifications_table.php`. Timestamp follows local activity migration and known Movie Night `2026_11_23_000001_create_movie_night_tables.php`; no filename conflict in the inspected live teammate tree (`7292040`). No development migration was executed during the original backend implementation stage; subsequent local application is recorded below.

| Column | Definition |
| --- | --- |
| id | Auto-increment integer primary key (SQLite INTEGER; network engines Laravel bigint ID) |
| recipient_id | Non-null user ID FK, ON DELETE CASCADE |
| actor_id | Non-null user ID FK, ON DELETE CASCADE |
| kind | Non-null varchar(32); initial follower-only stage supports `follow`; extensions below add the other kinds |
| created_at | Non-null timestamp, default CURRENT_TIMESTAMP, original event time |
| read_at | Nullable timestamp; initially null |

Unique `social_notifications_pair_kind_unique(actor_id, recipient_id, kind)`; history index `social_notifications_history(recipient_id, id)`; unread index `social_notifications_unread(recipient_id, read_at, id)`. Actor-leading unique index supports actor FK cleanup; recipient-leading indexes support ownership reads/cleanup. API bounds notification IDs to signed 64-bit and serializes strings for all engines. In the initial migration the kind column has no enum/CHECK restriction and is not a generic payload; its original writers/readers support `follow`. The subsequent extensions below add kind/source constraints and support all eight notification kinds.

No FK to a deletable follow edge, copied identity, payload, source reference, historical backfill or expiry. Unfollow/deactivation retain history. Authorized physical user deletion cascades either role; no new hard-delete action. Migration down drops notification history and is not a data-preserving undo. Upgrade/down/reapply, defaults, pair uniqueness, non-null/FK/cascade behavior are tested only on disposable databases. See [contract and boundary policy](../api/social-contracts.md#social-notifications-backend-2026-11-28) and [acceptance evidence](../development/m4.7-social-acceptance-audit.md#social-notifications-backend-2026-11-28).

**Runtime update, 2026-11-28 (developer evidence):** notification migration is Ran in batch 5 on existing local Core PostgreSQL `127.0.0.1:55435`, database `vybe_core`; Docker and Laravel table/column inspections confirmed the expected schema/constraints/indexes. Initial notification count zero; no historical backfill. This records subsequent local application after the original backend implementation stage. Frontend implementation did not repeat migrations or database inspection/writes. Pre-migration backup completion was not evidenced. See the [frontend acceptance handoff](../development/m4.7-social-acceptance-audit.md#notification-center-frontend-2026-11-28).

## Report-reviewed notification extension

2026-11-29, Phase 1. New migration `backend/database/migrations/2026_11_29_000001_add_report_source_to_social_notifications.php`; **local development application verified in batch 6** by the 2026-12-02 read-only runtime check on Core PostgreSQL `127.0.0.1:55435`, database `vybe_core`. Original `2026_11_28` migration/batch 5 is unchanged. This establishes no application in production, CI or another environment.

Changes: `actor_id` nullable (same user FK/cascade); add nullable `report_id` matching `reports.id` (network unsigned bigint/Laravel foreignId, SQLite integer), FK ON DELETE CASCADE; add `social_notifications_report_unique(report_id,recipient_id,kind)`. Retain recipient FK/cascade, `social_notifications_pair_kind_unique`, history and unread indexes and all existing row IDs/timestamps/read states. No historical closed-report backfill. No Movie Night references or JSON/source platform.

Supported shapes: follow = non-null actor/null report; report_reviewed = null actor/non-null report. PostgreSQL enforces kind and source CHECKs. SQLite rebuilds the table with a source CHECK (which also restricts kinds), recreates the existing indexes/FK behaviors and restores AUTOINCREMENT high-water even when the highest/last row was deleted. MySQL enforces kind CHECK, FKs and source uniqueness; kind/source combinations are enforced by centralized writers because cascading FK columns cannot be used in its CHECK expression. No new triggers. APIs never expose report_id.

Report deletion removes derived notifications; it does not add any report/user deletion feature. Report ownership/current closed status are independently checked by all inbox operations. Review deletion/hiding and moderator deactivation do not remove the neutral system acknowledgement. Recipient deletion retains existing notification cascade and report reporter-null behavior.

Down first refuses system, null-actor or report-bearing history without changing schema/data. With a follow-only table and quiescent writers, it removes the new FK/index/column/CHECKs and restores actor non-null; SQLite preserves row contents/sequence on down and reapply. MySQL drops the FK before the supporting index. Rollback of the older reports migration must first remove this newer dependency. Once system history exists, forward recovery is required; never silently delete notifications or invent actors. See [contract](../api/social-contracts.md#unified-notifications-phase-1-moderation) and [audit](../development/m4.7-social-acceptance-audit.md#unified-notifications-phase-1-moderation) for verification, deployment and limitations.


## Movie Night notification extension ? local application verified; other environments unverified

New additive `2026_12_02_000001_add_movie_night_sources_to_social_notifications.php` depends on `2026_11_23_000001_create_movie_night_tables.php`, `2026_11_28_000001_create_social_notifications_table.php` and `2026_11_29_000001_add_report_source_to_social_notifications.php`. Actor nullability is already supplied by the report extension; it is not redundantly changed. The backend implementation stage executed no development migration. Subsequent 2026-12-02 read-only runtime verification confirmed the local Movie Night foundation in batch 7 and this notification extension in batch 8; existing follower notifications were preserved. This local evidence does not establish production, CI or other-environment deployment. Other environments must apply the foundation before the extension, with the base notifications and report extension also present.

Add movie_nights.notification_sequence (BIGINT, non-null, default 0), and nullable notification movie_night_id / movie_night_invitation_id cascading FKs plus movie_night_event_sequence. Unique social_notifications_movie_event_unique(movie_night_id,movie_night_event_sequence,recipient_id,kind) distinguishes genuine occurrences and recipients. Add social_notifications_movie_invitation_index for invitation FK cleanup; the event-leading unique supports event cleanup. Existing recipient history/unread, lifetime follower and report-source uniqueness/FKs remain intact. No new table or copied event payload, and no backfill.

Follow/report rows require all three Movie Night source fields null. Movie Night rows require null actor/report, an event and positive sequence; invitation and both RSVP kinds additionally require an invitation, while cancellation/reschedule/winner kinds do not. SQLite/PostgreSQL enforce kind/source CHECKs; MySQL enforces kind/FK/unique and relies on explicit centralized writer guards plus fail-closed source read predicates for source combinations. No unsupported cascading-FK CHECK or new trigger. Invitation/event matching and recipient authorization are also checked by SQL readers. Event/invitation physical deletion cascades derived notifications without weakening existing restrictive domain FKs or introducing deletion actions.

SQLite upgrade/down rebuilds preserve existing rows, keys, read state and AUTOINCREMENT high-water. Down refuses event history before DDL, removes new FKs before supporting indexes/columns on network engines, and restores the report/follow-only constraints. Once event history exists use forward recovery; this is not a concurrent/data-preserving production undo. Historical rollback tests remove the new dependent migration first. See [backend verification and exact inventory](../development/m5-movie-night-notifications-backend.md).

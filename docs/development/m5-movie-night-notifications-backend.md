# M5 Movie Night notifications ? backend verification and handoff

Backend-only stage on feature/m4-social-discovery, inherited HEAD fc7279f, 2026-12-02. No frontend implementation, development migration, commit/push/branch/PR action or live acceptance is performed. Review hidden/restored notifications remain a separate outstanding M7 task.

## Lock audit before implementation

| Operation | Verified order and disposition |
| --- | --- |
| Follow creation/removal | FollowService locks the complete actor/target user pair individually in ascending ID order, then AccountAccess, then relationship/notification work. Production file unchanged. |
| Report resolve/dismiss | ModerationService discovers reporter, locks moderator/reporter individually in ascending order, then fresh actor authorization, existing review/report locks and atomic notification creation. Production file unchanged. |
| Individual/bulk notification read | Fresh recipient user lock, then ownership/source-filtered update; no later application user lock. Production locking protocol unchanged. |
| Invitation creation | Previously actor -> event -> target. Now discover outside transaction, lock complete sorted actor/target set before AccountAccess, then original event/target checks (target lock reentrant). |
| RSVP | Sorted actor/host prelocks before AccountAccess -> event -> own invitation; record only inside genuine status-change branch; decline vote removal remains atomic. |
| Cancellation/rescheduling/finalization | Discover potential recipients outside transaction, sorted actor/recipient prelocks before AccountAccess -> event -> fresh child/domain checks. Parent event remains serialization point. |
| Non-notifying create/vote/shortlist and metadata-only edits | Existing actor/domain protocol retained; no added recipient fan-out locks. |

Discovery must precede the transaction: the first native MySQL race reproduced stale consistent reads when discovery pinned a repeatable-read snapshot before waiting for locks. Final implementation does not change global or transaction isolation. Fresh locking reads under the parent recompute the cohort. A newly required, unplanned recipient yields a safe 409 and rolls back the whole mutation; no late user lock or silently omitted delivery. Existing three-attempt DB deadlock retries remain. Invitation limit 200 bounds prelocks/fan-out; arbitrary SQL, future lock paths and production-load deadlock freedom are not proven.

## Events, atomicity, idempotency and privacy

Six source hooks: successful invitation -> invitee; genuine accept/decline -> host; finalization -> accepted invitees; scheduled cancellation/changed UTC starts_at -> pending and accepted invitees. Acting host, declined fan-out recipients and ineligible recipients are excluded. Restricted verified/non-pending recipients can receive/read. Identical RSVP, metadata/timezone-only edits, unchanged instants, failed/repeated mutations do not notify. Multiple events, repeated real RSVP toggles and reschedules remain distinct.

Every qualifying occurrence increments a counter under the event lock; source/counter/ordinary bounded bulk insert share one transaction. No insert-ignore masking, queue, provider call or new notification system. Internal counter updates do not touch event updated_at for invitation/RSVP mutations. Explicit writer guards enforce actor/source/status/shape on all engines. All/history/count/read share live SQL source/recipient predicates; source-event mismatches are hidden. Winner access requires current accepted membership. Existing follower/report DTOs and behavior remain intact.

New DTO exposes only notification id/kind/timestamps and current movie_night id/title/starts_at/timezone/status/can_view_details. No raw models, location, URL, votes, winner details, actor identity, report/invitation source IDs or copied payload. System includes all six kinds; Social stays follow; count/read-all/boundary remain global. Frontend is deliberately untouched and its existing unsupported-kind notice is the interim behavior, not full Movie Night rendering.

## Migration sequence and deployment

Chronological relevant order:

1. 2026_11_23_000001_create_movie_night_tables.php
2. 2026_11_25_000001_add_visibility_to_collections.php (existing unrelated dependency chronology)
3. 2026_11_26_000001_create_user_follows_table.php
4. 2026_11_27_000001_create_activity_sharing_tables.php
5. 2026_11_28_000001_create_social_notifications_table.php
6. 2026_11_29_000001_add_report_source_to_social_notifications.php
7. NEW 2026_12_02_000001_add_movie_night_sources_to_social_notifications.php

Existing actor_id nullability was verified directly through read-only development metadata (YES) before production edits; the report migration already supplies it. The new migration adds no redundant actor alteration. It adds the parent counter and nullable event/invitation/sequence references, cascading source FKs, event-occurrence recipient/kind uniqueness and invitation cleanup index. Existing follower/report uniques and recipient history/unread indexes remain. Actor/report are null for Movie Night rows, so existing pair uniqueness cannot suppress distinct events. Source invitation/event matching is enforced by writers/readers. SQLite/PostgreSQL source/kind CHECKs are extended; MySQL uses supported-kind CHECK plus FKs/uniqueness and explicit writer/read source checks, not an unsupported cascading-FK CHECK. No new trigger.

SQLite rebuild preserves old rows/read state/indexes/IDs and AUTOINCREMENT high-water. Upgrade/down/reapply and legacy tests exercise reverse dependency order. Down refuses event history before DDL; use forward recovery once history exists. No historical backfill, source deletion feature or weakening of existing restrictive Movie Night domain FKs.

No development migration is executed. Verify foundation/dependencies, intended target and backup under operator policy; quiesce writers, apply approved schema first, deploy compatible backend/frontend together, reload old tabs and resume actions. Source/runtime dependency verification must be repeated before deployment. This backend working tree must not be advertised as a deployed complete feature or served against an old schema.

## Verification evidence

Final focused PostgreSQL 18.7 and MySQL 8.4.13: 124 passed, 1,170 assertions on EACH, zero failures/skips. Includes all new cases and existing notification/migration/concurrency/rollback regressions. Ten new independent-process cases cover duplicate invitations/RSVPs, opposing roles, cancel/finalize, reschedule/cancel, reschedule/finalize, accept/finalize, bulk-first producer, lower uncommitted delivery versus a higher other-recipient commit/observed bulk boundary, and Movie Night/follow/report writers sharing a recipient. Existing 13 network notification writer cases also run. SQLite skips independent-process tests explicitly.

New SQLite functional/migration/performance tests: 32 passed, 216 assertions. All 18 changed/new PHP files pass syntax and targeted Pint. Domain statement assertions on a 150-row Movie Night notification fixture: unread 2, history 3, individual read 3, bulk read 2, with no provider requests. These are test fixtures/query budgets, not production latency or load evidence.

Commands: php -d extension=gd -d extension=exif vendor/phpunit/phpunit/phpunit from backend. SQLite process-only APP_ENV=testing, DB_CONNECTION=sqlite, DB_DATABASE=:memory:, empty DB_URL, array cache/session/mail and sync queue. Network runs use fresh task-labeled loopback/tmpfs PostgreSQL 18.7/MySQL 8.4.13 containers, verified vybe_core_test identities, VYBE_DISPOSABLE_TEST_DB=1 and generated process-only credentials. Temporary inherited pdo_pgsql INI supports existing Movie Night child workers without changing permanent php.ini. MySQL test binary logging is disabled for the inherited follow triggers. No development container/volume/data is altered. Network harness is temporary and outside Git.

Initial new-test probes found a PHP test-helper method-name collision, request-body fixtures incorrectly using JSON for body-free APIs, and an account-state fixture needing forceFill. Native races exposed the MySQL snapshot defect and a new concurrency test that wrongly assumed finalization must win rather than safely conflict on an expanded cohort. Fixes preserve production authorization, historical test assertions and source rollback semantics; final focused results supersede those intermediate failures.

Final full Core regression results (1,486 total on each engine):

| Engine | Passed | Skipped | Failed | Assertions |
| --- | ---: | ---: | ---: | ---: |
| SQLite :memory: | 1,409 | 77 | 0 | 14,821 |
| PostgreSQL 18.7 | 1,484 | 2 | 0 | 15,688 |
| MySQL 8.4.13 | 1,432 | 54 | 0 | 15,112 |

Two skips are existing opt-in live Firebase cases. SQLite additionally skips 52 inherited PostgreSQL-specific Movie Night cases and 23 independent notification writer cases (13 inherited, 10 new). MySQL additionally skips the 52 PostgreSQL-specific Movie Night cases. PostgreSQL runs those inherited domain/concurrency cases. No concurrency claim is based on SQLite. New focused SQLite cases: 32 passed/216 assertions; focused PostgreSQL and MySQL integration/regression suites: 124 passed/1,170 assertions each. All final suites exit zero.

PHP syntax and targeted Pint pass all 18 changed/new PHP files. Git whitespace, changed/new-file marker checks and local documentation destinations pass. No dependencies/configuration/frontend/route changes, staging or Git history actions. All task-owned disposable containers are removed; permanent development containers and volumes remain preserved. Full frontend tests/build are not rerun because this approved stage changes no frontend files. Manual/browser/provider, deployment, CI and production-load gates remain open.

## Remaining gates

Frontend types/messages/navigation/System rendering are a separate next approval; no polling change is implemented here. No browser/manual/provider/deployment/CI acceptance is claimed, and M4.7 remains open. MySQL 8.0 CI/binary-logged deployment trigger privileges, representative 200-recipient contention/load and future lock paths remain unverified. Review hidden/restored notifications remain outstanding M7 work.

## Exact changed-file inventory

```text
PROJECT_ROADMAP.md
backend/app/Http/Resources/SocialNotificationResource.php
backend/app/Models/MovieNight.php
backend/app/Models/SocialNotification.php
backend/app/Services/MovieNights/MovieNightInvitationService.php
backend/app/Services/MovieNights/MovieNightNotificationService.php
backend/app/Services/MovieNights/MovieNightService.php
backend/app/Services/MovieNights/MovieNightTransitions.php
backend/app/Services/SocialNotificationService.php
backend/database/migrations/2026_12_02_000001_add_movie_night_sources_to_social_notifications.php
backend/tests/Feature/CoreMigrationRollbackTest.php
backend/tests/Feature/MovieNightFoundationTest.php
backend/tests/Feature/MovieNightNotificationConcurrencyTest.php
backend/tests/Feature/MovieNightNotificationMigrationTest.php
backend/tests/Feature/MovieNightNotificationPerformanceTest.php
backend/tests/Feature/MovieNightNotificationsTest.php
backend/tests/Feature/ReportNotificationMigrationTest.php
backend/tests/Feature/SocialNotificationMigrationTest.php
backend/tests/Support/movie-night-notification-writer.php
docs/api/movie-nights.md
docs/api/social-contracts.md
docs/architecture/backend.md
docs/database/schema.md
docs/development/m4.7-social-acceptance-audit.md
docs/development/m5-movie-night-notifications-backend.md
```

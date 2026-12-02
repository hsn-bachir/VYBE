# M5 Movie Night notification center frontend verification

2026-12-02. Branch feature/m4-social-discovery, inherited HEAD fc7279f. Existing unstaged backend work is intentional and preserved. This stage changes frontend integration and scoped documentation only. No migrations, backend edits, credentials/dependencies, staging, commits, pushes, branch changes or PR actions.

## Inspected backend contract

The actual SocialNotificationResource and MovieNightNotificationService::KINDS define exactly movie_night_invitation, movie_night_invitation_accepted, movie_night_invitation_declined, movie_night_winner_selected, movie_night_cancelled and movie_night_rescheduled. Common fields are string id, kind, created_at and nullable read_at. Movie Night data is exactly id/title/starts_at/timezone/status/can_view_details. No actor, invitation ID, location, meeting URL, votes or winner data is required or exposed. Existing follow/report projections remain unchanged. No incompatible contract was found; numeric event IDs are accepted only within existing JavaScript-safe Movie Night route limits.

## Exact frontend-stage inventory

| File | Purpose |
| --- | --- |
| frontend/src/features/notifications/types/notification.types.ts | Six-kind discriminated union and minimal event type |
| frontend/src/features/notifications/api/notificationsApi.ts | Validate/project event rows, discard private extras and classify as System |
| frontend/src/features/notifications/components/NotificationList.tsx | Six title-based messages, calendar icon using existing styles, guarded route activation and existing read controls |
| frontend/src/features/notifications/hooks/notificationNavigation.ts | Fixed validated destinations, exact-session/capability check and reuse of Movie Night cache/generation purge |
| frontend/src/features/notifications/tests/MovieNightNotifications.test.tsx | 39 focused projection/render/navigation/cache/session/read cases |
| PROJECT_ROADMAP.md | Implementation and actual verification status |
| docs/api/social-contracts.md | Exact frontend projection/navigation/cache contract |
| docs/architecture/frontend.md | Existing-center and Movie Night cache integration |
| docs/development/m4.7-social-acceptance-audit.md | Scoped handoff with acceptance still open |
| docs/development/m5-movie-night-notifications-frontend.md | This report/inventory/checklist |

These ten paths are this frontend stage's inventory, not the entire combined unstaged backend/frontend contribution. Backend source/test/migration fingerprints were captured before work and compared afterward; preservation results are recorded below. The backend verification report is left unchanged as its historical stage evidence.

## Implementation and cache semantics

Typed API projection preserves string notification IDs and all common timestamp/read semantics. It validates known Movie Night projections and rejects malformed/missing objects through the existing recoverable list error. Unknown future kinds retain the existing notice and raw-cursor handling. Private extra fields/arbitrary URLs are discarded. Titles render as escaped text. System accepts report_reviewed plus all six Movie Night kinds; Social stays follow.

Actual messages: invited to the current title; an invitee accepted/declined the invitation to the current title; a movie was selected for the current title; current title was cancelled; schedule for the current title changed. No private actor identity or winner metadata is invented.

can_view_details alone selects /movie-nights/:id or /movie-nights?view=invitations. Normal same-tab activation validates the notification/event identifiers and exact originating session/current capability, then calls existing purgeNight for that viewer/event. It clears mixed list/inbox projections, advances existing generation guards and clears obsolete event mutation/confirmation state before routing. Unrelated viewer/event caches and notification state are retained. Late reads ignoring cancellation fail their existing generation guard. Modified/new-tab links use the fixed validated href and a fresh app cache. Ctrl/Cmd primary-click activation also submits the existing guarded read operation for unread, non-busy rows from the originating session, without preventing native navigation or routing the current tab. Read state is confirmed only after the server response. A later deleted/inaccessible event is handled by the existing Movie Night destination authorization/error UI; no speculative access or additional pre-navigation API call is introduced.

Individual reads and global bulk reads use the existing mutation/CSRF/confirmed-204 pipeline without optimistic timestamps/count changes. Dropdown closing, history/category pagination, single 30-second polling, visibility/offline/focus behavior, Retry-After and account-switch cancellation are unchanged. No new CSS/layout, route, dependency, backend API or polling mechanism.

## Original frontend-stage verification

| Command | Result |
| --- | --- |
| npm test -- --reporter=dot src/features/notifications/tests | 97 passed / 4 files; existing 58 preserved plus 39 new |
| npm test -- --reporter=dot | 963 passed / 42 files; prior 924-test baseline preserved |
| npm run lint | Passed (repository oxlint command) |
| npx tsc -b --noEmit | Passed |
| npm run build | Passed; generated dist remains ignored |
| git diff --check | Passed |

The initial TypeScript check caught new test fixtures passing null to storeAuthenticatedUser, whose contract requires User. Tests now simulate logout through the actual null auth state before storing a replacement user; production auth hooks are unchanged. Final checks supersede that intermediate failure. Evidence is unit/adapter/static markup/query-helper execution, not DOM click or live browser evidence.

## Remaining acceptance and deployment

The original frontend stage did not apply migrations or use authenticated development-data requests. Subsequent read-only runtime verification on 2026-12-02 confirmed local Core PostgreSQL `127.0.0.1:55435`, database `vybe_core`: social notifications batch 5, report extension batch 6, Movie Night foundation batch 7 and Movie Night notification extension batch 8. Existing follower notifications were preserved. This correction executes no migrations and establishes no migration application in production, CI or another environment. Before rollout elsewhere, verify the target and backup, apply the Movie Night foundation before the notification extension with the base/report dependencies present, deploy compatible schema/backend/frontend and reload old tabs. No final deployment/CI/M4.7 sign-off is claimed.

The developer subsequently confirmed the seven event scenarios plus read states, categories, account switching/isolation, restricted/inaccessible navigation, responsive layouts and keyboard accessibility in the final release instruction. See the [authoritative release acceptance record](m4.7-social-acceptance-audit.md#final-release-preparation-and-developer-acceptance-2026-12-02). This is developer evidence, not Codex browser automation. The checklist below is retained as the original handoff test plan; it does not override that later confirmation. Report-reviewed manual acceptance, CI and production deployment remain unverified:

- Extend the developer-tested seven event scenarios with report-reviewed delivery/presentation and category/read-state checks.
- Check host/accepted detail navigation versus pending/declined Invitations navigation, including back/refresh and a deleted/inaccessible event.
- Verify recent dropdown, unread badge (including 99+), individual/global bulk reads, All/Social/System and older/newest history.
- Test failed reads, Retry-After, offline/hidden/focus recovery, account replacement and stale cached private details.
- Verify keyboard activation, focus/dismissal, title wrapping and no horizontal overflow at 390/768/1024/1440/1920 px, with bell closed/open and history visible.
- Recheck follower/report wording and links and existing Movie Night controls.

The original frontend stage did not resume Computer Use. The later acceptance audit observed an authenticated bell but stopped interaction after user input and window minimization; no responsive, keyboard or cross-account browser acceptance was established. Review hidden/restored notifications remain a separate outstanding M7 task.

## Final preservation check

All captured backend file fingerprints remain identical to the frontend-stage starting state, including intentional unstaged source, tests and migrations. Exactly five frontend files changed. Existing bell, polling/read/cache hooks, Movie Night feature code, routes and CSS remain untouched. Branch and HEAD remain feature/m4-social-discovery / fc7279f; all work remains unstaged.

## Final pre-PR correction verification (2026-12-02)

The modified-click correction changes only NotificationList.tsx, adds NotificationActivation.test.tsx and reconciles local migration status in this report, PROJECT_ROADMAP.md and docs/database/schema.md. All previous backend/frontend work is preserved; no backend suite, migration, development database operation, service restart or configuration change is performed for this correction.

The 21 new cases exercise the rendered row handler through the existing MutationObserver/CSRF/read pipeline: ordinary/Ctrl/Cmd activation with both authorized destinations, already-read rows, failed writes, account and same-account session replacement while PATCH is pending, and stale-account activation. Ctrl/Cmd cases retain the real Router Link href, do not prevent default and do not invoke same-tab navigation or dropdown closing. Tests use mocked HTTP and static rendering/handler execution; they do not claim actual browser/tab, responsive or keyboard acceptance. Confirmed read state requires the server's 204 response; pending/failed writes do not invent read timestamps or counts, and late responses cannot confirm another session's state.

| Command | Result |
| --- | --- |
| npm test -- --reporter=dot src/features/notifications/tests/NotificationActivation.test.tsx | 21 passed / 1 file |
| npm test -- --reporter=dot src/features/notifications/tests | 118 passed / 5 files, zero failures/skips |
| npm test -- --reporter=dot | 984 passed / 43 files, zero failures/skips; all prior 963 retained |
| npm run lint | Passed (repository oxlint command) |
| npx tsc -b --noEmit | Passed |
| npm run build | Passed |
| git diff --check | Passed |

The subsequent developer confirmation includes reads/filters, account isolation, restricted/inaccessible event navigation, responsive layouts and keyboard accessibility, separately from Codex automation. Specific viewport measurements or key/focus transcripts are not inferred. Report-reviewed manual acceptance, CI and production/other-environment deployment remain open. The linked final release handoff records current release readiness; historical frontend verification above is preserved.

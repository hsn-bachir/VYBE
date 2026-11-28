# VYBE — Master Project Roadmap and Requirements Tracker

> **Project:** Modern Movie Discovery & Social Platform · **Course:** WEB2 / PROG303-EC10  
> **Roadmap version:** 2026-11-23 · **Repository baseline reviewed:** `hsn-bachir/VYBE`, remote `dev` at `26d66438729c`\
> **Course source:** `Web2_CCE_Project.pdf` (5-page university project brief, Sections 3–7).  
> **Purpose:** A shared, living plan for the four-person team and AI coding assistants.  
> **Agent onboarding:** [docs/AI_AGENT_PLAYBOOK.md](docs/AI_AGENT_PLAYBOOK.md) · [AGENTS.md](AGENTS.md) · [CLAUDE.md](CLAUDE.md)

## How to use and maintain this roadmap

This file tracks **implemented product scope**, **missing PDF obligations**, **verification gaps**, and **planned work**. The PDF's 11 numbered objectives are the requirements baseline. **M4–M8 below are the team's proposed delivery phases, not official university milestones.** Previous branch/PR descriptions may use “M4” to mean the Firebase/PostgreSQL migration; that historical label does **not** mean the Social phase is implemented.

**Source-of-truth precedence:** current checked-out code + tests + migrations + API contracts; merged PRs on `dev`; dated feature reports; this roadmap; older checklists/proposals. If they conflict, investigate and update documents. “Merged” proves code integration, **not** live-provider verification or release readiness. Do not mark a feature complete solely because its plan or tests exist. Never silently assume local unpushed work is reflected here.

Status legend:
- **✅ Implemented** — code exists in the reviewed `dev` baseline. Production/integration acceptance may still be open.
- **🟡 Partial** — part of the PDF objective is implemented, with explicit remaining scope.
- **⬜ Not implemented** — no complete implementation verified in the reviewed baseline.
- **🔬 Acceptance pending** — implementation exists; real environment/security/performance verification required.
- **📋 Planned** — agreed direction, not an implemented feature or approved API contract.

**Update this file in every relevant PR**: move status only after code and tests are present; link new contract/report/PR; add unresolved decisions or acceptance gaps. Update associated old milestone checklists where they contradict shipped functionality. The university PDF's eight-week outline is **relative**, not confirmed calendar dates; assign actual owners/dates in Azure Boards after agreement.

**Current social feature branch (2026-11-27):** `feature/m4-social-discovery` at `92b6775` implements objectives 8/9; M4.7 technical audit corrected public collection revalidation across Catalog I/O and admin public-cache revocation. Full Core on disposable SQLite/PostgreSQL 18.7/MySQL 8.4.13 each **965 passed, 2 skipped, 9,891 assertions**; frontend **426 passed/27 files**, lint/type/build passed; unchanged Catalog SQLite **150 passed/3 engine-specific skips**. Each network engine also passed 18 independent committed-writer collection probes. No development migration/write, schema, environment, dependency, Catalog or ranking change. PR #41 is still open/unmerged and live remote dev remains `81bda53`; no integration/Git mutation. See the [coverage matrix, exact corrections/evidence and consolidated developer checklist](docs/development/m4.7-social-acceptance-audit.md). **M4.7 remains open for manual developer acceptance**, including public reviews, restricted accounts, interactive spoilers, account isolation, responsive/keyboard, provider/session and CI/deployment gates. Earlier dev snapshot and checkpoint counts below are historical, not claims of merged current social work.

## 1. Executive snapshot

**What the team has built:** React/Vite/TypeScript movie UI; Laravel Core API + independent Laravel Movie Catalog microservice; TMDB popular/search/details, advanced browsing and upcoming; Firebase-based email/password and Google/GitHub login; private library/collections; ratings/reviews/spoilers; private profiles; admin accounts/moderation/reports; personalized For You; performance/UI refinements; PostgreSQL compatibility work.

**What is still required by the PDF:** integrated acceptance/reviewed delivery of the implemented social branch, complete Movie Night Planner, and all five third-party integrations. Administration analytics and scoped local movie management are implemented; their live acceptance and precise movie-management rubric confirmation remain open. End-to-end live acceptance and reviewed release promotion are still outstanding.

**Branch verification at snapshot:** Discover PR **#31** merged into `dev` on 2026-11-13; FYP PR **#32** merged into `dev` on 2026-11-13. Release PR **#33** (`release/dev-to-main` → `main`) was **open, not merged** when checked on 2026-11-21. `main` therefore must **not** be treated as equivalent to `dev`. Recheck live PR state before any release action.

**Top next slice:** developer M4.7 integrated acceptance using the consolidated checklist, then deliberate reviewed social integration. Social implementation is functionally covered on the feature branch; no additional feature phase is authorized by this audit.

## 2. PDF requirement coverage — all 11 objectives

| PDF §3 item | University requirement | Reviewed `dev` / feature-branch evidence | Status | Remaining / release gap |
|---|---|---|---|---|
| **1** | Registration/login/logout, password, profile, authorization, social sign-in | Core/Firebase auth + Google/GitHub, private profile, role/status management | ✅ / 🔬 | Complete live Firebase email, provider, session, password, invitation and multi-browser acceptance; production security settings. |
| **2** | Movie fields, search, filtering, sorting, detail page | Movie DTOs, details/experience, Advanced Discover | ✅ / 🔬 | Live TMDB combinations and data completeness checks. |
| **3** | TMDB external API: popular/upcoming, movie details, people/genres/posters/ratings | Catalog TMDB client, cached summaries/details/experience, Home Coming Soon | ✅ / 🔬 | Validate live release dates, provider failures and credits coverage. |
| **4** | Ratings, own reviews CRUD, other reviews, averages, admin moderation | Ratings + aggregated histogram, review CRUD/spoilers, moderation | ✅ | Final permission/concurrency and cross-browser acceptance. |
| **5** | Watchlist add/remove/view, watched marks and history | Core library + React Library | ✅ | Test full lifecycle with real DB/session at release. |
| **6** | Recommendations from watched, ratings, favorite genres, actors/directors, similarity | M3.3 For You: preference/scoring/Catalog candidates/six conditional sections | ✅ / 🔬 | Measure real TMDB latency, genre/credits coverage and recommendation relevance. |
| **7** | **Weather**, **Maps/geolocation**, **sentiment**, **calendar**, **real-time discussion rooms** | No completed feature integration identified in reviewed `dev` | ⬜ | Implement five independently testable integrations (M6). TMDB alone does not satisfy this separate item. |
| **8** | Custom movie lists, descriptions, public/private, browse public lists | Owner CRUD/membership plus M4.2 sharing/M4.3 discovery implemented on social branch; private-default and source revalidation | Implemented; acceptance/integration pending | M4.7 developer/browser/CI and PR #41 foundation integration; see audit. |
| **9** | Follow/unfollow, counts/lists, public profiles/reviews/lists, followed-user activity, user activity visibility | Public identity/reviews/lists, follow graph, consent-controlled recording/feed/profile activity and owner controls implemented on social branch | Implemented; acceptance/integration pending | M4.7 manual restricted/spoiler/account/responsive/keyboard/provider acceptance and reviewed integration remain open. |
| **10** | Movie-night date/time/location/link, invitations, shortlist, voting/winner, RSVP, final details | Complete, source-approved implementation on `feature/movie-night` (`9a8c02e`); not yet merged into reviewed `dev` | 🟡 / 🔬 | PR [#42](https://github.com/hsn-bachir/VYBE/pull/42) is open at `5907ea0`. Actual Core CI failed on MySQL with six Movie Night failures; the approved narrow MySQL injection/LIKE escaping correction is locally implemented, pending source review and new PR CI evidence before merge readiness. Target deployment remains unverified. [Final review](docs/development/m5.7.4b-e-movie-night-final-acceptance-report.md). |
| **11** | Admin KPIs: registered users, reviews, top watched/rated/genres, activity; user/admin moderation; local movie data management | M7.1–M7.6 merged in `dev`; M7.7 targeted security fixes and automated verification complete on `feature/m7-admin-security-finalization` | ✅ code / 🔬 acceptance | Live Firebase/SMTP/TMDB, deployed two-browser cookies/CSRF/shared locks, instructor movie-management scope confirmation and review/merge remain open. |

PDF source: §3 Objectives, pages 1–3. The brief also requires clean architecture/security/privacy, runnable application, documentation/report and a live demo (§§4–5, pages 3–4). The rubric emphasizes **Laravel/MVC, microservices, incremental delivery, teamwork and maintainability** (§6, page 4).

## 3. Delivered work by existing milestone

| Workstream | Evidence / current implementation | Remaining acceptance |
|---|---|---|
| **M1 — Foundation** | Monorepo; feature→`dev` PR flow; separate Laravel Core/Catalog; React app; TMDB popular/search/details; internal Catalog token; caching; normalized movie summaries; basic auth. | Full clean-clone run, CI/release and instructor confirmation of microservices presentation expectations. |
| **M2.0 — Contracts & batch metadata** | Core→Catalog authenticated HTTP and cache-only bounded movie summaries | Revalidate contracts at integration release. |
| **M2.1 — Library & movie experience** | Watchlist, watched history, trailer, cast, directors, related movies; server-owned writes and personal view | Real environment smoke/reliability. |
| **M2.2 — Collections** | Create/edit/delete private lists and memberships | Absent in the historical dev snapshot; now implemented on the unmerged social branch, with M4.7 acceptance/integration pending. |
| **M2.3 — Ratings** | Integer 1–5 personal ratings and VYBE aggregates; preserves TMDB rating distinction | Real DB/provider journey. |
| **M2.4 — Reviews** | Own CRUD, public listing, spoilers | Integration/privacy checks. |
| **M2.5 — Private profiles** | Username/bio, stats, avatars | Public profiles now implemented on the unmerged social branch; storage/delivery and M4.7 acceptance remain open. |
| **M2.6 — Release acceptance** | Documented plan | 🔬 Not signed off; keep open. |
| **M3.0/M3.1 — Administration** | Role/status permissions, user creation/invitations, profile updates, password/reset flows, audit, ban/restrict/deactivate | Hard-delete retention decision; MFA/additional admin protection; SMTP; full DB/release acceptance. |
| **M3.2 — Trust/moderation** | Report flow, review visibility/spoiler controls, moderator interfaces | Real browser/DB concurrency acceptance. |
| **M3.2.5 — UX/performance** | Faster loading flows and compact admin; targeted measurements/reports | Production-like latency and EXPLAIN as needed. |
| **M3.3 — For You** | `GET /api/v1/me/recommendations`; private preference/scoring/exclusion/cache; bounded Catalog candidate endpoint; conditional Top/Loved/Watchlist/Genre/Actor/Creators sections; PR #32 merged | 🔬 Live-provider timing/quality/credits and high-activity users. Reported fixture timings **not** production timings. |
| **Advanced Discover** | Popular/Trending/Top Rated/Now Playing/Upcoming, genre/year/rating/runtime/language filters, sort, URL pagination, compact full-width filtering UI; PR #31 merged | 🔬 Live provider behavior and responsive regression checks. |
| **Identity modernization** | Firebase email/password and Google/GitHub, Laravel session exchange; PostgreSQL compatibility migration/test work | 🔬 Live OAuth/email/SMTP/session acceptance; deployed DB configuration/data migration must be validated separately. |

Core status evidence includes `docs/development/m2.*-report.md`, `m3.*-report.md`, `advanced-discovery-report.md`, `docs/api/recommendations.md`, `docs/development/firebase-*.md`, and `docs/development/neon-*.md`. **Historical checklists contain stale “M3.3 proposed” or “OAuth out of scope” statements; do not copy them forward as current facts.**

## 4. Proposed remaining roadmap — work in vertical slices

Each slice should have: owner, issue/task in Azure, approved API/security contract, API/DB/UI implementation, tests, responsive/browser acceptance, docs, and a reviewed PR to `dev`. Items are **not done** until these gates are met. API route names below are **design topics**, not already approved routes.

### M4 — Social foundation & sharing (next; PDF items 8, 9)

**Goal:** Let people share selected movie activity safely without exposing private lists, private histories or emails.

| ID | Work | Status | Dependencies / acceptance |
|---|---|---|---|
| **M4.0** | Privacy/visibility contracts + schema/permissions design | ✅ Initial contract documented | [Social contracts](docs/api/social-contracts.md): approved M4.1 identity/eligibility and M4.2 visibility/authorization/acceptance; future collection/follow/feed direction recorded. Detailed later-phase schema, graph/consent/retention decisions remain deferred to those phases. Documentation does not imply reviewed/merged release acceptance. |
| **M4.1** | Public profiles | 🟡 Implemented; developer-confirmed local acceptance | [Public-profile contract](docs/api/social-contracts.md): guest-readable Core ID lookup, explicit three-field projection, SQL eligibility, validation/throttling/no-store; React public page, review-author links, safe return navigation and isolated queries. Frontend 269 tests plus lint/typecheck/build passed; backend evidence retained in contract. Developer confirmed manual local acceptance in the M4.2 handoff; this is not agent browser/geometry evidence. The subsequent [public-review listing](docs/api/social-contracts.md#public-profile-review-listings-pdf-item-9) completes the functional profile review requirement, with new UI acceptance pending M4.7. Team review, CI and release acceptance remain pending. |
| **M4.2** | Collection visibility | 🟡 Implemented; developer manual acceptance; ready for PR review | [Collection contract](docs/api/social-contracts.md#m42-collection-visibility-and-public-reads): private-default sharing, restricted withdrawal permissions, public profile/detail/movies and cancellable caches; save-button custom membership state/confirmed feedback. Developer applied local PostgreSQL migration, preserved both private Favorites and confirmed manual acceptance. Frontend final 300 passed plus lint/typecheck/build; social backend 54 passed. Authorized separate recommendation fixture correction covers both daily selections without clock overrides: recommendation suite 7 passed; ordinary full Core 586 passed/2 live Firebase skipped/zero failures (5,541 assertions). Agent browser/responsive evidence, team review and PostgreSQL/MySQL CI remain pending; subsequent M4.3 work is recorded separately below. |
| **M4.3** | Public collection discovery | 🟡 Implemented; acceptance pending | [Discovery contract](docs/api/social-contracts.md#m43-public-collection-discovery): automatic discovery of eligible public custom collections, guest-readable Core listing, bounded pagination, creation-time/ID ordering, three previews with batched summaries; public Collections page/navigation, creator links and cancellable mutation-aware caches. Private/system/Favorites and ineligible owners excluded in SQL. Focused Core 21 passed/257 assertions; full disposable SQLite Core 607 passed/2 opt-in Firebase skipped (5,798 assertions); frontend 323 passed plus lint/typecheck/build; targeted Pint/syntax and diff checks passed. No migration added/run; index decision pending representative disposable engine query plans. Browser host unavailable: 390/768/1024/1440 px, keyboard/focus and live journeys remain pending, as do CI/engine/provider checks. Inherits PR #41, still awaiting review/merge; not fully accepted. |
| **M4.4** | Follow/unfollow users | 🟡 Backend/frontend implemented; local checkpoint ready for review | [Follow contract](docs/api/social-contracts.md#m44-followunfollow-backend): approved public graph/eligibility policy, idempotent writes, safe counts/lists and capabilities; React profile actions/counts, lazy relationship pages and cancellable caches. Developer applied local PostgreSQL batch-3 migration and verified constraints/initial zero relationships; agent did not repeat it. Final frontend 358 passed; full SQLite Core 651 passed/2 opt-in Firebase skipped (6,722 assertions). MySQL 8.4.13 focused 44 passed/924 assertions plus social regressions 73 passed/1,069 assertions, trigger metadata and 30-worker probe passed on independent disposable storage (binary log off). Earlier PostgreSQL 44-test/30-worker evidence retained. No separate PR: local M4.4 checkpoint within combined M4.3–M4.7 delivery. Cross-user/browser acceptance, full engine CI, binary-logged deployment validation and team review remain pending. |
| **M4.5** | Social activity feed | Partial: backend/frontend implemented; developer acceptance pending | [Frontend audit](docs/api/social-contracts.md#m45-m46-frontend-integration-and-final-audit): guarded Following Activity, opted-in public-profile activity, string-ID cursor pages, safe cards/spoilers, existing Core client, cancellable isolated queries and content/follow/identity/moderation invalidation. Local migration applied by developer and verified batch 4. Developer confirmed basic review/rating/collection/following workflows. Public-profile reviews are now implemented separately below; restricted-account, spoiler, account-isolation, responsive and keyboard manual acceptance remain deferred to M4.7. |
| **M4.6** | User activity visibility controls | Partial: backend/frontend implemented; developer acceptance pending | [Privacy/frontend contract](docs/api/social-contracts.md#m45-m46-frontend-integration-and-final-audit): three independent server-confirmed default-off controls on private profile, explicit followers AND everyone/guest public audience, future-only sharing, atomic purge/no restoration, capability-based restricted disable-only UI, CSRF/session safeguards and cache clearing. Automated frontend checks passed; actual cross-user, responsive and keyboard acceptance remains outstanding. |
| **M4.7** | Browser, security and integration acceptance | Technical audit verified; developer manual acceptance pending | [Final integrated audit/checklist](docs/development/m4.7-social-acceptance-audit.md): two demonstrated read/cache defects corrected; full Core three-engine suites 965 passed/2 skipped each, frontend 426 passed, lint/type/build, scoped Pint/syntax/whitespace; no browser control or live writes. Remaining manual/CI/provider/deployment gates explicitly open. |

**Developer-approved delivery workflow (2026-11-27):** M4.0-M4.2 remain the PR #41 foundation. M4.3-M4.7 will form **one final social PR**; no separate PR/description is prepared. Preserve M4.3 checkpoint `1521f0e` and M4.4 checkpoint `25c7e0b` on `feature/m4-social-discovery`. The privacy foundation is checkpointed at `0c16a65`; transactional recording is checkpointed at `a725e43` and authorized activity reads are checkpointed at `34915c8`; privacy/activity frontend is checkpointed at `540e19d` on the same branch. Public-profile review listings are implemented as the current unstaged slice with automated verification; integrated developer acceptance remains M4.7. M4.7 remains the integrated acceptance gate. No commit/push/branch change is authorized here. Movie Night must not depend on following if the PDF only requires invitations to platform users.

**M4.6 backend verification (2026-11-27):** clean initial checkpoint `25c7e0b`; additive `2026_11_27_000001_create_activity_sharing_tables.php` and own GET/PATCH `/api/v1/me/activity-privacy`. Final focused privacy/migration plus social regressions: **199 passed / 2,842 assertions on each of SQLite, PostgreSQL 18.7 and MySQL 8.4.13**; full ordinary disposable SQLite Core: **733 passed, two opt-in live Firebase skipped, 7,571 assertions, zero failures**. Each network engine also passed six concurrency scenarios x three iterations (36 independent workers) and selected the actor index for the synthetic 3,000-row/100-actor purge predicate. No extra index justified by this limited fixture; production-scale plans remain open. Targeted Pint, 12 PHP syntax checks and whitespace checks passed; bootstrap retains the same five pre-existing Pint categories as HEAD. Development migration was not run, dev containers/volumes and source data were preserved, and no frontend/provider/browser verification is claimed. Full engine CI, binary-logged MySQL deployment validation, recording-versus-disable races once writers exist, privacy UI/public audience disclosure, public-profile activity/reviews and integrated acceptance remain open. See [contracts](docs/api/social-contracts.md#m46-activity-privacy-backend-foundation) for commands, semantics and deployment order.

**M4.5 transactional recording verification (2026-11-27):** started from clean privacy checkpoint `0c16a65`. New `ActivityService` joins the existing review/rating/collection transactions, requires current source ownership, active verified/non-pending actor and opt-in under the shared actor lock; review edits, rating repeats, collection metadata/membership changes and system collections do not publish. Meaningful rating changes replace the index row; authorized deletion/withdrawal cleans it atomically. The shared kind/preference mapping is reused by revocation. **59 new tests / 317 assertions**; final focused recording/privacy/migration/source/moderation/recommendation/social set **376 passed / 4,972 assertions on each of SQLite, PostgreSQL 18.7 and MySQL 8.4.13**. Full ordinary SQLite Core **792 passed, two opt-in live Firebase skipped, 7,888 assertions, zero failures**, up 59 from the 733-pass baseline without weakening old tests. Each network engine passed **84 database-confirmed ordered pairs plus six cycle workers: 174 independent workers**, verifying both recording/disable orders, meaningful/identical ratings, publication/withdrawal, status races and non-restoring disable/re-enable cycles. Targeted Pint, seven PHP syntax checks and whitespace checks passed. Disposable tmpfs targets were removed; development databases/volumes were untouched. No new migration/dependency/frontend/provider/browser change; the existing privacy migration remains unapplied to development and is required before deploying these integrations. Full engine CI, binary-logged MySQL deployment validation, feed/profile read authorization and privacy UI/integrated acceptance remain open. M4.5 and M4.6 are not fully complete; [recording contract](docs/api/social-contracts.md#m45-transactional-activity-recording-backend) records exact commands, bounded probe evidence and deployment gates.

**M4.5/M4.6 activity-read backend verification (2026-11-27):** clean initial recording checkpoint `a725e43`. New own Following `GET /api/v1/me/activity` and public `GET /api/v1/users/{id}/activity` share SQL actor/consent/source/ownership/follow eligibility before pagination, descending precision-safe activity ID cursors, safe review/rating/public-collection DTOs and bounded Catalog summary batches. Fresh original-ID/source/actor revalidation after enrichment excludes revocation/replacement and safely handles changed movie references, spoilers and identity. Restricted rating writes were already denied by route/service; audit found no recording correction necessary. **110 new tests / 1,388 assertions**; focused read/recording/privacy/migration/source/social/regressions **486 passed / 6,360 assertions on each of SQLite, PostgreSQL 18.7 and MySQL 8.4.13**. Full ordinary disposable SQLite Core **902 passed, two opt-in live Firebase skipped, 9,276 assertions, zero failures**. Each network engine passed **48 independent-connection revalidation workers**, with writer commits synchronized during a transaction-free simulated Catalog pause; prior recording probes were not needlessly repeated. Maximum-size fixture measured six domain statements, 150 deduplicated IDs and three 50-ID requests per endpoint; rating-only four statements, initial empty three/no HTTP. Existing indexes supported the 3,600-activity/120-actor profile/feed EXPLAIN fixtures; no schema/index change justified, production-scale evaluation remains open. MySQL actual unsigned BIGINT maximum pagination passed. Targeted Pint, nine PHP syntax checks and whitespace checks passed; bootstrap retains the same five pre-existing Pint categories as HEAD. Task-owned test containers were removed and dev containers/volumes preserved. Existing privacy migration remains unapplied to development and must precede use; no dependency/environment/frontend/Catalog/recording change. Frontend privacy/activity, public-profile review listing, deployed provider/browser/session acceptance, engine CI and M4.7 remain pending; M4.5/M4.6 are not fully accepted. Exact [contracts, commands and limitations](docs/api/social-contracts.md#m45-m46-authorized-activity-reads-backend) distinguish mocked transport, real database concurrency and the unavoidable final-check/delivery race.

**M4.5/M4.6 frontend audit (2026-11-27):** branch `feature/m4-social-discovery`, HEAD `34915c8`, existing frontend tree preserved. Guarded `/activity`, opted-in public-profile activity and private sharing controls are implemented with safe DTOs/string BIGINT cursors, explicit public audience, server-confirmed writes, cancellation/session isolation and targeted activity-only invalidation. Existing review spoiler body/public collection/movie components reused. Final audit corrected movie-detail return navigation to whitelisted activity/profile origins and added six regressions; no backend correction needed. Rerun frontend **396 passed across 25 files** (38 activity/privacy/navigation tests), lint, TypeScript and production build passed; existing 358-test baseline preserved. Browser attempt was interrupted; final audit did not resume it and no visual/keyboard/responsive acceptance is claimed. Manual 390/768/1024/1440 px and cross-user checklist is in [social contracts](docs/api/social-contracts.md#m45-m46-frontend-integration-and-final-audit). Developer reports local migration applied in 88.33 ms with initial zero rows and constraints inspected; agent verified exact local Core connection, both tables and **batch 4, Ran** read-only, without repeating migration. Backup/source-table before-after counts were not evidenced. Service availability checks passed; no live sharing/content mutations, credentials/dependencies/backend changes or Git mutations. M4.5/M4.6 are ready for developer acceptance, not fully accepted; public-profile reviews and M4.7 integrated gates remain pending.

**Public-profile review listings (2026-11-27, PDF item 9):** started from clean `feature/m4-social-discovery` at `540e19d`, preserving all prior checkpoints. Guest-readable `GET /api/v1/users/{id}/reviews` lists current visible subject-owned reviews independently of activity consent, with exact public projection, effective spoilers, historical reviews without backfill, creation-time/ID ordering and existing public pagination. Bounded Catalog batching and fresh original-ID/actor/source checks after I/O prevent stale visibility, ownership, identity, spoiler or movie-reference projection. React Public Reviews mounts after public identity success, reuses read-only review/poster/pagination components, isolates `reviews_page` from collections/activity and preserves safe movie return navigation. Cancellable author/page caches refresh after confirmed review/identity/eligibility/moderation writes; sharing preferences do not invalidate public reviews. **42 new backend cases / 479 assertions**; full disposable SQLite **944 passed, 2 opt-in Firebase skipped, 9,755 assertions**; selected PostgreSQL 18.7 and MySQL 8.4.13 suites **405 passed / 4,664 assertions each**. Frontend **421 passed across 26 files** (25 new cases), lint/type/build, six targeted Pint files, seven PHP syntax checks and whitespace checks passed. Bootstrap retains its five pre-existing Pint categories with only two named-route condition changes. Measured six SQL reads at page sizes 1/20/50 including serialized HTTP; empty four/no HTTP, nonempty one bounded summary request. Existing owner index used on both engines' 3,000-review/100-subject fixtures; no schema/index/configuration/dependency change or runtime migration. Temporary test containers removed; permanent development databases/volumes preserved. Developer-confirmed basic activity workflows are recorded separately from agent automated evidence. New profile-review visual/manual acceptance, restricted-account, interactive spoilers, account isolation, 390/768/1024/1440 px, keyboard and live provider/session checks are **deferred to M4.7**, not passed. No browser automation resumed after interruption. Exact [contract, inventory, commands and limitations](docs/api/social-contracts.md#public-profile-review-listings-pdf-item-9). Work remains unstaged on the same HEAD; no commit/push/PR action and no full M4 acceptance claim.

### M5 — Movie Night Planner (PDF item 10)

**Goal:** End-to-end event planning, invitations, shortlist, voting and final result.

**Current baseline:** `feature/movie-night` at approved `9a8c02e`; implementation phases M5.0–M5.7.3E and M5.7.4A regression results are approved, committed and pushed. All implementation is complete on this feature branch; it is not yet merged into `dev`. The partial/acceptance markers below retain that integration/release distinction.

| ID | Work | Status | Implementation and evidence |
|---|---|---|---|
| **M5.0** | Domain design and state machine | 🟡 / 🔬 | Approved foundation (`8aa4086`): four Core tables/models, private policies, locked transitions, UTC persistence and PostgreSQL constraints/timezone verification. [Contract](docs/api/movie-nights.md), [report](docs/development/m5.0-movie-night-foundation-report.md). |
| **M5.1** | Create/edit/cancel and detail | 🟡 / 🔬 | Approved Core management (`9326079`) and frontend M5.7.3B: host-owned create/edit/cancel, scoped detail/listing, schedule/location/link and irreversible cancellation. [Backend report](docs/development/m5.1-movie-night-management-report.md), [frontend report](docs/development/m5.7.3b-movie-night-event-management-report.md). |
| **M5.2** | Invite platform users | 🟡 / 🔬 | Approved Core invitations (`e95c899`) and frontend C: host-scoped username lookup, creation, private received inbox and host roster; no external notification transport. [Backend report](docs/development/m5.2-movie-night-invitations-report.md), [frontend report](docs/development/m5.7.3c-movie-night-invitations-rsvp-report.md). |
| **M5.3** | RSVP | 🟡 / 🔬 | Approved Core RSVP (`6d710a4`) and frontend C/D: accept/decline/reaccept, exact deadline, atomic own-vote deletion, no restoration, minimal pending/declined projections and hidden private reads. [Backend report](docs/development/m5.3-movie-night-rsvp-report.md), [C report](docs/development/m5.7.3c-movie-night-invitations-rsvp-report.md). |
| **M5.4** | Shared movie shortlist | 🟡 / 🔬 | Approved Core shortlist (`09c8e00`) and frontend D: bounded Catalog validation/metadata, shared pagination, candidate ownership and zero-vote removal. [Backend report](docs/development/m5.4-movie-night-shortlist-report.md), [D report](docs/development/m5.7.3d-movie-night-shortlist-voting-report.md). |
| **M5.5** | Voting and counts | 🟡 / 🔬 | Approved Core voting (`1823751`) and frontend D: single/changeable vote, authoritative totals/caller selection, same-event constraints and shared parent-lock serialization. [Backend report](docs/development/m5.5-movie-night-voting-report.md), [D report](docs/development/m5.7.3d-movie-night-shortlist-voting-report.md). |
| **M5.6** | Winner selection | 🟡 / 🔬 | Approved Core finalization (`928b582`) and frontend E: automatic sole leader, explicit current tied TMDB leader, irreversible returned lifecycle/stored winner and confirmation revision/session guards. [Backend report](docs/development/m5.6-movie-night-finalization-report.md), [E report](docs/development/m5.7.3e-movie-night-finalization-report.md). |
| **M5.7** | Final details and acceptance | 🟡 / 🔬 | Approved architecture/foundation (`ea914aa`), dashboard/navigation (`fac23c6`), management (`ca7aa08`), invitations/RSVP (`5554b35`), shortlist/voting (`41a2816`), finalization (`4711574`) and regression documentation (`9a8c02e`). Consolidated B–E evidence/PR assessment is operator-approved. The CI-port correction is included in PR #42 at `5907ea0`; the subsequently approved MySQL compatibility correction is locally implemented and awaits source review/new PR CI. |

**Preserved evidence:** M5.7.4A recorded Movie Night SQLite **272 passed/52 skipped** and PostgreSQL **324 passed**, including **44 independent-process concurrency cases**; full Core SQLite **803 passed/54 skipped**; Catalog SQLite **150 passed/3 skipped**, PostgreSQL **153 passed**; frontend **404 focused/660 full passed**; **79 mocked browser groups/84 viewport checks**; applicable 52 branch-changed PHP files, Catalog Pint, frontend lint/types/build passed. These results are reused, not rerun for this review. [Approved A report](docs/development/m5.7.4a-movie-night-integration-regression-report.md). Its isolated origin/dev investigation reproduced the date-sensitive RecommendationsTest assertion; 20 baseline Core Pint findings remain. The historical catalog-document EOF whitespace issue was operator-inspected and restored; final A whitespace was clean.

**Live evidence:** approved C–E operator acceptance covers invitation/RSVP privacy, nominations/votes, decline/reacceptance vote handling, dashboard partition and tied finalization with real metadata. Today's operator-confirmed Safari host refresh of event **1** retained **Interstellar** as stored winner, November 26, 2026 **19:59:49 EET (Asia/Beirut)**, Interstellar/Run All Night **1–1** totals, the host's Run All Night vote, closed voting/read-only shortlist and visible Accepted guest roster/response timestamp. No new authenticated API inspection or additional event/account was used. Other manual scenarios remain not independently live-verified.

| Acceptance slice | Consolidated disposition — operator-approved; PR #42 MySQL correction pending source review |
|---|---|
| **M5.7.4B — Live acceptance** | Operator accepts existing C–E evidence plus today's event-1 refresh as sufficient; no additional manual API inspections, accounts or test events required. Unperformed privacy, original-value retention, subsequent-login/session and live viewport scenarios remain explicitly unverified. |
| **M5.7.4C — Edge cases/concurrency** | Reviewed the existing 324 PostgreSQL cases and 44 concurrency cases; no critical uncovered approved functional requirement identified. No new stress run; production topology/load behavior is not established. |
| **M5.7.4D — Failures/deployment readiness** | Reviewed bounded provider failure handling, metadata fallback, existing auth/session boundaries, additive migration and service/environment dependencies. Actual target deployment, provider outages and credentials/origin/session configuration are not verified. **CI-port correction implemented, pending source review:** the four affected concurrency suites now accept only local 55433 or CI 5432 and require exact `vybe_core_test` identity in parent/child guards. Shared CI and the generic disposable guard remain unchanged. All five concurrency suites passed on each isolated endpoint: **44 cases/461 assertions/no skips per port**; 104 source-extracted safety checks, targeted Pint/syntax and whitespace passed. No full regression/browser rerun. Subsequent real GitHub job **140494855056** failed in the MySQL suite: four SQLite-only injection branches and two production LIKE escape errors; PostgreSQL steps were skipped. Frontend/Catalog checks passed. The approved correction preserves all guards and assertions; see the final report for new three-engine local results. A passing PR CI rerun remains a merge gate. |
| **M5.7.4E — Final acceptance** | University item-10 requirement traceability and final limitations/PR assessment approved. **PR [#42](https://github.com/hsn-bachir/VYBE/pull/42) is open to dev; not yet merge-ready or deployment-approved.** Known recommendation/date sensitivity and baseline formatting findings require reviewer/owner disposition. The operator approved a narrowly scoped production LIKE escaping correction plus MySQL-only test injection after the actual CI failure. No migrations/shared CI/unrelated functionality changed; source review and fresh CI remain required. No new commit/push/merge or M5.7.5 work. |

**PR #42 correction verification (2026-11-27):** all six affected tests passed on SQLite/MySQL/PostgreSQL. Movie Night: **272 passed/52 skipped** on SQLite and MySQL; **324 passed/no skips** on PostgreSQL. Full Core: **803 passed/54 skipped** on SQLite and MySQL; **855 passed/2 skipped** on PostgreSQL. New isolated MySQL 8.0.46/PostgreSQL 18.7 test containers and unchanged disposable guards were used; targeted PHP style/syntax and whitespace passed. Real MySQL failure injection, rollback, hidden diagnostics, disarming and successful retry are asserted. These are local results; no new GitHub CI run/commit/push/merge is claimed.

[Consolidated final acceptance report](docs/development/m5.7.4b-e-movie-night-final-acceptance-report.md). The operator-approved evidence review replaces the remaining exhaustive manual test plan under the operator's simplified acceptance instruction; it does not claim unperformed live checks passed. M6 integrations are separate PDF requirements, not missing Movie Night implementation.

### M6 — Five third-party integrations (PDF item 7)

| ID | Required integration | Status | Minimum useful implementation / acceptance |
|---|---|---|---|
| **M6.1** | Weather-aware suggestions | ⬜ | Reliable weather provider via Core/server, user consent/location selection as appropriate, weather→movie selection with **honest** context; bounded caching/timeouts; do not distort all FYP scores silently. |
| **M6.2** | Maps/geolocation: nearby cinemas or movie places | ⬜ | Supported places/data provider, permission-based location or manual city, map/list fallback, no precise location tracking by default; provider attribution/rate limits. |
| **M6.3** | Review sentiment analysis | ⬜ | Classify reviews as positive/neutral/negative, moderate vs classify are distinct; provider or documented service method, async/bounded use, safe text handling, transparent errors and tests. |
| **M6.4** | Calendar | ⬜ | Add releases or movie-night events; pick **ICS export** vs authenticated provider sync based on instructor acceptance, consent and scope. ICS alone may not satisfy “Calendar Integration” if instructor expects a real API; confirm before deciding. |
| **M6.5** | Real-time **movie discussion rooms** | ⬜ | Authenticated rooms, WebSockets or approved equivalent real-time tech, membership/moderation, safe message handling, reconnect state. **Voting refresh alone does not satisfy this PDF requirement.** |
| **M6.6** | Provider acceptance | ⬜ | Separate service credentials, request limits, fallback and privacy; integration demos, manual provider checks and tests with fakes. |

### M7 — Administration completion (PDF item 11)

M7.1–M7.3 merged into `dev` at `9a9c8d5` (PR #35), M7.4–M7.5 at `53750d7` (PR #36), and M7.6 at `2921cdd` (PR #37). M7.7 code and automated checks are complete on `feature/m7-admin-security-finalization`; review/merge and live acceptance remain pending. See the [API contract](docs/api/admin-movie-insights.md), [M7.1–M7.3 report](docs/development/m7.1-m7.3-report.md), [M7.4–M7.5 report](docs/development/m7.4-m7.5-report.md), [M7.6 report](docs/development/m7.6-report.md) and [M7.7 report](docs/development/m7.7-report.md).

| ID | Work | Status | Minimum acceptance |
|---|---|---|---|
| **M7.1** | Dashboard total reviews & activity KPIs | ✅ | Administrator-only totals for accounts, stored reviews, VYBE ratings and watched entries. Existing moderation counts remain available to both privileged roles. |
| **M7.2** | Most-watched movies | ✅ | Top 10 by distinct members, with one shared Catalog summary batch and count-preserving fallbacks. |
| **M7.3** | Most highly rated movies | ✅ | Top 10 by Bayesian confidence, with raw VYBE community averages and rating counts on the 1–5 scale. |
| **M7.4** | Most popular genres | ✅ | Watched-entry rankings for up to 50 top movies, with one cache-only Catalog batch and explicit cohort and metadata coverage. |
| **M7.5** | User activity metrics | ✅ | Zero-filled 7/30/90-day UTC trends and distinct active contributors based on retained Core records. |
| **M7.6** | Local movie-data management | ✅ / 🔬 | Local browse/search/health filters, metadata inspection and audited manual refresh. [Report](docs/development/m7.6-report.md). Instructor confirmation of full rubric scope and live-provider acceptance remain open. |
| **M7.7** | Admin operational hardening | ✅ code/tests / 🔬 live | Firebase administrator-target email changes deliberately return 409; role/status changes invalidate retained sessions on all drivers; refresh history distinguishes confirmed failure, uncertainty and incomplete intent. [Report](docs/development/m7.7-report.md). Deactivation retains data; hard deletion needs a separate retention/Firebase policy. Live invitation/SMTP, Firebase, TMDB and deployment acceptance remain open. MFA is optional future work. |

### M8 — Integration, delivery and final presentation (PDF §§4–7)

| ID | Release gate | Status | Acceptance evidence |
|---|---|---|---|
| **M8.1** | Requirement-by-requirement PDF audit | ⬜ | Every row of §2 mapped to code, test and demo; no silently dropped obligation. |
| **M8.2** | End-to-end cross-service demo | 🔬 | React → Core → Catalog → TMDB; real auth, movie details, social, movie night, integrations. |
| **M8.3** | Database readiness | 🔬 | Separate **disposable** PostgreSQL test databases or the chosen production engine; migration up and safe rollback, permissions, indexes, concurrency. Do not wipe shared DBs. |
| **M8.4** | Live external integrations | 🔬 | Real TMDB/provider tests, errors, 429 and outages, attribution, privacy, real dates/times. |
| **M8.5** | Firebase/mail/security | 🔬 | Provider login, verification/reset, invitations/SMTP, cookies, CSRF, session revocation, admin controls, privacy matrix. |
| **M8.6** | Performance/load/accessibility | 🔬 | Cold/warm FYP, cached Discover, pagination/large history, SQL/HTTP counts, UI at 390/768/1024/1440px, keyboard/reduced motion. |
| **M8.7** | Documentation and operations | ⬜ | Clean clone setup, env examples, system diagrams, OpenAPI/contracts, ownership, teammate onboarding, test/dev instructions. |
| **M8.8** | Release `dev` → `main` | 🔬 | PR #33 or replacement reviewed after current scope/CI is verified; avoid history-reconciliation shortcuts/force pushes. |
| **M8.9** | University demo and report | ⬜ | Scenario-led demonstration, proof of two-service separation, incremental PR/sprint history, safe demo accounts and contingency plan. |

## 5. Dependencies and work allocation

```text
M1–M3 implemented baseline
    ├── M4 public profiles + visibility ──> follows ──> activity feed
    ├── M5 events/invites ──> shortlist/votes/winner
    │                         └── M6 calendar (can reuse event dates)
    ├── M6 weather / maps / sentiment / real-time discussion (parallel slices)
    └── M7 admin aggregates and Catalog-owned movie tools
                                      ↓
                          M8 full integration/release
```

- Team of four: assign **one accountable owner and one reviewer** per workstream/PR. Avoid two developers editing the same routes/clients simultaneously.
- Suggested parallel tracks after M4.0: **Social**, **Movie Night**, **Integrations**, **Admin/acceptance**. Coordinate shared User, route, auth and layout changes before starting.
- Use Azure Boards with each milestone as an epic/feature and IDs above as tasks/stories. Add real assignee, target sprint, dependencies, acceptance checks and PR link before marking **Done**.
- Recommended first item: M4.0 privacy/contract design, because public-by-default mistakes can expose existing private collections and historical activity.

## 6. Non-negotiable architecture and UX constraints

1. **React browser → Core API → Catalog API → TMDB.** The browser never calls Catalog or TMDB; Core never queries Catalog's DB; Catalog never reads Core users. Use versioned DTOs and server-only internal token.
2. **Core owns identity and user-generated state:** Laravel Sanctum session, Firebase UID association, users, library, ratings, reviews, social graph, events, votes, moderation, personalized ranking.
3. **Catalog owns movie metadata:** TMDB client, normalization, movie table, credits, provider-ranked caches and recommendation candidates. No personalized user data is stored in Catalog.
4. **Privacy before convenience:** owner-scoped writes, safe public projections, private-by-default migration of existing collections/activity, no leaks in cache/query keys/DTOs, safe handling of banned/restricted accounts.
5. **Premium VYBE UI:** approved violet ribbon logo, dark `#0B0D12` page and `#171B24` surfaces, violet `#8B5CF6`, pink `#EC4899`, light `#F8F7FF`, muted `#A1A1AA`; posters are focal; don't build admin-dashboard-looking discovery filters. Reuse `MovieCard`, grids, UI primitives, React Bits motion and design tokens.
6. **Performance:** user-scoped indexed queries, bounded pagination and candidate sets, batch Catalog summaries, cached provider pages, avoid N+1 and per-card/per-movie detail hydration. Test actual geometry as well as logic.
7. **No regression as the price of a feature:** preserve Home, Discover, FYP, rating UI, movie interactions, security and responsive layouts; independent frontend/backend integration tests.

Full instructions: [docs/AI_AGENT_PLAYBOOK.md](docs/AI_AGENT_PLAYBOOK.md), [docs/design/design-system.md](docs/design/design-system.md), [docs/architecture/backend.md](docs/architecture/backend.md), [docs/architecture/frontend.md](docs/architecture/frontend.md).

## 7. Active risks, unknowns and decisions

| Item | Decision / action needed | Owner / state |
|---|---|---|
| Instructor microservices expectations | Confirm that independently runnable Core + Catalog satisfy the rubric/deployment demonstration. | **Open** |
| Existing collection privacy | Introduce explicit visibility; default/backfill existing collections **private**; decide system Favorites behavior. | **M4.0** |
| Social exposure/retention | Profile fields, follows visibility, rating/review/list activity privacy, moderation and deletion semantics. | **M4.0** |
| Movie Night policy | [M5.0 foundation decisions](docs/api/movie-nights.md) implemented on task branch; review proposed limits, retention and HTTP contract before M5.1. | **M5.0** |
| Calendar provider | Confirm whether ICS export is sufficient or real OAuth/API sync is expected. | **M6.4** |
| “Local movie data management” | Agree allowed administration actions without crossing Catalog ownership. | **M7.6** |
| Admin retention and operational acceptance | Use deactivation with retained data; no hard delete without a separate retention/Firebase policy. Targeted security fixes are implemented; verify live invitation delivery and deployment behavior. MFA remains optional. | **M7.7** |
| Database/platform | Local/hosted PostgreSQL and historical MySQL/MariaDB documentation differ; inspect current `.env.example`, actual DB connection, CI and migrations. No automatic data migration implied. | **M8** |
| Live FYP and provider coverage | Fixture benchmark in `m3.3-recommendations-report.md` is **not** provider latency; check sparse credits and high-history cases. | **M8** |
| Release branch state | `main` behind `dev`; PR #33 open at snapshot. Check actual ref, conflicts and CI before changing. | **M8** |
| Old docs | `milestone-1/2/3-checklist.md`, older architecture files and agent guides may retain historical status. Update in focused docs PR. | **Ongoing** |

## 8. Definition of Done (applies to every roadmap item)

- [ ] Scope mapped to the relevant PDF requirement; privacy/security and domain owner agreed.
- [ ] Current code inspected; changes follow existing architecture/UI without unnecessary rewrites.
- [ ] Core/Catalog public/internal contracts and migrations updated where applicable; deployment order recorded.
- [ ] FormRequest validation, authorization, owner-scoped DB operations, safe error behavior and rate limits covered.
- [ ] Positive, negative, edge, cross-user and concurrent tests added where relevant; provider HTTP faked.
- [ ] Frontend keyboard, responsive, reduced-motion, loading/empty/error/retry and real geometry tested.
- [ ] Relevant PHP suites, frontend test/lint/typecheck/build and `git diff --check` executed; actual results captured.
- [ ] API docs, roadmap, sprint/issue and test/acceptance report updated.
- [ ] PR targets `dev`; CI and human review pass; no secrets/fixtures/logs leaked.
- [ ] Real-provider/integration gaps are listed explicitly if acceptance cannot be completed.

## 9. Progress updates — template

Copy this into a PR description or new entry in the relevant `docs/development/*-report.md`:

```md
### [ID] [Feature] — [date] — [branch/PR]
- Status: Planned / In progress / Code complete / Accepted / Blocked
- PDF objective(s): #...
- Owner / reviewer: ...
- Implemented: ...
- Files/contracts/migrations: ...
- Checks actually run: ...
- Browser/API evidence: ...
- Unverified: ...
- Decisions made: ...
- Next dependency: ...
```

**Next action at this snapshot:** Review and approve M4.0 visibility/privacy choices, then create a focused feature branch **from current `dev`**. Check whether it already exists before `git switch -c`; do not repeat the previous branch-ordering mistakes.

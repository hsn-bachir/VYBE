# M8.4 presentation and integration acceptance

M8.4 implements the Movie Night extension for PDF item 10 and checks the existing external integrations. Acceptance used disposable local PostgreSQL and Redis, browser sessions, and real provider requests where indicated. The work is on `feature/m8-4-group-match-integrations`, based on merged M8.3 `f5fe712`.

## Start locally

Use the listener ports, isolated databases and ignored environment files in the [Windows setup](setup.md). Before migrating, confirm Core and Catalog each point to their own loopback PostgreSQL database. On a prepared checkout, run from the repository root:

~~~powershell
docker compose -f compose.postgres-dev.yml up -d --wait
Push-Location backend
php artisan migrate
Pop-Location
Push-Location services/movie-catalog
php artisan migrate
Pop-Location
.\start.ps1 -CheckOnly
.\start.ps1 -NoBrowser
~~~

Open `http://localhost:5173` with the example configuration. Use separate browser profiles for two verified demo users and a third verified account for personalized match and moderation. If Firebase test identities are unavailable, use both `AUTH_IDENTITY_PROVIDER=legacy` and `VITE_AUTH_IDENTITY_PROVIDER=legacy` in the local files and create verified fixture accounts in the local Core database. That exercises Laravel sessions and the product flow. It does not exercise the Firebase provider.

Catalog needs `TMDB_TOKEN` and matching `MOVIE_CATALOG_TOKEN` and `CATALOG_INTERNAL_TOKEN`. Cinemas need `GEOAPIFY_API_KEY`, while weather works without a key. Use the existing Reverb variables documented in setup, including `BROADCAST_CONNECTION=reverb`, matching public Vite connection settings and a dedicated database `broadcasts` worker. Azure needs `AZURE_LANGUAGE_ENDPOINT`, `AZURE_LANGUAGE_KEY` and the existing `AZURE_LANGUAGE_API_VERSION` plus the `sentiment` worker. Azure and Reverb workers are launched automatically by `start.ps1` when preflight is ready.

## Five-minute presentation flow

1. Sign in with two verified accounts in separate browsers. Create a Movie Night scheduled for tomorrow, invite the guest and accept in their browser.
2. Open the night and click **Generate suggestions** in **Find Our Match**. Two users see popular discovery. For the personalized path, invite a third verified user. Have all three rate two films in the same genre, such as `Inception` and `Interstellar`, and individually choose **Share ratings for this night** before generating. Refresh after withdrawing to demonstrate the general picks.
3. As host, use **Add to shortlist** on a suggestion. Both users vote. Finalize the top movie as host and confirm the detail is read-only.
4. Open the discussion on a movie in both browsers. Wait for the live presence status, exchange messages and reload to show persisted history.
5. In **For You**, search for **Beirut** in the weather picker. In **Nearby Cinemas**, select the same city, expand a cinema, show the map and verify that the directions link points to that venue.
6. Open **Discover → Upcoming**, choose a future release and download **Add to calendar**. The export is an all-day event in the displayed release date.
7. In **AI Concierge**, ask **Show me movies directed by Christopher Nolan** and follow with **Only after 2015**. Basic mode can demonstrate both requests with live Catalog data. The full AI path uses `CONCIERGE_API_KEY` or the supported `OPENAI_API_KEY` in Core, with optional `CONCIERGE_ENDPOINT` and `CONCIERGE_MODEL` for an OpenAI-compatible provider. Keep those keys server-side.

## Provider results

| Integration | Classification | Evidence |
| --- | --- | --- |
| TMDB and Catalog | Verified live | Popular and Upcoming each returned 20 movies. Search resolved Inception and advanced discovery applied the science-fiction genre, year, runtime, rating and sort filters. Inception returned poster and backdrop metadata, 12 cast members, Christopher Nolan, a trailer and six related films. Administrator refresh succeeded. Internal Catalog returned 403 without its token. Browser requests used the SPA and Core service origins. PostgreSQL retained 123 movie rows in the sample. |
| Open-Meteo | Verified live | Beirut resolved to Rain and Paris to Cloudy skies. Each returned six Catalog suggestions. The For You heading stayed visible during a deliberately delayed browser weather request. Provider unavailability and account scoping are covered by automated tests. |
| Geoapify | Verified live | Beirut rendered ten cinema choices and an 800 × 480 map in the browser. Expanding a venue exposed a directions link with that venue as the destination. Missing credentials, empty results and provider failures are covered by automated tests. |
| Azure Language | Verified live | Three dedicated consenting reviews moved through the database worker and produced one positive, one neutral and one negative result. Public category counts were suppressed at one and two completed analyses. Moderation hid and restored a review. Withdrawal preserved the review and reset its analysis, and editing and deletion invalidated the old analysis. |
| Release calendar | Verified live export | The Upcoming result for Avengers: Doomsday exported one `VEVENT` with `DTSTART;VALUE=DATE:20261216`, a UTC `DTSTAMP`, a UID and the movie title. A calendar application import was unavailable in the test environment. |
| Reverb | Verified live | Two isolated browser contexts joined the same presence channel and exchanged messages. An empty room recovered its first message after reconnect. A later reconnect recovered a missed message and removed a previously loaded body hidden while offline. The next reconnect restored the body. Reload confirmed persistence and nonce replay created no duplicate. Leave, logout, account switching and room-ban authorization checks passed. A separate live check confirmed an admin restriction invalidated the existing session and a ban rejected subsequent channel authorization. Restoring the account did not restore the old session. |
| Firebase | Blocked by configuration | Firebase config is present in the existing environment. A dedicated authorized Firebase test identity and OAuth/MFA interaction were unavailable. Legacy session and CSRF were exercised live. Firebase app flows have automated coverage. |
| SMTP delivery | Blocked by configuration | A dedicated authorized inbox was unavailable. The fixture used the log mailer. Configured SMTP delivery and Firebase verification/reset messages remain unverified. |
| Concierge Basic | Verified live | A Nolan request returned eight verified titles. “Only after 2015” preserved the director context and returned four movies from 2017 onward. An essay request returned a prompt to ask about movies. |
| Concierge AI | Blocked by configuration | Neither server-side Concierge key was set. Timeout, unavailable-provider behavior and rate limiting are covered by automated tests. |

## Representative timings

These are single local observations on a Windows development stack. HTTP durations include PHP, transport and upstream work on misses. Browser interaction time includes UI and network scheduling.

| Path | Observed |
| --- | --- |
| Core TMDB Popular, cold then warm | 1.10 s and 0.54 s |
| Authenticated internal Catalog Popular, warm | 0.26–0.27 s |
| Catalog service cached lookup without HTTP | 1.19 ms after PHP bootstrap. Two lookups and a TTL check increased Redis hits by three with no additional misses. |
| Catalog PostgreSQL indexed lookup | 0.09 ms execution time |
| Redis container ping | About 0.20 ms average |
| Beirut weather, cold then warm | 2.11 s and 0.89 s |
| Beirut cinemas, cold then warm | 1.69 s and 0.38 s |
| Beirut static map, cold then warm | 3.92 s and 0.49 s |
| Azure consent to observed worker completion | 2.02–3.96 s, including HTTP polling |
| Reverb send to peer browser message | 5.35 s under concurrent local checks, including the send request and UI. Local broadcast jobs sampled at 23–27 ms from worker start to completion. |
| Concierge Nolan request and follow-up | 1.82 s and 1.09 s |
| Personalized group first and repeat | 3.63 s and 1.24 s, with identical ordered movies |
| Two-person browser match | 4.96 s from click to ten cards in the development SPA |

The match panel was checked before and after generation at 390, 768, 1024 and 1440 px. There was no horizontal overflow or card overlap. The grid used two, three, three and four columns respectively. The completed two-user screening verified invitation acceptance, host nomination, both votes and finalization. The three-user live check verified fixed ordering and fallback after withdrawal. See the [Movie Night contract](../api/movie-nights.md#m84-group-movie-match).

Two live Reverb failures were corrected. Echo now receives the Pusher constructor through the constructor option, and Core serves credentialed CORS preflight for `/broadcasting/auth` from the configured SPA origin. Reconnect also revalidates loaded message IDs after presence authorization, so it catches visibility changes to messages older than the newest cursor. The sentiment withdrawal control closes the gap between editing a review and withdrawing consent while keeping the review as written.

## Automated verification

| Check | Result |
| --- | --- |
| Focused Core PHPUnit suite on PostgreSQL | 250 passed, 2,559 assertions across Group Movie Match, Movie Night, discussion, sentiment, weather, cinemas, calendar and Concierge |
| Additional Core regressions on PostgreSQL | 97 passed and 2 skipped in recommendation, invitation, RSVP, Firebase and email verification tests. The final Movie Night foundation and route inventory rerun passed 27 tests, including migration rollback and preservation of existing votes. |
| Catalog suite on PostgreSQL | 154 passed, 3 skipped pending explicit Redis opt-in |
| Real isolated Redis suites | All 6 Core and 3 Catalog tests passed with disposable PostgreSQL and Redis |
| Frontend `npm test -- --reporter=dot` | 1,020 passed across 50 files, including the match loading and error regression and offline discussion reconciliation |
| Frontend `npm run lint`, `npx tsc -b --noEmit` and `npm run build` | Passed |
| Scoped Pint and `git diff --check` | Passed |

The Core filter ran through `php -d memory_limit=512M vendor/bin/phpunit --no-progress --filter …` using the disposable PostgreSQL settings in [Windows setup](setup.md#disposable-tests).

The broad Core run reported two failures in the existing Movie Night route inventory and foundation rollback tests. The inventory now includes the three new routes, and the rollback test reverses the new dependent migration before dropping the foundation tables. Both tests passed on the focused rerun. The broad suite was not repeated afterward.

## Changed areas

- Core Movie Nights adds `GroupMovieMatch`, its HTTP controller and consent request, three routes and a named rate limit. The migration adds the consent table, a release column and the rating sample index. RSVP decline removes consent.
- React Movie Nights adds a panel that uses existing movie cards, account-scoped requests and nomination commands.
- Discussion updates the history request/controller/service, Core CORS configuration, the Echo adapter and frontend reconciliation. Review sentiment adds an owner withdrawal route and the Community Tone control.
- The feature and regression tests cover the new APIs, route registration, consent and withdrawal, closed events, deterministic order, nomination, account boundaries, CORS and reconnect visibility. The roadmap and API contracts record the local rollout.

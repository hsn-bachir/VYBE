# M8.3 Movie Concierge and Popular in Your Circle

## Movie Concierge

- **Route** `/concierge` in the SPA, loaded on navigation.
- **API** `POST /api/v1/me/movie-concierge` for signed-in, verified users. Uses the existing Sanctum cookie and CSRF flow and Redis-backed limits of 8 requests per minute per account and 30 per IP.
- **Input** A JSON `prompt` of 1–400 characters. Optional `context` contains up to three previous user prompts, each at most 400 characters. Optional `city_id` is an Open-Meteo city identifier from the For You weather picker.
- **Success** `data` has a Core-written `message`, up to eight verified Catalog `movies`, and `notes` identifying limitations. `meta.interpreter` is `ai` or `basic`. The conversation lives in React state and can be reset. Account changes discard the conversation and cancel its pending request.
- **Errors** Invalid inputs return 422. Upstream AI errors, invalid interpretations and quota failures return 503 `CONCIERGE_AI_UNAVAILABLE`. Catalog or weather failures return 503 `CONCIERGE_SOURCE_UNAVAILABLE`. Results use private, no-store responses.

| Request | Retrieval and limits |
| --- | --- |
| Movie title | Existing Catalog title search. Quoted titles work in basic mode. |
| Genres, years, runtime and TMDB rating | Apply together through Advanced Discover. Time ranges are in minutes, dates use year bounds, and TMDB ratings are on a 10-point scale. |
| Actor or director | Catalog looks for exact names on the first TMDB search page. For shared names it prioritizes the matching department and resolves a clearly more prominent result when available. It then verifies the requested role in movie credits. Unresolved or unmatched names produce no picks. |
| Similar movies or Favorites | Resolve one exact title or use the latest favorite, then read existing Catalog related movies. |
| Personal preferences | Reuse the existing For You service and ranking. |
| Unwatched or explicit exclusions | Core filters its current watch history and requested Catalog titles after retrieval. |
| Weather | A described rainy mood uses an editorial genre pairing. Current conditions use the selected city passed from For You. |

Genre and runtime combinations use Discover. Other modes support compatible year, rating and exclusion checks and disclose unavailable filters. Plot elements, streaming availability, exact release days and similar subjective constraints are not verified. Cards only contain Catalog data. The assistant does not execute AI-generated commands or URLs.

### Provider configuration

The server integrates one OpenAI Chat Completions provider using structured output. Core validates the returned fields again before making Catalog requests. The model receives only the submitted prompts and their bounded conversational context. Core handles private preferences, library exclusions and weather context directly. [OpenAI structured output reference](https://developers.openai.com/api/docs/guides/structured-outputs?api-mode=chat)

| Backend-only variable | Value |
| --- | --- |
| `CONCIERGE_API_KEY` | Optional API key. The existing process variable `OPENAI_API_KEY` can also supply it. |
| `CONCIERGE_ENDPOINT` | HTTPS endpoint, default `https://api.openai.com/v1/chat/completions`. |
| `CONCIERGE_MODEL` | Structured-output-capable model, default `gpt-4.1-mini`. |

With no key, common English discovery prompts use a deterministic parser and the UI displays Basic mode. The configured provider is called only on submission. A provider error displays retry feedback. This checkout did not expose a model key, so automated AI tests use mocked responses. Basic mode can demonstrate discovery using a working local Catalog.

## Popular in Your Circle

**API** `GET /api/v1/me/recommendations/social` uses the existing verified-session middleware and library read rate limit. Response items are `{movie, watched_by}`. `meta.metadata_unavailable` marks a failed metadata lookup. The separate React query loads independently of For You, uses an owner key, and refetches after follow or Watched changes and on return or focus.

**Sharing** The existing `GET/PATCH /api/v1/me/activity-privacy` contract adds the optional boolean setting `share_watched`. It defaults off for everyone and applies only to followers' Circle aggregates. Enabling captures the current watched-row ID watermark under the same account lock used for Watched writes. Only subsequent rows can qualify. Disabling clears consent, and enabling again starts a new boundary. Watched history and individual viewer identities remain private. The public activity feed and profile do not receive a watched item.

**Ranking** Core counts distinct eligible followed users who marked a movie watched in the last 30 days. The actor must still be verified, active, and opted in. Core removes movies already watched by the requesting viewer. It sorts by count, newest eligible watch, then movie ID ascending. At most 36 ranked candidates go into one Catalog summary request. Core rechecks eligibility and ordering after that request and returns at most 12 available movies. Unfollow, consent withdrawal, deletion, account restrictions and own watch state take effect on the next authoritative read. The response is account-scoped and private, with no Redis cache of ranking or membership. Redis remains in use for sessions, throttles and Catalog cache entries.

**Internal Catalog API** `GET /api/internal/v1/movies/contributor?name=…&role=actor|director` uses Core's existing service token. It returns an ordinary movie listing. Catalog resolves and caches contributor movie credits and never receives account IDs or activity. Run the updated Catalog alongside Core.

## Local setup and presentation

Use the existing ignored environment files and local Redis/PostgreSQL settings. Apply the one additive migration in Core, then restart the application. The migration has no backfill.

~~~powershell
docker compose -f compose.postgres-dev.yml up -d --wait
Push-Location backend
php artisan migrate --path=database/migrations/2026_12_04_000001_add_watched_sharing_to_user_activity_settings.php
Pop-Location
.\start.ps1 -CheckOnly
.\start.ps1
~~~

1. Sign in to open **AI Concierge**. Try a comedy under 90 minutes, then “Only movies after 2020.” Open a verified card. Try a Nolan director search or switch to For You for weather context.
2. In an opted-in account, open **Profile → Activity sharing → Watched activity**, then mark a movie newly watched. From a second eligible account that follows it, open **For You → Popular in Your Circle**. Verify that marking the same movie watched or unfollowing removes it. Use separate browser profiles when testing two accounts.
3. Use fresh local Catalog data for the demonstration. Basic mode will be labeled if a provider key is unavailable. A live AI demonstration needs a valid model credential.

## Verification

Run Core with a disposable database from the [test setup](../development/setup.md#disposable-tests) and use `php artisan test --filter='MovieConciergeTest|SocialRecommendationsTest|ActivityPrivacyTest|ActivityMigrationTest|RecommendationsTest'`. For the Redis pass, use a dedicated test Redis on port 56380, `CACHE_STORE=redis`, and a fresh test cache prefix. From Catalog, run `php artisan test`. From React, run `npm test -- --reporter=dot`, `npm run lint`, `npx tsc -b --noEmit` and `npm run build`.

| Check | Result |
| --- | --- |
| Core SQLite focused regression | 97 passed, 989 assertions |
| Core PostgreSQL with real Redis | 13 passed, 176 assertions |
| Catalog SQLite full suite | 151 passed, 6 skipped |
| Catalog PostgreSQL focused regression | 109 passed, 439 assertions |
| React suite | 1,018 passed, lint, types and build passed |
| Scoped PHP Pint and Git whitespace | Passed |
| Browser fixture | 390, 768, 1024 and 1440 px. Loading, retry, follow-up and reset worked. Circle failure left For You visible. Both layouts stayed within the viewport. |

Applied the migration to the verified local Core database. A real Basic-mode comedy request returned eight Catalog picks. Live TMDB contributor search returned several exact Christopher Nolan names. Catalog applied the shared-name rule and the new live request returned eight verified directing credits, including Interstellar, Inception and The Dark Knight. Browser interaction checks and automated AI checks used fake upstream responses. Live OpenAI remains unverified because no key was configured.

The change touches Core routing, request and provider integration, recommendation services, privacy projection and one migration. Catalog adds the internal contributor lookup in its API, client and service. React adds the lazy Concierge page, Circle query and section, consent control and existing mutation refresh hooks. The work is on `feature/m8-intelligent-social-discovery` based on merged `dev` at `bc5046d`.

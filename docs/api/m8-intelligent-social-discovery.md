# M8.3 Movie Concierge and Popular in Your Circle

## Movie Concierge

- **Route** The signed-in app shell opens the floating Concierge. The legacy `/concierge` URL opens it on For You.
- **API** `POST /api/v1/me/movie-concierge` for signed-in, verified users. Uses the existing Sanctum cookie and CSRF flow and Redis-backed limits of 8 requests per minute per account and 30 per IP.
- **Input** A JSON `prompt` of 1–400 characters. Optional `context` contains up to three previous user prompts, each at most 400 characters. Optional weather context is either an Open-Meteo `city_id` or a `device_location` object with validated latitude and longitude from a Discover location tab. Optional `context_movie_id` is a positive 32-bit TMDB ID.
- **Success** `data` has a Core-written `message`, up to eight verified Catalog `movies`, and `notes` identifying limitations. A verified reference adds `data.reference_movie` with its `tmdb_id` and `title`. `meta.interpreter` is `ai` or `basic`. The conversation lives in React state and can be reset. Account changes discard the conversation and cancel its pending request.
- **Errors** Invalid inputs return 422. Upstream AI errors, invalid interpretations and quota failures return 503 `CONCIERGE_AI_UNAVAILABLE`. Catalog or weather failures return 503 `CONCIERGE_SOURCE_UNAVAILABLE`. Results use private, no-store responses.

| Request | Retrieval and limits |
| --- | --- |
| Movie title | Existing Catalog title search. Quoted titles work in basic mode. |
| Genres, years, runtime and TMDB rating | Apply together through Advanced Discover. Time ranges are in minutes, dates use year bounds, and TMDB ratings are on a 10-point scale. |
| Actor or director | Catalog looks for exact names on the first TMDB search page. For shared names it prioritizes the matching department and resolves a clearly more prominent result when available. It then verifies the requested role in movie credits. Unresolved or unmatched names produce no picks. |
| Similar movies or Favorites | Resolve one exact title or use the latest favorite, then read existing Catalog related movies. |
| Personal preferences | Reuse the existing For You service and ranking. |
| Unwatched or explicit exclusions | Core filters its current watch history and requested Catalog titles after retrieval. |
| Weather | A described rainy mood uses an editorial genre pairing. Current conditions use the context selected in Discover → Weather Picks or Nearby Cinemas. |

Genre and runtime combinations use Discover. Other modes support compatible year, rating and exclusion checks and disclose unavailable filters. Plot elements, streaming availability, exact release days and similar subjective constraints are not verified. Cards only contain Catalog data. The assistant does not execute AI-generated commands or URLs.

### Provider configuration

Concierge opens from the signed-in app shell. Chat and the selected city or approximate device location stay in memory for the current account across page navigation. Logout and account changes clear both. The former `/concierge` address opens For You and the assistant for eligible users.

### Movie context and Surprise Me

An explicit reference takes precedence over a verified reference already used in the conversation, followed by the current detail page. Use the title with a parenthesized release year if multiple Catalog movies have the same title. The indicator can be cleared or switched to the current page. Core resolves context only for relevant requests through existing Catalog endpoints. Related films use Catalog's related results. Shorter picks use a verified reference runtime and genre filters. Actor and director requests use the first listed credit when the user has not named a person. Core matches the credited person by ID in candidate credits. Plot complexity is unverified. The model receives the submitted prompts and up to three prior prompts, with movie IDs, credits and account data kept in Core.

Surprise Me in For You and in the chat uses the same owner-scoped recommendation feed. An existing fresh feed can serve both actions. The feed already removes watched, saved and rated movies. The picker deduplicates by TMDB ID, prefers taste-specific sections before using other eligible options, and cycles through unseen titles in memory for the current account. Cold-start picks are labeled General discovery. No AI interpretation is required.

### Voice dictation

Verified sessions send `POST /api/v1/me/movie-concierge/transcribe` with CSRF and the multipart `audio` field. A successful response is `200 {data: {text}}` and can be edited in the composer before sending. Both the audio and transcription are request-local in Core. Responses use `Cache-Control: no-store, private`.

The upload is limited to 1 MiB. Core checks detected MIME and container characteristics for WebM, MP4/M4A, Ogg and WAV. The browser stops recording after 30 seconds, and Core rejects transcripts with reported duration above 30.5 seconds to allow encoder padding. Local limits are four per account and twelve per IP per minute on a dedicated bucket backed by the normal Redis limiter. Invalid inputs return 422, while rate limits return 429. Missing provider configuration and provider unavailability return separate 503 codes.

Core sends the multipart recording to Groq's fixed transcription endpoint with `whisper-large-v3-turbo` and automatic language detection. It reuses the chat key only when the existing chat configuration targets Groq over HTTPS. `CONCIERGE_TRANSCRIPTION_ENABLED` defaults to `true`, and `CONCIERGE_TRANSCRIPTION_MODEL` configures the transcription model independently. [Groq speech-to-text documentation](https://console.groq.com/docs/speech-to-text)

Core uses the Chat Completions API with strict JSON Schema on OpenAI or Groq. Core validates the returned intent before requesting verified movie records from Catalog. The model receives only the submitted prompts and their bounded conversational context. Core handles private preferences, library exclusions and weather context directly. [OpenAI structured outputs](https://developers.openai.com/api/docs/guides/structured-outputs?api-mode=chat) · [Groq structured outputs](https://console.groq.com/docs/structured-outputs)

| Backend-only variable | Value |
| --- | --- |
| `CONCIERGE_API_KEY` | Optional key for the selected provider. Put the Groq key here when using Groq. `OPENAI_API_KEY` remains a fallback for OpenAI. |
| `CONCIERGE_ENDPOINT` | HTTPS endpoint, default `https://api.openai.com/v1/chat/completions`. |
| `CONCIERGE_MODEL` | Structured-output-capable model. Defaults to `gpt-4.1-mini` for OpenAI or `openai/gpt-oss-20b` for Groq. |

Set these values in the ignored `backend/.env` to use Groq. Fill in the key privately and restart Core. Clear Laravel's config cache if it is enabled.

~~~dotenv
CONCIERGE_API_KEY=
CONCIERGE_ENDPOINT=https://api.groq.com/openai/v1/chat/completions
CONCIERGE_MODEL=openai/gpt-oss-20b
~~~

Groq requests omit `store`. Groq GPT-OSS requests use low reasoning effort, omit reasoning from the response, and allow up to 1,024 completion tokens for reasoning and the JSON result. OpenAI retains `store: false` and the 500-token limit. [Groq reasoning parameters](https://console.groq.com/docs/reasoning)

With no key for the selected provider, common English discovery prompts use the Basic parser. Core calls the provider only on submission and shows retry feedback for provider errors.

Live Groq verification on December 4, 2026 returned validated intent for a comedy request and a release-year follow-up in 1.33 and 1.47 seconds. The follow-up kept the genre and runtime limit. Automated provider tests cover the OpenAI request and verified Catalog retrieval for both providers.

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

1. Sign in to open **AI Concierge**. Try a comedy under 90 minutes, then “Only movies after 2020.” Open a verified card. Try a Nolan director search or use Discover → Weather Picks for weather context.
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

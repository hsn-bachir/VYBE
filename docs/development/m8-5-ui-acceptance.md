# M8.5 UI unification and navigation

Signed-in navigation is **Home · Discover · For You · Community · Library**. Guests get Home, Discover and Community. Discover groups Movies and Nearby Cinemas. Community groups Activity, People, public Collections and Movie Nights. Library retains personal collections, Favorites, Watchlist and Watched. The avatar menu uses existing profile, privacy and provider settings and shows Administration only to eligible administrators or moderators.

## Routes and privacy

- The original `/activity`, `/collections` and `/movie-nights` dashboard addresses redirect to the corresponding Community views. Activity preserves legacy people searches and feed filters. Public collection details, Movie Night creation and details, and notification destinations retain their existing routes.
- `/cinemas` redirects to `/discover/cinemas`. The city picker reuses the existing validated city search. Cinema and map requests start after the user selects or explicitly uses a city. The Movie Night creation page and upcoming film details link to venue discovery.
- `/concierge` redirects to For You and opens the floating assistant. The assistant uses the existing Core endpoint and verified Catalog summary records. Conversation and city state stay in memory under the current account. A new browser identity clears both. A panel close retains the conversation. An unrelated route starts neither weather nor cinema requests.

## For You

The frontend previously placed weather ahead of its main feed. It still rendered only the sections supplied by Core. A read-only aggregate against hosted Neon found two eligible accounts, neither with two strong ratings. One account had watchlist evidence and neither had Favorites evidence. A single watchlist entry can produce a related row when Catalog supplies eligible similar results. Genre and contributor affinities need repeated strong evidence, and contributor rows also need cached credits and matching candidates. Missing rows on a lightly used account can therefore be expected. The aggregate did not attribute preference data to individual users.

The main feed now precedes Circle and weather. Existing section IDs appear in the requested sequence, with titles taken from Core. Current candidate pools and scoring are reused. Core projects up to 12 ranked movies per personal section, and the UI caps Circle at 12 and weather at six. The reels use native horizontal scrolling, focusable arrow controls, reduced-motion behavior and movie actions inside a disclosure.

## Browser and provider evidence

Hosted Neon and local Redis served the guest smoke test, including Home movie cards, Discover, public Community collections and the legacy collection redirect. The three guest destinations stayed on one line at 390, 768, 1024 and 1440 px. Successful credentialed Firebase coverage requires a designated hosted test account. Signed-in checks used disposable PostgreSQL and Redis, legacy fixture sessions, and live TMDB, Groq, Open-Meteo and Geoapify.

| Flow | Observed |
| --- | --- |
| Recommendations | The empty fixture returned 12 general picks. Three real movie ratings produced 12 Top, eight Loved and 12 Genre cards. Core returned the same ordered data on repeat, with 1.96 s cold and 0.39 s warm HTTP times. |
| Concierge | Groq returned eight verified Nolan titles and four post-2015 titles on follow-up. The thread survived closing and navigating to Community. Switching accounts opened an empty thread. The legacy Concierge link opened the dock. |
| Shared city and cinemas | Beirut provided six weather picks. The assistant received the same city ID and returned eight verified movies for the current weather. Discover reused Beirut after an explicit click and displayed ten venues, an 800 px map and directions. |
| Community and Library | People search and Follow worked through the legacy Activity link, and the public profile returned to People. Review filtering, a complete two-user Movie Night workflow, a notification deep link and the Personal Library tabs worked. |
| Circle and Discover | One consenting followed member produced one Circle card. Advanced Discover returned 20 upcoming science-fiction films for the selected sort and genre. |
| Responsive views | The For You reel displayed 2, 3, 4 and 6 whole cards at 390, 768, 1024 and 1440 px. The open chat stayed in bounds at every width. The cinema results stacked on mobile and used parallel list/map columns on desktop. |

## Change inventory

- App layout, primary and secondary navigation, Community and Discover route layout, and compatibility redirects.
- Existing Activity, People, public Collections, Movie Nights, Movie Details, Profile and Library route integrations.
- For You, shared movie carousel and skeleton, the Core projection cap, and weather ordering.
- Floating Concierge, account-scoped shared city, and the existing cinema result layout.
- Navigation and recommendation regression tests and updated API and roadmap references.

Planning and social writes during browser verification were confined to the disposable application.

## Automated verification

All 1,022 frontend tests passed. The 40 focused Core tests covered recommendation feeds, social recommendations, weather, cinemas and Concierge, including the Basic-mode warm-evening request without a city. TypeScript, lint, the production build, scoped Pint and Git whitespace checks passed.

# M8.5.1 cinematic UI and navigation acceptance

Checked on 2026-12-04 on `feature/m8-4-group-match-integrations` with the existing working tree edits in place. The changes cover the weather and maps portions of university item 7 and the social activity portions of item 9.

## Changes

- Discover has Movies, Weather Picks, and Nearby Cinemas. For You retains personal and Circle recommendations. The same secondary tab component styles Discover, Community, and Library.
- The two location views share in-memory location selection with Concierge. The browser offers device location on entry and keeps city search available. Core uses CSRF-protected POST bodies for rounded coordinates and retains the city ID GET contracts. A confirmed failure on the redundant Open-Meteo city lookup was fixed by reusing the city result already validated during search.
- Community adds a guest-readable For Everyone feed. The Following feed retains its signed-in access and follow scope. Core checks activity consent, actor eligibility, source ownership, and current visibility before and after the existing Catalog batches. The feed uses separate cursors and query keys. Activity settings disclose the public feed audience.
- Recommendation carousels snap to full cards with circular controls, contextual edge fades, keyboard focus, hidden native scrollbars, and compact film actions. Activity cards group identity, type, and timestamp with their content. Library identifies Favorites and shows the VYBE symbol for empty collections.
- The checked-in shell before M8.5 rendered independent Admin, username, and Sign out controls and had no persistent Concierge launcher. That shell matches the reported symptoms. The original screenshot's session and bundle were unavailable for inspection. The current browser showed Search, Notifications, and the avatar on the header, with account controls in the menu. The eligible launcher is mounted in the document overlay layer, outside page-level clipping and stacking contexts.

## Browser

The running hosted Neon, Redis, and Firebase configuration served Home, Discover Movies, public Community activity, and public collections. Core and Catalog health, Vite, Reverb, and both queue workers were verified. The launcher reported each dependency ready before detecting that the existing launcher owned the workspace.

Signed-in checks used disposable PostgreSQL and Redis with legacy fixture accounts and the actual TMDB, Open-Meteo, Geoapify, and Groq configurations. Chromium used synthetic device coordinates. Live checks returned six Weather Picks, ten nearby cinemas, a static cinema map, and eight Catalog-verified titles from a Groq comedy prompt. A live Groq weather request also used the shared device location in Core. The assistant opened, minimized, and restored the conversation across navigation. For Everyone showed opted-in activity from followed and non-followed fixture accounts. Following showed activity from the followed account only.

| Viewport | Complete For You cards before and after scrolling | Screenshot |
| --- | ---: | --- |
| 390 px | 2 | [For You](../../.playwright-mcp/m851-for-you-390.png) |
| 768 px | 3 | [For You](../../.playwright-mcp/m851-for-you-768.png) |
| 1024 px | 4 | [For You](../../.playwright-mcp/m851-for-you-1024.png) |
| 1440 px | 6 | [For You](../../.playwright-mcp/m851-for-you-1440.png) |
| 1728 px | 6 | [For You](../../.playwright-mcp/m851-for-you-1728.png) |

Reviewed the screenshots and checked viewport bounds for Home, Discover Movies, Weather Picks, Nearby Cinemas, For You, both Community feeds, People, Collections, Movie Nights, and Library. Keyboard focus and arrow scrolling worked on the carousel. The right fade disappeared at the last page and the left fade disappeared at the first page.

The Discover filters opened and closed within the viewport at all five widths. Location checks covered Chromium permission granted and denied, plus simulated missing geolocation and timeout. On denial, the manual Beirut search returned ten live cinema results based on the city centre. Logout cleared the launcher, and signing in as the moderator left the prior location and conversation cleared.

[Home with avatar menu](../../.playwright-mcp/m851-account-home-1440.png) · [Discover](../../.playwright-mcp/m851-discover-390.png) · [Weather Picks](../../.playwright-mcp/m851-weather-1440.png) · [Nearby Cinemas](../../.playwright-mcp/m851-cinemas-1440.png) · [City fallback](../../.playwright-mcp/m851-cinemas-city-390.png) · [For Everyone](../../.playwright-mcp/m851-everyone-390.png) · [Following](../../.playwright-mcp/m851-following-1440.png) · [People](../../.playwright-mcp/m851-people-1440.png) · [Public collections](../../.playwright-mcp/m851-collections-1440.png) · [Movie Nights](../../.playwright-mcp/m851-movie-nights-1440.png) · [Library with avatar menu](../../.playwright-mcp/m851-library-account-390.png) · [Concierge](../../.playwright-mcp/m851-concierge-1440.png)

## Automated checks and scope

- Frontend `npm test -- --reporter=dot` passed 1,022 tests. `npm run lint`, `npx tsc -b --noEmit`, and `npm run build` passed.
- Core passed 297 tests and 3,150 assertions with `php artisan test --compact --no-ansi --filter 'ActivityFeedTest|ActivityPrivacyTest|ActivityRecordingTest|WeatherSuggestionsTest|NearbyCinemasTest|MovieConciergeTest'` against an explicitly disposable loopback PostgreSQL database. SQLite also passed the 30 location and Concierge tests.
- The API contracts are documented in [weather suggestions](../api/weather-suggestions.md), [nearby cinemas](../api/nearby-cinemas.md), [social contracts](../api/social-contracts.md#m851-community-feed), and [Concierge](../api/m8-intelligent-social-discovery.md).
- The change requires no migration or environment update. Hosted data, credentials, and the running launcher were preserved. Signed-in Firebase acceptance on the hosted stack and cross-browser rendering remain unverified.

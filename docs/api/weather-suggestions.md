# Weather-inspired movie suggestions (M6.1)

Weather Picks is a Discover tab at `/discover/weather`. It uses the existing token-protected Catalog Discover endpoint and Open-Meteo through Core. Personal and Circle recommendations use their existing endpoints and caches.

## Core endpoints

The routes require the existing Sanctum session, account-access and verified-email middleware, and the `library-read` throttle. POST requires CSRF. Responses use `Cache-Control: no-store, private`. Restricted accounts retain the existing read access.

| Request | Success | Errors |
| --- | --- | --- |
| `GET /api/v1/me/weather/cities?query=Beirut` | `200 {data: [{id, name, country, region, label}]}`; at most five matches | 401 guest, 403 unverified/banned, 422 invalid query, 429 throttled, 503 `WEATHER_UNAVAILABLE` |
| `GET /api/v1/me/weather/suggestions?city_id=276781` | `200 {data: {city: {id, name, label}, weather: {condition, observed_at, reason, genres}, movies: [...]}, meta: {attribution}}` | 401/403/422/429 as above, 404 `CITY_NOT_FOUND`, 503 `WEATHER_UNAVAILABLE` or Catalog `UPSTREAM_UNAVAILABLE` |
| `POST /api/v1/me/weather/suggestions` | Same DTO, with `city.id: null` and `city.label: "Approximate device location"` | 401/403/422/429 and the same provider errors |

City search accepts 2–80 characters of letters, digits, spaces, commas, periods, apostrophes and hyphens. For the GET route, `city_id` is a positive 32-bit integer from Open-Meteo geocoding. The device POST body is `{latitude, longitude}`, bounded to ±90 and ±180 respectively. Core rounds both coordinates to three decimals and uses them directly for the forecast. `observed_at` is an ISO 8601 UTC timestamp. Up to six poster-bearing movies use the existing Catalog summary DTO and provider order.

## Editorial selection and privacy

| Observed WMO codes | Display condition | Editorial TMDB genres |
| --- | --- | --- |
| 0–1 | Clear skies | Adventure (12), Comedy (35) |
| 2–3 | Cloudy skies | Drama (18), Fantasy (14) |
| 45, 48 | Fog | Mystery (9648), Thriller (53) |
| 51, 53, 55–57, 61, 63, 65–67, 80–82 | Rain | Drama (18), Romance (10749) |
| 71, 73, 75, 77, 85, 86 | Snow | Family (10751), Fantasy (14) |
| 95–99 | Thunderstorms | Action (28), Thriller (53) |
| Other codes | Changing skies | Adventure (12), Drama (18) |

The text says these genres are **inspired by** the condition; it does not claim a scientific relation or alter personalized scores. Core requests one Catalog Discover page with `category=popular`, `page=1`, the two genre IDs and `genre_match=any`. Core then excludes the signed-in owner's current rated, watched, watchlisted, and collection movies, plus titles without a poster. Exclusions are read **after** the Catalog call. The personalized payload is never put in a shared server cache. An empty match returns an empty array with the weather context.

Open-Meteo city-search and city-ID results are cached for 24 hours and city forecasts for 10 minutes. Selecting a search result uses its already validated city coordinates and avoids a second geocoding call. Device forecasts bypass the shared cache. Each provider request has a 2-second connect timeout and 5-second total timeout. Catalog retains its existing Discover budget and error translation. The browser keeps the selected city or rounded device location in memory for the current account. The two Discover location views request browser permission on first entry when available, and keep city search available during permission requests and errors. Location requires a secure browser context, including localhost for development.

Sources and attribution: [Open-Meteo geocoding](https://open-meteo.com/en/docs/geocoding-api), [forecast/current weather and WMO codes](https://open-meteo.com/en/docs), [Open-Meteo attribution and usage terms](https://open-meteo.com/en/pricing). Open-Meteo's location data is based on [GeoNames](https://www.geonames.org/). The UI links both providers and labels the genre pairing as VYBE editorial. Review Open-Meteo's commercial plan and terms before a commercial deployment.

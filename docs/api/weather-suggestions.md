# Weather-inspired movie suggestions (M6.1)

Weather suggestions are an optional, separate For You section. They do not change `GET /api/v1/me/recommendations`, its scores, or its caches. The browser calls only Core; Core calls Open-Meteo and the existing token-protected Catalog Discover endpoint. Catalog alone calls TMDB.

## Core endpoints

Both endpoints require the existing Sanctum session, account-access and verified-email middleware, and the `library-read` throttle. Responses use `Cache-Control: no-store, private`. Restricted accounts retain the existing read access. No coordinates, raw user preferences, service token, or provider response body are returned.

| Request | Success | Errors |
| --- | --- | --- |
| `GET /api/v1/me/weather/cities?query=Beirut` | `200 {data: [{id, name, country, region, label}]}`; at most five matches | 401 guest, 403 unverified/banned, 422 invalid query, 429 throttled, 503 `WEATHER_UNAVAILABLE` |
| `GET /api/v1/me/weather/suggestions?city_id=276781` | `200 {data: {city: {id, name, label}, weather: {condition, observed_at, reason, genres}, movies: [...]}, meta: {attribution}}` | 401/403/422/429 as above, 404 `CITY_NOT_FOUND`, 503 `WEATHER_UNAVAILABLE` or Catalog `UPSTREAM_UNAVAILABLE` |

City search accepts 2–80 characters of letters, digits, spaces, commas, periods, apostrophes and hyphens. `city_id` must be a positive 32-bit integer from a selected geocoding result. Core resolves the ID at Open-Meteo; the browser cannot submit latitude or longitude. The city name and label are display fields; `observed_at` is an ISO 8601 UTC timestamp from Open-Meteo's current weather response. The movie DTO is the existing Catalog summary DTO. Up to six poster-bearing movies are returned, in Catalog's provider order.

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

Open-Meteo city-search and city-ID results are cached for 24 hours; current weather is cached for 10 minutes. Only shared provider data is cached. Each miss makes one bounded HTTPS request with a 2-second connect timeout and 5-second total timeout; malformed responses, transport failure and non-200 responses become a safe 503. Catalog retains its existing bounded Discover budget and error translation. No city selection, coordinate, or precise location is stored in Core's user tables or browser persistent storage. The page only queries after a manual city search and selection.

Sources and attribution: [Open-Meteo geocoding](https://open-meteo.com/en/docs/geocoding-api), [forecast/current weather and WMO codes](https://open-meteo.com/en/docs), [Open-Meteo attribution and usage terms](https://open-meteo.com/en/pricing). Open-Meteo's location data is based on [GeoNames](https://www.geonames.org/). The UI links both providers and labels the genre pairing as VYBE editorial. Review Open-Meteo's commercial plan and terms before a commercial deployment.

# Nearby Cinemas (M6.2)

Nearby Cinemas at `/discover/cinemas` uses a verified user's approximate device location or a city selected through `GET /api/v1/me/weather/cities`. Core resolves numeric city IDs through Open-Meteo/GeoNames and sends nearby queries to Geoapify Places and Static Maps.

Both endpoints below inherit the existing `/api/v1/me` Sanctum session, account-access, verified-email and `library-read` throttle. They send `Cache-Control: no-store, private` to browsers. Restricted accounts retain read access; banned and unverified accounts do not. There is no new table or migration.

| Request | Result | Errors |
| --- | --- | --- |
| `GET /api/v1/me/cinemas?city_id=276781` | `200 {data: {city: {id, name, label}, cinemas: [{id, name, address, latitude, longitude, distance_m}]}, meta: {radius_m: 12000, attribution}}` | 401 guest, 403 unverified/banned, 404 `CITY_NOT_FOUND`, 422 invalid ID, 429 throttle or `PLACES_RATE_LIMITED`, 503 `WEATHER_UNAVAILABLE` or `PLACES_UNAVAILABLE` |
| `GET /api/v1/me/cinemas/map?city_id=276781` | `200 image/png`, 800×480, markers for up to ten listed cinemas | Same errors; 404 `NO_CINEMAS` if the list is empty. A map error never prevents the list from rendering. |
| `POST /api/v1/me/cinemas` | Same list DTO, with `city.id: null` and `city.label: "Approximate device location"` | Requires CSRF, with 422 for missing, invalid or out-of-range coordinates |
| `POST /api/v1/me/cinemas/map` | Same static PNG for venues near the device | Same map errors and device validation |

`city_id` must be a positive 32-bit integer. The device POST body is `{latitude, longitude}`, bounded to ±90 and ±180 and rounded to three decimals by Core. The Places query uses category `entertainment.cinema`, a 12 km circle around the requested origin, and a maximum of 20 provider records. Core validates coordinates and names, removes duplicates and distant or malformed records, and returns at most ten cinemas. The UI labels great-circle distances from the city centre or approximate device origin. Addresses can be null and venue listings can be incomplete.

Each returned cinema is a keyboard-focusable selection button with explicit pressed and expanded states. The sole expanded detail section sits immediately below its selected card and repeats its name, optional address and distance, then provides **Open in Google Maps** and **Get directions** links. The frontend independently validates finite latitude/longitude within geographic bounds before displaying those links. It builds [Google Maps URLs](https://developers.google.com/maps/documentation/urls/get-started) with `api=1` and URL-encoded venue coordinates: `/maps/search/?query=lat,lon` and `/maps/dir/?destination=lat,lon`. The directions link omits `origin`; VYBE never sends a user's location to Google. Both actions open Google Maps in a new tab with `noopener noreferrer`. Google Maps itself may offer to use the visitor's location after they choose directions. No Google API key is needed for these URL actions.

The map request uses the cached list for city lookups and a fresh places query for device lookups. It makes at most one Geoapify Static Maps request with those venue markers and validates the PNG type, signature and 2 MB response-size cap. Core fixes the provider hosts, category, radius, size, style and marker count. Connect timeouts are 2 seconds, with total timeouts of 7 seconds for Places and 8 seconds for maps. Provider 429 becomes a safe 429, and other provider or malformed-image failures become a safe 503.

The static image shows all listed venues as an overview. Its markers are not interactive and selecting a card does not regenerate or refetch the paid map image. The cinema list and selected detail actions remain usable if the static map fails.

Core caches public city places for one hour and map bytes for six hours by venue markers and city ID when available. Device origins and device-search results bypass the shared place cache, and map keys for device searches contain only a hash of public venue markers. The browser holds the selected location in memory for the current account. Keep `GEOAPIFY_API_KEY` in Core's ignored environment file or deployment secret store.

## Cost and attribution

Geoapify's published free plan offers 3,000 credits/day and up to five requests/second. A Places request returning up to 20 results costs approximately **one credit**. A static map costs **one request credit + rendered tiles/4 + one credit per marker**; the bounded 800×480 map with ten markers is approximately 13 credits, varying with rendered tiles. Cache hits consume no new Geoapify credits. See [pricing](https://www.geoapify.com/pricing/), [Places costs](https://apidocs.geoapify.com/docs/places/places/) and [Static Maps costs](https://apidocs.geoapify.com/docs/maps/static/). Recheck the account's current plan and terms before deployment. The page displays linked **Powered by Geoapify**, **© OpenStreetMap contributors**, and **© OpenMapTiles** attributions beside the map, plus place-data attribution beside the list. City search continues to use Open-Meteo/GeoNames attribution as documented in [M6.1](weather-suggestions.md).

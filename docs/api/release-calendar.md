# M6.4 movie release calendar contract

This first M6.4 slice exports public movie release metadata as one RFC 5545 iCalendar event. It does not create Movie Night records, write to an external calendar, request OAuth access, or store user calendar data. Instructor acceptance of `.ics` as the university brief's **Calendar Integration** remains unconfirmed.

## Endpoint

`GET /api/v1/movies/{tmdb_id}/calendar.ics` is public and uses the existing `community-read` IP throttle. Core validates the positive int32 TMDB ID and requests the normalized movie detail through the existing authenticated Catalog client. Core never queries the Catalog database or calls TMDB directly.

On success, Core returns `200 text/calendar; charset=UTF-8`, `Content-Disposition: attachment; filename="vybe-movie-{tmdb_id}-release.ics"`, `Cache-Control: no-store, private` and `X-Content-Type-Options: nosniff`. The body contains one all-day `VEVENT`:

- a deterministic UID derived only from the TMDB ID;
- UTC `DTSTAMP`;
- `DTSTART;VALUE=DATE` using the provider release date;
- exclusive next-day `DTEND;VALUE=DATE`;
- escaped and UTF-8-safe title, VYBE movie URL, and TMDB attribution;
- no account, session, email, invitation, location or other private data.

The generator emits CRLF, folds content lines to at most 75 UTF-8 octets, removes unsafe control characters and escapes text backslashes, newlines, commas and semicolons. The fixed filename cannot be influenced by the provider title.

| Condition | Response |
| --- | --- |
| Valid future release | `200` calendar attachment |
| Missing, current-day or past release | `409 {message, code: "RELEASE_CALENDAR_UNAVAILABLE"}` |
| Invalid route ID | `422` validation response; no Catalog request |
| Movie absent | safe `404 MOVIE_NOT_FOUND` |
| Catalog unavailable, malformed or invalid date | safe `503 UPSTREAM_UNAVAILABLE` |
| Read limit exceeded | `429` with `Retry-After` |

## Frontend and extension boundary

Movie Details renders **Add release to calendar** only when the normalized date is strictly later than the current UTC date. The shared Core Axios client downloads a Blob, checks that it is a calendar response, activates a temporary object URL and revokes the URL in `finally`. The native button supports keyboard activation and exposes loading, downloaded, unavailable, failure and retry copy.

The low-level iCalendar escaping and folding live in Core's calendar service namespace so a future M5 owner can extend it for authorized Movie Night exports. That later work must use the M5 event permission and timezone contract, and must not add attendee email addresses or invent an event schema here. Direct Google Calendar and Microsoft Outlook APIs, OAuth grants, refresh tokens and synchronization are outside this slice.

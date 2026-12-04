# VYBE 🎬

VYBE is a movie discovery and social platform built by a four-person Antonine University WEB2 team.

The integrated `dev` baseline includes Firebase email/password and Google/GitHub sign-in, movie search and Advanced Discover, Watchlist, watched history, Favorites, private/public collections, ratings and reviews, For You recommendations, public profiles and following, activity privacy, notifications, Movie Night Planner, the five M6 integrations and administration. See the [roadmap](PROJECT_ROADMAP.md) for merged scope and remaining acceptance.

## Architecture

| Component | Local address | Owns |
| --- | --- | --- |
| React SPA | localhost:5173 | Navigation, UI and user-facing API client |
| Laravel Core | localhost:8000 | Firebase-to-Sanctum identity, browser API, users, social data, Movie Nights, review sentiment, admin/moderation, recommendation ranking |
| Laravel Catalog | localhost:8001 | TMDB provider transport, normalized movie metadata, caches and bounded recommendation candidates |
| Reverb and Core workers | Reverb localhost:8080 by default | Presence/WebSocket delivery on `broadcasts` and Azure analysis on `sentiment` |
| Dedicated Redis | 127.0.0.1:56379 | Core sessions and rate limits, separate service caches and shared locks |

Core and Catalog own independent PostgreSQL databases and communicate through an authenticated internal HTTP contract. The SPA uses Core for application APIs and Reverb for authorized realtime subscriptions. [System overview](docs/architecture/system-overview.md)

## Quick start

Configure prerequisites, local PostgreSQL, ignored environment files and providers, then run both services' migrations. From the repository root, run `.\start.ps1 -CheckOnly`, then `.\start.ps1`. Press Ctrl+C in the launcher terminal or run `.\start.ps1 -Stop` from another terminal. [Integrated Windows setup](docs/development/setup.md)

- [Team onboarding](docs/development/teammate-onboarding.md) · [Git workflow](docs/development/git-workflow.md) · [Agent instructions](AGENTS.md)
- [API contracts](docs/api/contracts.md) · [Database schema](docs/database/schema.md) · [Design system](docs/design/design-system.md)
- [M6 integration handoff](docs/development/m6-team-integration-handoff.md) · [M7.7 admin security](docs/development/m7.7-report.md) · [M8 stabilization evidence](docs/development/m8-stabilization.md)

## TMDB attribution

> This product uses the TMDB API but is not endorsed or certified by TMDB.

See the About/Credits page for attribution.

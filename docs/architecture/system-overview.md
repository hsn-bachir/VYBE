# VYBE system architecture

```mermaid
flowchart LR
 Browser --> SPA[React SPA]
 SPA -->|Sanctum cookies + CSRF| Core[Laravel Core]
 SPA -->|Authorized presence| Reverb[Reverb]
 Core --> CoreDB[(Core PostgreSQL)]
 Core -->|Internal service token| Catalog[Laravel Catalog]
 Catalog --> CatalogDB[(Catalog PostgreSQL)]
 Core --> Redis[(Dedicated Redis)]
 Catalog --> Redis
 Catalog --> TMDB
 Core --> Firebase
 Core --> OpenMeteo[Open-Meteo]
 Core --> Geoapify
 Core --> SMTP
 CoreDB --> Broadcasts[Broadcast worker]
 Broadcasts --> Reverb
 CoreDB --> Sentiment[Sentiment worker]
 Sentiment --> Azure[Azure AI Language]
```

Core owns accounts, session revocation, role and privacy checks, libraries and collections, reviews/ratings, social activity, notifications, Movie Nights, discussions and administration. Firebase validates external identity. Core establishes a first-party Sanctum session and enforces the current SQL account permissions. Core ranks personalized recommendations with bounded movie candidates from Catalog.

Catalog owns TMDB transport and credentials, normalized movie metadata, provider-ordered lists, cache, refresh locks and candidate generation. Core passes TMDB IDs and uses bounded HTTP DTOs with a server-only token. Each Laravel service has its own database, migrations, tests and runtime.

Core uses Redis for sessions, cache and rate limits. Catalog uses separate Redis databases for cache entries and coordination. Account session versions, remember tokens, one-use administrative confirmations, queue jobs, moderation state and revocation fences remain in PostgreSQL. Ordinary cache clearing is isolated from sessions and coordination. [Redis storage and recovery](../development/m8-redis.md)

Discussion messages persist in Core before queued delivery. Reverb presence authorization uses Core's session and membership checks. After-commit jobs, durable revocation fences and bounded REST recovery maintain authoritative access and history. Azure analysis uses a separate queue and explicit author consent for the current review body. Public tone counts require at least three analyzed visible reviews.

The integrated baseline is merged in `dev`. Setup, production process requirements and acceptance status are tracked independently. [Setup](../development/setup.md) · [Contracts](../api/contracts.md) · [Roadmap](../../PROJECT_ROADMAP.md)

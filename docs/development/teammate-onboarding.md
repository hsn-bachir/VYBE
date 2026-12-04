# Teammate onboarding

1. Clone `hsn-bachir/VYBE`, inspect the working tree and use the latest reviewed `dev` as your integration baseline.
2. Install Git, PHP/Composer, Node/npm and local PostgreSQL or Docker Desktop. Configure both Laravel apps and React using the [integrated setup](setup.md).
3. Start the two development databases and Redis, apply each service's migrations and run `.\start.ps1 -CheckOnly` followed by `.\start.ps1`. Use the [coordinated cutover](m8-redis.md#cutover-and-rollback) for existing checkouts. Configure Reverb and Azure if your acceptance work requires their dedicated workers.
4. Review the [service boundaries](../architecture/system-overview.md), [contracts](../api/contracts.md), [roadmap](../../PROJECT_ROADMAP.md) and [agent instructions](../../AGENTS.md).
5. Agree on an owner and reviewer. Use isolated test databases for the Core and Catalog suites, and run frontend lint, type checks, tests and production build. Record provider and browser evidence separately. [Git workflow](git-workflow.md)

Keep credentials in ignored local environment files or approved service secret storage. Use dedicated identities and inboxes for Firebase/SMTP acceptance.

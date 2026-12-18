# HelpCenter Communication Suite

A standalone WordPress plugin and Cloudflare-backed service for shared customer email, team routing, and internal agent communications.

## Architecture principles

- This project has its own repository, plugin namespace, database tables, APIs, and deployment lifecycle.
- Existing HelpCenter/HCK tickets and live chat remain separate. Integration is through explicit, authenticated APIs only.
- Cloudflare Workers, D1, R2, and Queues are the target service primitives. Durable Objects and Vectorize are intentionally out of scope.
- SMTP2GO is the planned outbound email provider; inbound email processing is handled by a dedicated inbound service.
- The original receiving inbox address is the customer-facing From identity on replies.
- Sender-only addresses such as `noreply@...` must never be accepted as receiving inboxes or reply identities.
- Agent authorization is enforced server-side. UI visibility is not an authorization boundary.
- Durable database writes precede event publication; delivery and notification work uses idempotent jobs/outbox patterns.

## Repository layout

- `wordpress-plugin/helpcenter-communication-suite/` — isolated WordPress plugin.
- `cloudflare/` — Worker service, D1 migrations, queue consumers and tests.
- `docs/` — architecture, security, operations and integration contracts.

## Status

Initial repository foundation. Features are being implemented incrementally and will be validated before deployment.

## Safety

No DNS/MX changes, production Cloudflare resources, SMTP2GO credentials, or existing HelpCenter resources are modified by repository setup. Provider provisioning requires a separate audited and approved step.

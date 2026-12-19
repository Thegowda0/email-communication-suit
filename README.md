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

## Connecting the dedicated agent portal to the Worker

The agent portal reads assigned conversations from D1 through authenticated server-to-server requests. Configure these constants in the site's `wp-config.php` (never in browser JavaScript or a committed file):

```php
define('HCCS_CLOUDFLARE_API_URL', 'https://YOUR-WORKER-DOMAIN');
define('HCCS_CLOUDFLARE_API_TOKEN', 'A-LONG-RANDOM-SERVER-ONLY-TOKEN');
```

The token must match the Worker `API_BEARER_TOKEN` secret. The WordPress portal forwards the logged-in WordPress user ID as `X-HCCS-Agent-Id`; the browser never receives the bearer token. The Worker only returns threads assigned to that agent and customer-visible messages. Do not expose the Worker token through localized scripts, REST responses, page markup, or client-side requests.

This connection is not provisioned by repository setup. It requires an operator to set the Worker secret and the two WordPress constants in the target environment.

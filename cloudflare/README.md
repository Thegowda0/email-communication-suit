# Cloudflare communication service

## Inbound email transport

The native Cloudflare Email Worker is a transport bridge only. For inbound messages it:

1. Rejects raw messages larger than WordPress's 15 MB receiving limit.
2. Reads the original RFC 5322 message without parsing or rewriting it.
3. Base64-encodes the original bytes in the WordPress endpoint's `{ "raw_mime": "..." }` payload.
4. Signs the exact JSON request body using HMAC-SHA256 over `<unix-timestamp>.<body>`.
5. Sends the request to the configured WordPress REST endpoint:
   `POST <INBOUND_WORDPRESS_URL>` (normally `/wp-json/hccs/v1/inbound`).
6. Treats WordPress 2xx as accepted, permanent validation 4xx as rejected, and network/timeout/408/425/429/5xx failures as transient errors so the email transport can retry.

Cloudflare does not parse MIME, inspect inbox configuration, deduplicate Message-IDs, create threads, store message bodies or attachments, or assign agents in this Email Worker path. WordPress performs those operations and remains the system of record.

The former `POST /v1/inbound/email` JSON/D1 ingestion route is retired and returns HTTP 410. It must not be used as an alternate inbound path.

### Inbound configuration

Set `INBOUND_WORDPRESS_URL` in `wrangler.toml` (or the environment-specific vars) to the site's HTTPS inbound endpoint. The committed values are placeholders and must be replaced before deployment.

Configure the same random secret of at least 32 characters in both places:

- Cloudflare Worker secret: `INBOUND_WEBHOOK_SECRET`
- WordPress `wp-config.php`: `HCCS_INBOUND_WEBHOOK_SECRET`

Never commit either secret. The endpoint authenticates the exact raw request body and rejects timestamps outside its five-minute window. The Worker does not trust sender or recipient metadata supplied by an untrusted JSON wrapper; WordPress parses the original message.

WordPress's PHP/web-server request-body limits must allow the JSON base64 expansion of the configured 15 MB raw-message limit (approximately 20 MB plus headers). Configure the site's request limit accordingly before enabling ingress.

## Other Worker API components

The repository still contains separate Cloudflare API, queue, D1, R2, and SMTP2GO modules. This inbound-email change does not migrate or enable those components, and they must not be treated as the source of truth for the WordPress Communication Suite. Review/migrate those paths separately before relying on them.

## Local tests

From `cloudflare/` run:

```sh
npm install
npm run typecheck
npm test
```

The inbound transport tests verify byte-preserving MIME forwarding, the WordPress HMAC contract, oversized-message rejection, permanent validation handling, and retry behavior for transient failures.

## Deployment status

No Worker has been deployed and no DNS/MX records or email routing rules have been changed. Do not direct production email at this Worker until the WordPress endpoint, secret, body-size limits, retry behavior, and provider routing have been tested end to end.

### WordPress is the management source of truth

The legacy D1-backed Cloudflare management routes for inboxes, teams, agent presence and named pools return HTTP 410 and are no longer served by this Worker. Use the authenticated WordPress REST API instead:

- `/wp-json/hccs/v1/admin/inboxes` for inbox listing and creation.
- `/wp-json/hccs/v1/admin/inboxes/{inbox_id}/route` for routing changes.
- `/wp-json/hccs/v1/admin/teams` and `/wp-json/hccs/v1/admin/teams/{team_id}/members` for team management.
- `/wp-json/hccs/v1/admin/agents` and `/wp-json/hccs/v1/admin/agents/{user_id}/presence` for agent visibility and availability.
- `/wp-json/hccs/v1/admin/pools` and `/wp-json/hccs/v1/admin/pools/{pool_key}/members` for named pools.

The Worker remains the raw inbound email transport bridge and Cloudflare infrastructure adapter; it is not the application database or management API.

### WordPress agent workspace is canonical

The old D1-backed Worker endpoints for agent thread lists, thread details and customer replies return HTTP 410. Agent sessions must use the authenticated WordPress endpoints:

- `/wp-json/hccs/v1/agent/threads?view=assigned` (or `view=closed`) for the current agent's permitted thread list.
- `/wp-json/hccs/v1/agent/threads/{thread_id}` for assigned-thread detail.
- `/wp-json/hccs/v1/agent/threads/{thread_id}/reply` for an authenticated, assignment-checked customer reply.

Cloudflare no longer stores or serves the agent conversation workspace.

### Outbound ownership and legacy infrastructure

Customer-facing outbound messages are queued and delivered by the WordPress plugin's transactional outbox through SMTP2GO. The Worker no longer consumes a Cloudflare Queue or runs a D1-backed outbound dispatcher. A D1 binding remains temporarily for the legacy sender-verification routes, which have not yet been migrated; the next migration step is to move those routes fully to WordPress before removing the D1 binding. R2 is not bound or used by the current inbound transport. Existing D1 databases, queues and R2 buckets are not deleted by this repository change; their infrastructure lifecycle must be handled separately after an operator confirms they are no longer needed.

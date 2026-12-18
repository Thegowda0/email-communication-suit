# HelpCenter Communication Suite — WordPress plugin

Standalone plugin foundation for a Gmail-style shared support inbox and internal agent workspace.

## Install

Copy `wordpress-plugin/helpcenter-communication-suite` into `wp-content/plugins/` and activate **HelpCenter Communication Suite**.

Activation creates only `wp_hccs_*` tables (using the site's actual table prefix) and plugin-specific roles/capabilities. Deactivation preserves data. The plugin does not modify existing HelpCenter/HCK tables, DNS, MX records, or Cloudflare resources.

## Implemented in 0.1.0

- Isolated plugin bootstrap and activation lifecycle.
- Dedicated database schema for inboxes, teams, team members, routing, threads, messages, attachments, durable outbox events and audit logs.
- Administrator capabilities and email-agent/team-manager roles.
- Admin dashboard and company inbox registration.
- Routing mode selection: team-specific, shared pool, or manual assignment.
- Sender-only enforcement for local parts beginning with `noreply` or `no-reply`.
- Protected REST API for inbox listing and creation; public health endpoint.

## API

- `GET /wp-json/hccs/v1/health`
- `GET /wp-json/hccs/v1/admin/inboxes` — requires `hccs_manage_inboxes`.
- `POST /wp-json/hccs/v1/admin/inboxes` — requires `hccs_manage_inboxes`.

## Not yet connected

Inbound email webhook/MIME parsing, SMTP2GO sending, Cloudflare provisioning, round-robin worker, agent mailbox UI, internal chat, notifications, attachment scanning, and controlled HCK ticket linking are future phases.

## Security requirements

- Do not expose provider credentials to browser JavaScript.
- Enforce inbox sender identity and reply authorization on the server.
- Never allow an inbox configured as sender-only to accept inbound messages or customer replies.
- Verify provider webhook signatures and deduplicate provider Message-IDs before persisting inbound messages.
- Commit message state before publishing realtime notifications; use the outbox for retries and idempotency.


## SMTP2GO sender verification

The WordPress admin menu includes **Communication Suite → Sender Verification**.
Configure the Cloudflare Worker URL under Integration, then define the service
bearer token in `wp-config.php` (never in the WordPress options table):

```php
define('HCCS_SERVICE_API_TOKEN', 'the-same-secret-as-Cloudflare-API_BEARER_TOKEN');
```

Set the matching Worker secret with Wrangler. The admin page proxies requests
server-to-server; the token is not exposed to the browser.

Domain verification is preferred. Registering a domain with SMTP2GO does not
change DNS. Copy the DNS records returned by SMTP2GO and add them manually
through your DNS provider, then refresh the domain status. If domain verification
is not possible, request single-sender email verification and complete the
confirmation sent to that mailbox.

Outbound sending remains disabled until SMTP2GO reports an explicit verified
state. Do not bypass this state by editing D1 manually.

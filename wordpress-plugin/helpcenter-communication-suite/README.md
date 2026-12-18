# HelpCenter Communication Suite — WordPress plugin

The WordPress plugin is the application and source of truth. Its PHP code, custom WordPress database tables, dedicated workspaces, permissions, conversation records and delivery outbox run inside WordPress.

Cloudflare and SMTP2GO are infrastructure integrations only:
- Cloudflare may receive/forward inbound email to a protected WordPress endpoint. Any Worker used for transport must remain a thin forwarding adapter; it must not own application state or business logic.
- SMTP2GO is the outbound email transport. Credentials stay server-side and the From address is always the configured company inbox.
- No Cloudflare D1, Durable Objects, Vectorize or separate TypeScript application backend is required.

## Install

Upload the completed plugin ZIP through **WordPress → Plugins → Add Plugin → Upload Plugin**, then activate it. The source folder for packaging is `wordpress-plugin/helpcenter-communication-suite`.

Activation creates isolated `{prefix}hccs_*` tables. It does not create any new WordPress roles or capabilities. Agent identity reuses the existing `hc_support_agent` role and `hc_agent_portal_access`, `hc_manage_ai_escalations`, and `hck_reply_tickets` capabilities. Supervisor access reuses `manage_options` and the existing `hck_is_supervisor_user()` check. Deactivation preserves data. The plugin does not modify HelpCenter/HCK tables, DNS, MX records or Cloudflare resources.

Dedicated workspaces:
- `/communication/admin/login/` and `/communication/admin/`
- `/communication/agent/login/` and `/communication/agent/`

Agent access reuses the original HCK HelpCenter support-agent role and capability checks; no `hccs_email_agent`, `hccs_email_manager`, or `hccs_suite_admin` roles are required or created. Agents must also be assigned to the Communication Suite conversation to read or reply. Reply permission requires the original `hck_reply_tickets` capability. Supervisors use the existing HCK supervisor check and may review all conversations. Agent identity is derived server-side from the authenticated WordPress session.

## WordPress-owned data

The plugin schema includes inboxes, teams, team membership, routing, threads, messages, attachments, outbox events and audit records. Agent thread listing, thread access checks, message history and reply persistence are handled by PHP against these WordPress tables.

A reply is saved as an outbound message and a pending outbox event in one database transaction. **A queued reply is not yet an email sent to the customer.** SMTP2GO transport, sender verification, retry processing and inbound MIME ingestion still need to be implemented and tested before live email is enabled.

## Current API

- `GET /wp-json/hccs/v1/health`
- `GET /wp-json/hccs/v1/admin/inboxes` — requires the existing HCK/WordPress supervisor authorization check.
- `POST /wp-json/hccs/v1/admin/inboxes` — requires the existing HCK/WordPress supervisor authorization check.

## Not yet complete

The supervisor-only team administration screen supports creating email teams, adding/removing existing HCK agents, marking team managers and assignment eligibility, and configuring team-specific, shared-pool or manual inbox routing. Automatic assignment uses the configured route, eligible team members, explicit email availability and workload caps. Manager designation remains organizational metadata and does not grant additional permissions. Agents can set email availability to Available, Away or Unavailable without changing HCK availability. The agent portal sends a heartbeat while open; the admin roster displays workspace Online/Offline separately from email availability. Internal direct/group chat supports participant management, encrypted file attachments, transactional unread notifications, incremental message polling and agent-wide notification counts. Agents may opt into browser desktop notifications while an agent workspace is open. True push after the workspace/browser is closed, SMTP2GO live transport, Cloudflare inbound forwarding/live MIME ingestion, trusted SPF/DKIM/DMARC validation, production malware scanning, optional notification email, channels, reporting and controlled HCK ticket linking remain future phases.

## Security and deployment

- Provider credentials must never be exposed to browser JavaScript or stored in public source.
- Enforce inbox sender identity and thread assignment on the server.
- Sender-only addresses such as `noreply` must not accept customer replies.
- Verify inbound provider signatures and deduplicate provider Message-IDs before persistence.
- Persist messages and outbox events before attempting external delivery.
- Do not change DNS/MX records, provision Cloudflare resources or enable live delivery without explicit approval and end-to-end testing.
- Keep this plugin isolated from the existing HelpCenter/HCK system unless integration is explicitly approved.

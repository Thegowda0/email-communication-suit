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
- `/control/login/` and `/control/` — standalone administrator control centre
- `/workspace/login/` — standalone agent sign-in
- `/workspace/mail/` — customer-facing shared email inbox, agent assignment, Compose and Sent
- `/workspace/team/` — staff-only direct messages and group conversations
- `/workspace/` — backwards-compatible alias for the customer-email workspace
- Legacy `/communication/admin/` and `/communication/agent/` routes remain available as compatibility aliases.

Agent access reuses the original HCK HelpCenter support-agent role and capability checks; no `hccs_email_agent`, `hccs_email_manager`, or `hccs_suite_admin` roles are required or created. Agents must also be assigned to the Communication Suite conversation to read or reply. Reply permission requires the original `hck_reply_tickets` capability. Supervisors use the existing HCK supervisor check and may review all conversations. Agent identity is derived server-side from the authenticated WordPress session.

## WordPress-owned data and outbound mail

The plugin schema includes inboxes, teams, team membership, routing, threads, messages, attachments, outbox events and audit records. Agent thread listing, thread access checks, message history, replies, Compose, per-agent Sent views and delivery persistence are handled by PHP against these WordPress tables. Compose sender permissions are checked against active inbox routing and existing HelpCenter agent capabilities; agents cannot choose an arbitrary company From address.

A customer-facing reply is saved as an outbound message and a pending outbox event in one database transaction. The WordPress worker sends the message using the outbound transport selected in **Control Centre → Integrations**. It preserves RFC `Message-ID`, `In-Reply-To` and `References` headers, applies sender policy, and processes approved attachments only after the scanner reports a clean result.

### Automatic transport selection

The default is **Automatic**:

1. If exactly one supported SMTP/mailer plugin is active, the Suite reuses it through WordPress `wp_mail()`. It does not copy, reveal, overwrite or disable that plugin's SMTP settings.
2. The official **SMTP2GO for WordPress – Email Made Easy** plugin is also detected and reused through `wp_mail()`. The SMTP2GO plugin documents that it replaces WordPress's built-in `wp_mail()` transport with SMTP2GO delivery. 【turn677485search3】
3. If multiple supported mailer plugins are active, Automatic fails closed and asks the administrator to disable duplicates. Competing mail hooks can make delivery unpredictable.
4. If no supported SMTP plugin is active but an SMTP2GO API key has been saved in the Suite, Automatic selects the direct SMTP2GO API.
5. If no usable transport is available, the outbox does not attempt to send. The administrator sees the setup problem in the Control Centre.

You can also explicitly select **WordPress mailer** or **SMTP2GO API**. The WordPress mailer option can use another supported SMTP plugin, the official SMTP2GO plugin, or the server's configured PHP mail transport. Always send the test email to a mailbox you control and confirm actual receipt; `wp_mail()` returning true only means WordPress accepted the send request.

### SMTP2GO setup

Open **`/control/` → Integrations**. Paste the SMTP2GO API key once and save. The key is encrypted at rest using authenticated encryption and is never echoed to the browser. The **Test SMTP2GO connection** action verifies API access without sending a customer email.

When direct SMTP2GO API is selected, open **Sender verification** in the Control Centre and register the sending domain (recommended) or each individual From address. SMTP2GO requires a sender identity authorised for the account. It provides the DNS records or email-verification steps; complete those with your DNS host/provider and refresh the status in the Control Centre before sending. The sender-verification API uses the same encrypted management key.

The Suite can register its delivery-status webhook at `/wp-json/hccs/v1/webhooks/smtp2go`. It generates and stores a unique bearer token, checks existing SMTP2GO webhooks to avoid duplicates, then creates or updates the matching URL with supported email events. SMTP2GO's webhook API supports a URL, event list, JSON output and bearer authentication fields. 【turn453590view3】【turn677485search1】【turn677485search6】 Webhook delivery confirms provider events; it is separate from whether an SMTP plugin accepted an email.

When an existing SMTP plugin is selected for sending, its existing provider credentials remain managed by that plugin. If you also need SMTP2GO's management API for sender verification or webhook configuration, enter a separate SMTP2GO API key in the Suite. Do not enable two competing SMTP transports just to obtain delivery events.

### Cloudflare inbound email setup

Cloudflare inbound routing is independent of outbound SMTP. It is used to receive mail for the configured company addresses and forward the original RFC email to WordPress. WordPress remains the source of truth for inboxes, customer threads, assignments, messages and attachment storage.

Open **`/control/` → Integrations** and provide:
- a scoped Cloudflare API token;
- the Cloudflare account ID;
- the domain that contains the receiving inbox addresses;
- an inbound Worker name (the default is supplied automatically).

The token is encrypted in the WordPress options store and never returned to the browser. Use an account token with permission to read the account, deploy Workers Scripts, read the target zone and inspect DNS, manage zone settings, and read/write Email Routing rules. The Control Centre's **Verify Cloudflare account and domain** action checks the token and resolves the matching active zone; it does not change DNS.

After verification, review the MX records displayed in the wizard. The **Deploy Worker and configure receiving inbox routes** action uploads the inbound email Worker, installs the generated HMAC secret as a Cloudflare Worker secret, enables Cloudflare Email Routing, and creates a Worker route for each active receiving-enabled inbox on the selected domain. The Worker is only a transport adapter: it forwards original MIME bytes to the authenticated WordPress inbound endpoint. Cloudflare Email Routing requires enabling the zone's DNS configuration, which adds and locks the necessary MX and SPF records. 【turn453590view1】 The routing rules API supports a Worker action for this route type. 【turn330762search0】【turn330762search2】

**DNS/MX is a domain-wide change.** Existing Google Workspace, Microsoft 365 or other mail hosting may stop receiving mail if its MX records are replaced. The setup wizard previews the current MX records and asks for an explicit confirmation before enabling Cloudflare Email Routing. If the domain currently uses another inbound provider, plan and test the migration first; do not confirm the change simply to test the plugin.

The Worker health-test button checks its deployed `/health` endpoint. It does not send a test email. Complete an approved end-to-end inbound test from an external mailbox to a controlled receiving inbox after routing and DNS propagation.

### Secrets and backwards compatibility

New installations do not need to edit `wp-config.php` to connect SMTP2GO, the inbound HMAC secret, the SMTP2GO webhook token, Cloudflare or the ClamAV socket. Those values are managed by the isolated Control Centre. Legacy constants previously used by earlier releases remain supported and take precedence if already defined. If WordPress authentication salts are changed, encrypted integration secrets may no longer decrypt; re-enter those credentials in the Control Centre.

### Operational prerequisites

WordPress must be able to make outbound HTTPS requests to SMTP2GO and Cloudflare. WP-Cron must run reliably; configure a server cron where the hosting environment does not reliably trigger WordPress cron. Sender-domain DNS verification, the Cloudflare email-routing DNS change, and installation/running of the local ClamAV daemon are the remaining operations that a WordPress plugin cannot safely perform without administrator/provider permission.

## Current API

- `GET /wp-json/hccs/v1/health`
- `GET /wp-json/hccs/v1/admin/inboxes` — requires the existing HCK/WordPress supervisor authorization check.
- `POST /wp-json/hccs/v1/admin/inboxes` — requires the existing HCK/WordPress supervisor authorization check.
- `POST /wp-json/hccs/v1/admin/inboxes/{inbox_id}/route` — update team, named-pool, shared-pool or manual routing.
- `GET /wp-json/hccs/v1/admin/pools` and `POST /wp-json/hccs/v1/admin/pools` — list or create named agent pools.
- `POST /wp-json/hccs/v1/admin/pools/{pool_key}/members` and `DELETE /wp-json/hccs/v1/admin/pools/{pool_key}/members/{user_id}` — manage existing HelpCenter agent membership and automatic-assignment eligibility.

## Operational boundaries and remaining setup

The isolated Control Centre now manages the mail transport, encrypted provider credentials, SMTP2GO account tests and webhook registration, Cloudflare account/zone connection, inbound Worker deployment and route creation, plus local ClamAV scanner settings and self-test.

The following actions still require external permission or server-level setup:
- Supply an SMTP2GO API key or use an already configured WordPress SMTP plugin. The plugin cannot infer private provider credentials from an unrelated plugin's undocumented internal options.
- Verify each sending identity with SMTP2GO when using direct API delivery. Complete DNS verification at the domain's authoritative DNS provider.
- Supply a Cloudflare API token scoped to the account and zone. Review the domain's current MX records and explicitly approve Email Routing activation before the plugin changes domain-wide MX/SPF routing.
- Install and run `clamd` on the WordPress host if local ClamAV is required. The plugin configures and tests the Unix-socket connection but does not install OS packages or start privileged services.
- Run controlled live tests for outbound receipt, inbound delivery, provider callbacks and attachment scanning. CI mocks external providers; no production site or provider account was configured by these code changes.

The scanner is fail-closed. Until a trusted scanner is configured and returns a definitive `clean` verdict, customer and internal attachments remain blocked from download or outbound delivery. True background push, optional notification email, additional channels, reporting and other roadmap items remain separate implementation work.

## Attachment security scanning integration
- The plugin includes a fail-closed scanner coordinator and an admin Attachment Security page for customer-email and internal-chat uploads.
- Scanner integrations register the PHP filter `hccs_scan_attachment`. It receives three arguments: the default status (`pending`), decrypted file bytes, and metadata (`attachment_id`, `kind`, `file_name`, `mime_type`, `file_size`). Return exactly `clean`, `quarantined`, or `pending`; any other result is treated as pending.
- Example integration contract:
  ```php
  add_filter('hccs_scan_attachment', function ($status, $bytes, $metadata) {
      // Send bytes to your approved malware scanner using server-side credentials.
      // Return 'clean' only after a definitive clean verdict.
      // Return 'quarantined' for malware; return 'pending' on timeout/error.
      return 'pending';
  }, 10, 3);
  ```
- The plugin schedules scans after uploads and processes up to 10 pending files per batch. If no scanner filter is installed, all files remain pending and outbound attachments are not sent.
- Administrators can review status and request a rescan in Communication Suite → Attachment Security. The admin UI cannot manually mark a file clean.
- No antivirus engine or scanner vendor is bundled or provisioned. A real scanner adapter, credentials, timeout handling, and live malware/clean-file tests are still required before production use.

## Quarantined attachment disposal
- The isolated Control Centre → Attachment Security screen provides a permanent-delete action only for records whose scan status is `quarantined`.
- The operation rechecks the quarantined state under a database row lock, validates the private encrypted-object key and storage path, removes the encrypted object, deletes the matching attachment metadata, and writes an audit event in the same database transaction.
- Pending and clean attachments cannot be removed through this action. Rescan returns a quarantined file to pending; administrators cannot manually clear it.
- This is logical deletion of the encrypted file, not a guarantee of forensic media sanitization. Filesystem snapshots, backups and storage-level copies follow the hosting provider's retention policy and must be handled separately.
- Automatic age-based retention/purge is intentionally not enabled. Define a retention period and backup policy before adding unattended deletion.

## Local ClamAV scanner configuration

- The Control Centre **Integrations** screen exposes an enable/disable setting, the local socket path and a bounded scan timeout. Defaults are `/run/clamav/clamd.ctl` and 15 seconds.
- The optional built-in ClamAV adapter uses the daemon's local Unix-socket `INSTREAM` protocol; attachment bytes are not sent to a remote scanning service.
- The plugin detects a socket only under `/run/clamav/` or `/var/run/clamav/` and requires the PHP/web-server account to have access.
- ClamAV `OK` maps to `clean`; `FOUND` maps to `quarantined`; missing daemon, socket error, timeout or unknown response maps to `pending` (fail closed).
- The **Run ClamAV scanner self-test** action sends the standard EICAR test signature to the local daemon and expects a quarantined verdict. It does not store the test file as a customer attachment.
- The plugin does not install or provision the ClamAV daemon or virus definitions. Install and start `clamd` on the WordPress host, confirm the PHP service account can access the socket, and ensure the daemon's `StreamMaxLength` exceeds the maximum attachment size.
- If the server already defines legacy `HCCS_CLAMAV_SOCKET` or `HCCS_CLAMAV_TIMEOUT` constants, those override the dashboard values for backwards compatibility. New installations can configure the scanner entirely from the Control Centre.
- Custom scanner providers can still integrate through the `hccs_scan_attachment` filter documented below. Only exact `clean`, `quarantined` or `pending` verdicts are accepted.

## Attachment lifecycle audit history
- Control Centre → Audit History is a supervisor-only, read-only view of plugin audit records, with filters for event text, object type and actor user ID.
- Attachment lifecycle events now include inbound/customer and internal-message upload receipt, successful authorized download, scan start, scanner unavailable/decryption failure, definitive clean/quarantined verdict, rescan request and quarantined deletion.
- Events store attachment identifiers, actor user ID (or System for background work), timestamps, file name/size where relevant, and scanner source metadata. File bytes, encryption keys and message bodies are never written to audit details.
- The audit screen is an operational event view, not a complete forensic access log. Failed download attempts, all administrative page views, raw HTTP requests and filesystem/backup-level deletion are not currently recorded.
- Audit records are read-only through the admin screen. Retention/automatic purge is not enabled; define an audit retention policy before adding automatic cleanup.

## Inbound processing log
- Administrators can open **Control Centre → Inbound log** to inspect the latest 100 inbound processing events, with outcome filters and 24-hour counts.
- Events cover HMAC authentication success/failure, payload decoding, recipient and sender validation, duplicate Message-ID detection, MIME parsing, empty-body rejection, attachment storage and metadata persistence, message/thread persistence, successful acceptance, and automatic assignment results.
- Each event records a request correlation ID, UTC timestamp, stage, outcome, reason code, sanitized diagnostic text, provider Message-ID where available, sender/recipient addresses, inbox/thread/message IDs, and attachment count. Raw MIME, message bodies, attachment bytes, webhook signatures and secrets are not logged.
- A nested MIME parsing error now rejects the message rather than silently skipping the malformed part.
- Authentication events are logged from the REST permission callback when the event table is available. Requests rejected by infrastructure before reaching WordPress cannot appear in this log.
- The table is added by database version 12. The page does not expose log deletion or mutation. Existing log retention settings do not yet automatically purge inbound events.

## Integration diagnostics and readiness

- Open **Control Centre → System health** for a consolidated view of the selected outbound transport, WP-Cron scheduling, outbox counts, delivery reconciliation, Cloudflare Worker deployment, SMTP2GO webhook registration and ClamAV socket detection.
- Open **Control Centre → Integrations** for the actual connection tests and setup actions: SMTP2GO API authentication, WordPress mailer test, Cloudflare token/zone verification, deployed Worker health test and local ClamAV self-test.
- A successful API check does not prove customer email delivery; a Worker health response does not prove inbound routing; and a saved scanner socket path does not prove the daemon is running.
- Run `wp hccs readiness` or `wp hccs readiness --format=json` for a read-only database and scheduler preflight. A scheduled cron timestamp is not proof that WP-Cron executes; inspect server cron logs.
- These preflight and status views do not themselves send customer mail or modify provider/DNS configuration. Use controlled mailboxes and explicit approval for live acceptance tests.

## Audit integrity verification
- New audit events are serialized with a MySQL advisory lock and receive an HMAC-SHA256 event hash linked to the previous hashed event.
- The HMAC key is derived from the WordPress authentication salt; it is not stored in the audit table. A separately stored chain-head marker helps detect removal of the newest chained record.
- Administrators can run **Verify audit integrity** from Communication Suite → Audit History. The verifier checks event contents, predecessor links and the stored chain head.
- Records created before this feature have no hash and are reported separately as legacy/unverified. They are not retroactively represented as verified.
- If the advisory lock cannot be acquired, the event is still saved without a hash and the next integrity check flags an unchained record after the chain has started.
- This is tamper-evidence, not immutable/WORM storage. A database administrator with access to both the database and WordPress salts/configuration may be able to alter records and markers. Backups and external log shipping remain necessary for stronger assurance.

## Audit history export
- Administrators can export the currently selected audit filters as CSV from Communication Suite → Audit History.
- Export includes at most the newest 10,000 matching rows and is protected by the WordPress administrator capability check and a nonce.
- Spreadsheet formula-like cell prefixes are neutralized before CSV output. Treat exported audit files as sensitive operational records and store them according to the organization's access and retention rules.

## Retention policy configuration
- Supervisors can configure audit-history, quarantined-attachment and inbound-processing-event retention windows in **Control Centre → Retention**.
- Supported windows are disabled/retain indefinitely, 30, 90, 180 or 365 days. All policies default to disabled.
- The screen provides a UTC expiry preview with separate counts for audit records, customer-email quarantined attachments, internal-chat quarantined attachments and inbound diagnostic events.
- Saving a policy stores configuration and writes a policy-updated audit event; it does not itself delete data or schedule automatic cleanup.
- Inbound diagnostic events have an explicit manual cleanup action. It requires administrator permission and a nonce, rechecks the saved retention policy, deletes only rows older than the UTC cutoff, and is limited to 1,000 rows per operation. The deletion and a separate Audit History record are committed in one database transaction; if the audit record cannot be verified, the deletion is rolled back.
- Cleanup affects inbound processing diagnostics only. It does not delete customer email messages, threads, attachments or audit-history records. Re-run the action after reviewing the refreshed preview if more than 1,000 events qualify.
- Audit-history and quarantined-attachment retention remain preview-only. Audit-chain records are not bulk-deleted, and quarantined files must continue to use the encrypted-object deletion routine rather than direct database deletion.
- Database backups and hosting snapshots may retain copies beyond application-level cleanup. Confirm legal, contractual and backup retention obligations before enabling a policy.

## Security and deployment

- Provider credentials must never be exposed to browser JavaScript or stored in public source.
- Enforce inbox sender identity and thread assignment on the server.
- Sender-only addresses such as `noreply` must not accept customer replies.
- Verify inbound provider signatures and deduplicate provider Message-IDs before persistence.
- Persist messages and outbox events before attempting external delivery.
- Do not change DNS/MX records, provision Cloudflare resources or enable live delivery without explicit approval and end-to-end testing.
- Keep this plugin isolated from the existing HelpCenter/HCK system unless integration is explicitly approved.

## WordPress database integration tests
- PHPUnit integration tests run against a disposable MySQL 8 service in GitHub Actions using the WordPress core test library.
- Current database-backed coverage verifies plugin table installation/versioning, exact-body inbound HMAC validation and tamper rejection, invalid inbound payload event logging, UTC expiry-preview counting against stored rows, inbound MIME persistence and duplicate Message-ID idempotency, RFC Message-ID reply threading, encrypted inbound attachment persistence, atomic scanner leases, scanner-exception recovery and retry, quarantine download blocking, outbound worker-lease fencing, delayed SMTP2GO webhook precedence, and reconciliation of early unmatched provider events.
- The suite is configured by `phpunit.xml.dist`; local runs require a configured WordPress PHPUnit test database and `WP_TESTS_DIR`.
- These tests do not yet constitute full end-to-end inbound MIME ingestion, attachment storage/scanning, duplicate Message-ID race, SMTP2GO delivery, Cloudflare transport, or the admin-post cleanup/rollback workflow. Those require additional fixtures and provider or browser integration tests.


## Native Team collaboration capabilities

The Team workspace uses the plugin's WordPress database and participant access model. The plugin now supports per-message reactions, author-only edits and soft deletes within 15 minutes, replies linked to a parent message, up to ten shared pins per conversation, private saved conversations, participant-scoped message search, expiring online/away presence and typing sessions, read receipts visible to the message author, and per-conversation all/mentions/off notifications with timed mute, sound and desktop preferences.

The corresponding APIs are authenticated through the agent workspace and re-check conversation participation in the service layer. These capabilities do not create a Cloudflare D1 backend. Internal messages and preferences remain in WordPress.

The following parity items remain tracked for completion: a dedicated full reply-thread panel, durable push fan-out for mentions, and secure attachment support in new-message Compose. Group moderator roles, ownership transfer, member self-service, message-level replies, reactions, pins, live presence/typing, read receipts and the interactive Team controls are implemented. Existing internal-chat attachments continue to use the plugin's encrypted storage and scanning flow.

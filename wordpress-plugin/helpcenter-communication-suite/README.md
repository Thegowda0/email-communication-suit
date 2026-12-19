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
- `/workspace/login/` and `/workspace/` — standalone agent workspace
- Legacy `/communication/admin/` and `/communication/agent/` routes remain available as compatibility aliases.

Agent access reuses the original HCK HelpCenter support-agent role and capability checks; no `hccs_email_agent`, `hccs_email_manager`, or `hccs_suite_admin` roles are required or created. Agents must also be assigned to the Communication Suite conversation to read or reply. Reply permission requires the original `hck_reply_tickets` capability. Supervisors use the existing HCK supervisor check and may review all conversations. Agent identity is derived server-side from the authenticated WordPress session.

## WordPress-owned data

The plugin schema includes inboxes, teams, team membership, routing, threads, messages, attachments, outbox events and audit records. Agent thread listing, thread access checks, message history and reply persistence are handled by PHP against these WordPress tables.

A reply is saved as an outbound message and a pending outbox event in one database transaction. The WordPress cron worker processes the outbox and sends through SMTP2GO `POST /v3/email/send`; it uses a transactional claim with a per-worker 256-bit lease token, fences stale workers from changing a newer attempt's state, uses the configured company inbox as the sender, preserves RFC `In-Reply-To`/`References` threading, and retries transient failures with exponential backoff (up to eight attempts). SMTP2GO API acceptance is recorded as `sent`; it is not proof of final recipient delivery. The worker uses at-least-once delivery semantics: a network timeout after provider acceptance can still result in a duplicate on retry because this integration does not have a provider idempotency guarantee.\n\nConfigure the key outside the repository in `wp-config.php`:\n\n```php\ndefine('HCCS_SMTP2GO_API_KEY', 'your-smtp2go-api-key');\n```\n\nThe sending inbox address must be authorized/verified in SMTP2GO. The key is read server-side only and is never stored in the WordPress options table or sent to the browser. The worker is scheduled by WordPress Cron approximately once per minute; production should have a reliable system cron trigger for WP-Cron. No live email is sent until a valid key is configured and a reply is queued.\n\nFor delivery reconciliation, define a separate random token of at least 32 characters in `wp-config.php`:\n\n```php\ndefine('HCCS_SMTP2GO_WEBHOOK_TOKEN', 'use-a-long-random-secret-at-least-32-characters');\n```\n\nConfigure an SMTP2GO webhook to POST JSON to `https://YOUR-WORDPRESS-SITE/wp-json/hccs/v1/webhooks/smtp2go`, with an Authorization header of `Bearer YOUR_TOKEN`. Select the email events `processed`, `delivered`, `bounce`, `reject`, `spam`, `unsubscribe`, `resubscribe`, `open`, and `click`. The receiver records each provider event in `hccs_delivery_events`, deduplicates by provider event ID, and matches messages by SMTP2GO `email_id` or RFC `Message-ID` plus recipient where available. It updates the message's provider delivery state when a unique message match is available. Events that arrive before a matching message is known are retained as unmatched history and are not discarded. After the SMTP2GO send response is saved, the worker automatically reconciles earlier events. Supervisors can also review the new **Unmatched Events** admin page and run a bounded reconciliation pass; events with ambiguous matches remain unlinked rather than being attached to a possibly incorrect message. The token is not stored in WordPress options or exposed to the browser.

## Current API

- `GET /wp-json/hccs/v1/health`
- `GET /wp-json/hccs/v1/admin/inboxes` — requires the existing HCK/WordPress supervisor authorization check.
- `POST /wp-json/hccs/v1/admin/inboxes` — requires the existing HCK/WordPress supervisor authorization check.
- `POST /wp-json/hccs/v1/admin/inboxes/{inbox_id}/route` — update team, named-pool, shared-pool or manual routing.
- `GET /wp-json/hccs/v1/admin/pools` and `POST /wp-json/hccs/v1/admin/pools` — list or create named agent pools.
- `POST /wp-json/hccs/v1/admin/pools/{pool_key}/members` and `DELETE /wp-json/hccs/v1/admin/pools/{pool_key}/members/{user_id}` — manage existing HelpCenter agent membership and automatic-assignment eligibility.

## Not yet complete

The supervisor-only team administration screen supports creating email teams and named agent pools, adding/removing existing HCK agents from either, marking team managers and assignment eligibility, and configuring team-specific, named-pool, shared-pool or manual inbox routing. Named pools have independent membership and eligibility; pool routing assigns only to available, eligible members of that named pool. Automatic assignment uses the configured route, eligible team/pool members, explicit email availability and workload caps. Manager designation remains organizational metadata and does not grant additional permissions. Agents can set email availability to Available, Away or Unavailable without changing HCK availability. The agent portal sends a heartbeat while open; the admin roster displays workspace Online/Offline separately from email availability. Internal direct/group chat supports participant management, encrypted file attachments, transactional unread notifications, incremental message polling and agent-wide notification counts. Agents may opt into browser desktop notifications while an agent workspace is open. True push after the workspace/browser is closed, SMTP2GO live transport, Cloudflare inbound forwarding/live MIME ingestion, trusted SPF/DKIM/DMARC validation, production malware scanning, optional notification email, channels, reporting and controlled HCK ticket linking remain future phases.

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
- The WordPress admin Attachment Security screen provides a permanent-delete action only for records whose scan status is `quarantined`.
- The operation rechecks the quarantined state under a database row lock, validates the private encrypted-object key and storage path, removes the encrypted object, deletes the matching attachment metadata, and writes an audit event in the same database transaction.
- Pending and clean attachments cannot be removed through this action. Rescan returns a quarantined file to pending; administrators cannot manually clear it.
- This is logical deletion of the encrypted file, not a guarantee of forensic media sanitization. Filesystem snapshots, backups and storage-level copies follow the hosting provider's retention policy and must be handled separately.
- Automatic age-based retention/purge is intentionally not enabled. Define a retention period and backup policy before adding unattended deletion.

## Local ClamAV scanner adapter
- A built-in ClamAV daemon adapter is available for self-hosted scanning. It uses ClamAV's local Unix-socket `INSTREAM` protocol and does not send attachment bytes to an external vendor.
- To enable it, install and configure ClamAV/clamd on the WordPress host, ensure the PHP/web-server account has permission to access the clamd socket, and add these constants to `wp-config.php`:
  ```php
  define('HCCS_CLAMAV_SOCKET', '/run/clamav/clamd.ctl');
  define('HCCS_CLAMAV_TIMEOUT', 15); // optional; 3–60 seconds
  ```
- Supported socket path prefixes are `/run/clamav/` and `/var/run/clamav/`. The adapter uses the local Unix socket only; remote TCP scanning endpoints are not accepted.
- ClamAV `OK` maps to `clean`; `FOUND` maps to `quarantined`; daemon unavailable, timeout, protocol error or any unknown response maps to `pending` (fail closed).
- Confirm the daemon's `StreamMaxLength` is greater than the maximum upload size and that virus definitions are updating successfully. Do not expose the clamd socket publicly.
- The adapter is code-complete but has not been tested against a live ClamAV daemon in this environment. Validate clean test files, the EICAR test file in an isolated test environment, timeout/daemon-down behavior, and the PHP worker's socket permissions before production use.
- Custom scanner providers may still integrate through the `hccs_scan_attachment` filter documented below.

## Attachment lifecycle audit history
- Communication Suite → Audit History is a supervisor-only, read-only view of plugin audit records, with filters for event text, object type and actor user ID.
- Attachment lifecycle events now include inbound/customer and internal-message upload receipt, successful authorized download, scan start, scanner unavailable/decryption failure, definitive clean/quarantined verdict, rescan request and quarantined deletion.
- Events store attachment identifiers, actor user ID (or System for background work), timestamps, file name/size where relevant, and scanner source metadata. File bytes, encryption keys and message bodies are never written to audit details.
- The audit screen is an operational event view, not a complete forensic access log. Failed download attempts, all administrative page views, raw HTTP requests and filesystem/backup-level deletion are not currently recorded.
- Audit records are read-only through the admin screen. Retention/automatic purge is not enabled; define an audit retention policy before adding automatic cleanup.

## Inbound processing log
- Administrators can open **Communication Suite → Inbound Processing Log** to inspect the latest 100 inbound processing events, with outcome filters and 24-hour counts.
- Events cover HMAC authentication success/failure, payload decoding, recipient and sender validation, duplicate Message-ID detection, MIME parsing, empty-body rejection, attachment storage and metadata persistence, message/thread persistence, successful acceptance, and automatic assignment results.
- Each event records a request correlation ID, UTC timestamp, stage, outcome, reason code, sanitized diagnostic text, provider Message-ID where available, sender/recipient addresses, inbox/thread/message IDs, and attachment count. Raw MIME, message bodies, attachment bytes, webhook signatures and secrets are not logged.
- A nested MIME parsing error now rejects the message rather than silently skipping the malformed part.
- Authentication events are logged from the REST permission callback when the event table is available. Requests rejected by infrastructure before reaching WordPress cannot appear in this log.
- The table is added by database version 12. The page does not expose log deletion or mutation. Existing log retention settings do not yet automatically purge inbound events.

## System health diagnostics
- Administrators can open **Communication Suite → System Health** for a read-only snapshot of WP-Cron scheduling, the SMTP2GO credential constant, outbound queue counts and stale processing locks, inbound HMAC configuration, enabled receiving inboxes, persisted inbound activity, delivery webhook configuration/activity, and attachment scanner/backlog status.
- The page does not send test messages, contact SMTP2GO or Cloudflare, validate DNS/SPF/DKIM/DMARC, or probe the ClamAV daemon. It distinguishes local configuration from confirmed external connectivity.
- A scheduled cron event is not proof that WP-Cron is executing. Configure and monitor a real server cron where required.
- Missing plugin tables are reported as unavailable rather than treated as healthy zero counts.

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
- Supervisors can configure audit-history, quarantined-attachment and inbound-processing-event retention windows in Communication Suite → Retention Policies.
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

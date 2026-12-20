# Changelog

## 0.2.14 — 2026-12-20

- Complete the Team conversation UI for message replies, reaction controls, pin/unpin, author-only edit/delete, live presence, typing indicators and author-visible read receipts.
- Add in-conversation search, saved-conversation access, pinned-message list and per-conversation notification/mute/sound/desktop preferences to the agent Team workspace.
- Connect interactive controls to participant-scoped WordPress REST services and preserve message identity/metadata in the existing polling fallback.
- Improve small-screen Team controls and keep pinned state synchronized during live refresh. Add integration coverage for replies, reactions, pins, presence, typing and read receipts.


## 0.2.13 — 2026-12-20

- Add group-level owner, moderator and member permissions to Team conversations.
- Allow owners and moderators to add agents, let moderators remove regular members, and reserve moderator promotion/demotion and ownership transfer for owners or supervisors.
- Add atomic group ownership transfer; the former owner becomes a moderator, and the new owner receives full group control.
- Allow non-owner participants to leave groups themselves; owners must transfer ownership first. Preserve supervisor override and enforce active membership on every management operation.
- Add responsive group-management controls in the Team workspace and database tests for authorization, ownership transfer, moderator restrictions and member departure.


## 0.2.12 — 2026-12-20

- Recover Team collaboration features natively in WordPress: reactions, author-only 15-minute message edit/delete, message replies, shared pins, private saved conversations and participant-scoped search.
- Add short-lived session-hashed Team online/away presence and typing indicators, plus author-only read receipts derived from participant read cursors.
- Add per-conversation notification modes (all / mentions / off), timed or permanent mute, sound and desktop preferences; apply mute/mention settings when creating in-app notifications.
- Add version 23 WordPress tables and message metadata columns through the plugin installer, plus authenticated REST endpoints and mobile-aware Team workspace controls.


## 0.2.11 — 2026-12-20

- Separate the standalone agent Mail and internal Team workspaces at `/workspace/mail/` and `/workspace/team/`; keep `/workspace/` as a backwards-compatible Mail alias.
- Add a native agent Compose form with multiple To/Cc recipients, allowed shared-inbox selection, sender attribution and idempotent submission.
- Store a newly composed email as a WordPress thread/message and enqueue delivery in the existing transactional outbox.
- Add a per-agent Sent view based on the actual sender identity; historical messages remain unattributed unless their sender was explicitly captured.
- Keep existing sender verification, SMTP2GO/WordPress transport, delivery tracking and secure attachment scanning in the outbound path.


## 0.2.10 — 2026-12-20

- Preserve the agent inbox search, priority/date filters, sort order, selected page and page size when opening a conversation and returning to the queue.
- Retain the queue context after replies, internal notes, follow-up actions and thread closure so agents do not lose their place while working through filtered inboxes.
- Prioritize the selected conversation on mobile by collapsing the availability and email-notification panels while a thread is open; those controls return when the agent goes back to the inbox.
- Extend responsive workspace regression coverage for context-preserving links, action redirects and the focused mobile conversation state.


## 0.2.9 — 2026-12-20

- Require a valid HelpCenter agent-workspace identity when loading an email thread through the thread service, then enforce assigned-thread scope for regular agents; supervisor access remains subject to the existing explicit dual-role boundary.
- Reject customer-facing replies to archived conversations inside the transaction-locked thread service with HTTP 409; archived threads remain readable but read-only even when callers bypass the workspace UI.
- Add REST/database regression coverage for assigned read access, cross-agent read/reply denial, read-only agent capability boundaries, invalid direct service identities and archived-thread reply rejection without message/outbox writes.


## 0.2.8 — 2026-12-20

- Improve the agent inbox on phones: opening a conversation now focuses the selected thread instead of leaving the full inbox list above it, with a clear return-to-inbox link.
- Highlight the selected conversation in the desktop queue, expose the active row to assistive technology, and improve narrow-screen tap targets, attachment layout and long-message wrapping.
- Add a regression test for mobile selected-thread navigation, selected-row semantics and horizontal-overflow safeguards.


## 0.2.7 — 2026-12-20

- Improve the agent conversation attachment experience with inline image thumbnails, browser PDF previews, explicit download actions, MIME/size labels and clearer blocked-scan states.
- Add a private, no-store inline-preview mode to the existing assignment-authorized attachment endpoint; preview is limited to scanned-clean JPEG, PNG, GIF, WebP and PDF files.
- Keep office documents and other formats download-only, reject active or ambiguous MIME types from inline preview, and retain encrypted-at-rest storage, scanner gating, nosniff/CSP protections and audit events.
- Add integration assertions for preview MIME policy, rejection of HTML/SVG inline content, pending-scan blocking and the existing per-thread assignment gate.

## 0.2.6 — 2026-12-20

- Add conversation-linked agent follow-up reminders with UTC-normalized due dates, optional notes, pending/completed/cancelled states and a 20-pending-reminder safety limit per conversation.
- Add assigned-agent and supervisor REST authorization for scheduling and completing/cancelling reminders; expose reminder history and actions in the agent conversation workspace.
- Dispatch due reminders in bounded five-minute WP-Cron batches to the conversation's current assignee, keep unassigned-thread reminders pending, cancel reminders for closed/archived threads, and prevent duplicate notifications with row-locked dispatch markers.
- Add a dedicated in-app follow-up-due notification event and database integration coverage for assignment protection, reminder lifecycle, due dispatch idempotency and reassignment-aware delivery.

## 0.2.5 — 2026-12-20

- Add durable private reply drafts per agent and conversation, with automatic debounced saving, server-side restoration, and a protected authenticated REST save/clear endpoint.
- Enforce existing agent workspace and thread-assignment checks while saving and loading drafts; supervisors also receive separate per-user drafts rather than shared drafts.
- Clear the current agent's saved draft in the same database transaction that queues a customer reply, and preserve the reply text/draft when queuing fails.
- Upgrade the WordPress schema to version 20 with an indexed draft table and add database integration coverage for autosave endpoint authorization, cross-agent isolation, failed-send retention and successful-send cleanup.

## 0.2.4 — 2026-12-19

- Add staff-only internal notes to email conversations in the agent workspace. Notes are stored as internal-visibility message records and are never enqueued for customer email delivery.
- Add assigned-agent and supervisor authorization, row-locked writes, thread activity updates, audit events, a separate authenticated REST action and a clearly distinguished private-note composer in the agent conversation view.
- Expose internal notes only in the agent workspace thread detail; preserve customer-visible filtering in the supervisor conversation-history view.
- Add WordPress database integration coverage for REST creation, assigned-agent restrictions, staff-only visibility and absence of customer-delivery outbox events.


## 0.2.3 — 2026-12-19

- Complete the isolated /control/ team and pool management workflow with safe rename and Active/Inactive controls. Deactivation preserves memberships, stable pool keys and inbox route references; inactive routes pause automatic assignment until reactivated.
- Expose existing agent membership controls for team-manager status, automatic-assignment eligibility and per-team open-thread capacity overrides.
- Add authenticated REST edit endpoints for teams and pools, plus database regression coverage for status changes, route-reference preservation, pool-key stability, membership retention and duplicate team names.
- Keep agent identity and HelpCenter roles authoritative in the existing HelpCenter user system; the Communication Suite only manages email-team membership, email availability and email workload limits.
- Exclude inactive team memberships from Shared Pool routing candidates. Repair the authenticated pool-edit route registration and add assignment-level tests for inactive team, shared-pool and named-pool routes.


## 0.2.2 — 2026-12-19

- Read sender authentication from the original top-level MIME headers and trust only the first `Authentication-Results` field when its authserv-id is `mx.cloudflare.net`; later duplicate fields are never used as a fallback.
- Record trusted SPF, DKIM and DMARC verdicts in the inbound event log, and mark absent, malformed or non-Cloudflare first fields as unavailable without exposing the full authentication header.
- Preserve the original authentication headers unchanged in the Cloudflare-to-WordPress transport and add regression coverage for folded headers, conflicting duplicates and forged first headers.
- Keep DMARC policy enforcement at Cloudflare Email Routing, which evaluates the sender domain's published policy before delivering to the Worker; do not blanket-reject DMARC failures that are allowed by a sender's `p=none` policy.


## 0.2.1 — 2026-12-19

- Make SMTP2GO webhook setup repeat-safe by reusing the saved provider webhook ID and updating the existing endpoint; read provider state before creating a new webhook and verify the ID after registration.
- Make Cloudflare Email Routing setup safe to rerun: read the zone's Email Routing status, skip repeated DNS onboarding when the zone is already enabled/ready, and avoid duplicate per-inbox Worker rules.
- Add a strict Cloudflare MX preflight. Existing non-Cloudflare MX records block onboarding before Worker deployment; DNS-read failures also fail closed. The plugin never deletes or overwrites an existing mail provider's MX records.
- Prevent unauthenticated inbound and SMTP2GO callback requests from generating webhook secrets as a side effect.
- Inventory installed and active SMTP/mailer plugins separately in the isolated Control Centre. Inactive plugins are clearly identified; Automatic mode only uses an active mailer.
- Add regression tests for webhook update/idempotency, external MX blocking, Cloudflare DNS permission failures, repeat setup on an enabled zone, and installed-versus-active SMTP plugin detection.

## 0.2.0 — 2026-12-19

- Replace the placeholder integration URL setting with a dedicated, isolated Control Centre setup centre for outbound mail, inbound Cloudflare email, sender verification and attachment scanning.
- Add encrypted-at-rest SMTP2GO API, webhook bearer, inbound HMAC and Cloudflare API credentials with legacy wp-config.php constant compatibility; plaintext credentials are never returned to the browser.
- Detect existing WordPress SMTP/mailer plugins (including the official SMTP2GO WordPress plugin) and reuse the selected provider through wp_mail() without copying, modifying or exposing its credentials.
- Add Automatic / WordPress mailer / direct SMTP2GO API transport selection. Automatic mode reuses a single detected mailer, refuses conflicting multiple mailers, and falls back to direct SMTP2GO when no supported plugin is active and an API key is saved.
- Route outbound replies and attachments through the selected transport while preserving RFC Message-ID, In-Reply-To and References headers; enforce SMTP2GO sender verification only when the direct SMTP2GO API transport is selected.
- Add SMTP2GO connection testing, sender-domain or email verification workflows, and automatic idempotent delivery-webhook registration/update with a generated encrypted bearer token.
- Add Cloudflare account/token/domain verification, inbound Worker deployment, private HMAC secret provisioning, Worker health test, MX preview and explicit-confirmation Email Routing activation with per-inbox Worker rules.
- Add Control Centre ClamAV enablement, socket path and timeout settings, automatic local socket detection and an EICAR self-test; scanner remains fail-closed when no clean verdict is returned.
- Move inbound event diagnostics, retention policies and system health into dedicated Control Centre views rather than leaving them on legacy wp-admin pages.
- Add regression coverage for encrypted secret storage, existing SMTP plugin scenarios, direct SMTP2GO delivery and attachments, webhook registration, independent setting preservation and the full mocked Cloudflare Worker/Email Routing setup flow.
- Update operational documentation for automatic provider selection, DNS/MX approval, sender verification, ClamAV setup and end-to-end validation.

## 0.1.3 — 2026-12-19
- Tighten staging readiness to validate every active sending-enabled inbox against its exact verified sender or verified domain, preventing unrelated verified sender records from producing a false ready result; add regression coverage.
- Add dependency-free WP-CLI readiness smoke tests for command registration, JSON/table output, prerequisite blocker reporting, warning behavior and zero database writes.
- Add a read-only WP-CLI staging preflight for required tables, SMTP2GO credential presence, inbound and delivery webhook secrets, worker schedules, active receiving inboxes and locally verified senders. Supports table and JSON output; makes no provider requests, queue mutations or email sends.
- Add a full lifecycle WordPress integration test covering signed inbound email receipt, automatic team assignment, authenticated agent reply, outbox worker execution with a mocked SMTP2GO response, an early delivery webhook during the in-flight send request, authenticated delivery webhook, RFC Message-ID customer reply threading, agent closure and supervisor reopening; the test does not send real email.
- Preserve SMTP2GO RFC Message-ID values in delivery webhooks and match early delivery events before the provider email ID is returned; add a regression test proving delivery state is retained without a stored SMTP2GO email ID.
- Add bounded 10/25/50-row pagination to the agent inbox and supervisor conversation queue, including total counts, page clamping, result ranges and REST pagination metadata.
- Add per-user saved conversation filter views in both workspaces. Saved views are separated by agent/admin context, limited to 10 per user per workspace, and support create, apply and delete without a schema migration.
- Add integration coverage for pagination totals and boundaries, saved-view ownership, context permissions, sanitization, the 10-view limit and deletion.
- Add agent and supervisor conversation-list search across customer name, customer email and subject, plus priority/date filters and safe sorting by activity, priority or customer; expose the same filters through the agent/admin thread-list REST endpoints.
- Add supervisor bulk assignment and unassignment for up to 50 active conversations. Every selected thread is locked and validated before updates; the batch commits atomically, records per-thread audit events and sends recipient-scoped assignment notifications.
- Add database integration coverage for filtered thread queries, date and priority filtering, result ordering, agent assignment visibility, supervisor-only bulk access and all-or-nothing bulk validation.

- Add a supervisor-only customer-visible conversation detail view with chronological inbound/outbound history, sender/recipient metadata, delivery state and clean attachment downloads; internal staff chat remains excluded.
- Add dedicated per-agent email-thread notifications for manual/automatic assignment, reassignment, reassignment removal, customer replies and reopen/close events. Add unread counts to the agent thread list, mark alerts read when the assigned agent opens the thread, and provide in-app polling, mark-all-read and optional desktop alerts.
- Add database version 19 thread-notification storage and admin attachment REST authorization; register the existing private attachment routes with the REST router.
- Add integration coverage for automatic assignment alerts, supervisor-only history, customer attachment metadata, recipient-scoped assignment notifications, notification read receipts and customer-reply alerts.

- Add a supervisor-facing Conversations queue to the standalone `/control/` workspace with unassigned, open, closed and all-thread views, plus per-thread agent assignment controls.
- Add supervisor-only, row-locked assignment, reassignment and manual unassignment. Manual overrides are stored on each thread and are excluded from automatic routing retries so an intentionally unassigned thread stays in the queue.
- Add locked agent-side conversation closure and supervisor-only reopening, with controls in the `/workspace/` agent inbox and `/control/` supervisor queue; archived threads remain immutable.
- Add authenticated admin REST endpoints for reading the conversation queue and changing assignment; preserve the existing agent rule that agents can only read/reply to their own assigned threads.
- Upgrade the thread schema to database version 18 with an assignment-override flag and retry index; add integration coverage for supervisor authorization, agent validation, queue filters, reassignment, closed-thread protection and automatic-routing override behavior.

- Add a password-recovery link to both standalone portal sign-in pages, reusing WordPress's existing reset flow so password changes continue to invalidate scoped sessions.
- Fix scoped logout cookie cleanup so request-local cookie state is cleared even after response headers have been sent.

- Add scoped HttpOnly admin and agent session cookies and a request-identity bridge for standalone portal pages and protected REST routes; enforce route-scope isolation and same-origin plus per-session CSRF nonce checks on session-authenticated REST mutations.
- Switch portal sign-in/sign-out to issue and revoke scoped sessions without issuing or clearing WordPress authentication cookies.
- Add integration coverage for admin/agent route separation and supervisor access to internal staff messaging.


- Automatically revoke all Communication Suite sessions when a user's WordPress password is changed or reset, or the account is deleted.
- Add database integration coverage proving password changes invalidate both admin- and agent-scoped sessions.


- Added the dedicated scoped-session storage schema and opaque bearer-token primitives, including hashed token persistence, expiry, role revalidation, scoped revocation and per-user session revocation. These primitives are not yet wired into portal/REST/attachment request authentication; the existing login compatibility path remains active until that coordinated migration is complete.
- Added database integration coverage for token hashing, scope enforcement, resolution and revocation.
- Hardened standalone portal login so credentials are authenticated and the requested admin/agent area is authorized before a WordPress compatibility cookie is issued; rejected area access no longer calls `wp_logout()` or terminates an existing session. Dedicated Communication Suite session isolation remains a separate implementation milestone.
- Added a dependency-free regression test for portal login ordering and wired it into CI.

- Removed the embedded Communication Suite menu from wp-admin; the standalone `/control/` portal is the only supported management UI.
- Redirected legacy Communication Suite wp-admin page URLs to `/control/` after administrator authorization.
- Separated agent email-desk access from administrator/supervisor permissions; supervisor status alone no longer grants access to agent thread APIs or `/workspace/`.
- Preserved supervisor access to internal staff conversations, group membership management and internal attachment downloads through a distinct staff-messaging permission.
- Added integration coverage for administrator/agent route and REST permission separation.

## 0.1.2 — Unreleased

- Added standalone control-centre delivery-event history with matched/unmatched filters and nonce-protected manual reconciliation.
- Added standalone, paginated audit history with event, object and actor filters.
- Added standalone audit-chain verification and filtered CSV export with spreadsheet-formula neutralization.
- Added standalone integration settings for the dedicated HTTPS Cloudflare Worker URL and server-side credential readiness indicators; secret values are never displayed or stored in options.
- Recorded integration URL changes in the operational audit trail.
- Preserved existing route aliases and backend action compatibility; the management UI is moving to the standalone control centre.

- Added canonical standalone agent workspace routes: `/workspace/` and `/workspace/login/`.
- Added canonical standalone administrator control-centre routes: `/control/` and `/control/login/`.
- Preserved the earlier `/communication/agent/` and `/communication/admin/` routes as compatibility aliases.
- Updated portal navigation, login redirects and post-action redirects to use the canonical standalone URLs.
- Added one-time rewrite-rule refresh for the new route set.
- Added standalone administrator delivery-queue and attachment-security read views with live status counts and recent records.
- Added nonce-protected standalone retry controls for failed outbound email, reusing the transactional retry primitive and its audit event.
- Added standalone attachment rescan and quarantined-file deletion controls; scanner verdicts remain authoritative, and destructive actions retain their existing audit logging.
- No mail delivery, routing, identity, permissions or stored conversation data was intentionally changed.

## 0.1.0

- Initial Communication Suite plugin foundation.

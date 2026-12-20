# Development roadmap

## Phase 1 — Foundation
- [x] Independent GitHub repository and isolated WordPress plugin.
- [x] Dedicated WordPress tables, capabilities, admin inbox registration and protected REST endpoints.
- [x] Cloudflare Worker health and signed JSON ingress adapter.
- [x] D1 schema for inboxes, teams, routing, pools, threads, messages, attachments, audit and outbox.
- [x] Initial eligible-agent assignment primitive.
- [x] GitHub Actions typecheck and unit-test workflow.

## Phase 2 — Inbound email
- [x] Native Cloudflare Email Worker handler.
- [x] Raw RFC 5322 MIME parsing using PostalMime.
- [x] Preserve original raw message in private R2.
- [x] Store parsed text/HTML, threading headers and attachment metadata.
- [x] Store attachment bytes in private R2.
- [x] Reject sender-only addresses and unconfigured/disabled receiving inboxes.
- [ ] End-to-end Email Worker runtime tests with D1 and R2 bindings.
- [x] Read only the first top-level Authentication-Results header, trust it only for `mx.cloudflare.net`, and audit SPF/DKIM/DMARC verdicts without falling through to sender-supplied duplicate fields. Cloudflare Email Routing remains responsible for applying each sender domain's published DMARC policy.
- [ ] Queue-based post-ingress processing, retries, and orphan-object cleanup.

## Phase 3 — Outbound email and routing
- [x] SMTP2GO API adapter with provider response validation and secret-only API key.
- [x] Authenticated reply endpoint with assigned-agent authorization, idempotency key and original-inbox sender locking.
- [x] D1 outbox + Cloudflare Queue delivery consumer, retry handling and scheduled pending-event dispatcher.
- [x] RFC Message-ID, In-Reply-To and References header generation.
- [x] SMTP2GO sender-domain registration and status refresh endpoints.
- [x] Single-sender email verification request and status refresh fallback.
- [x] Sender verification is fail-closed; sending is enabled only after explicit provider confirmation.
- [x] WordPress admin sender verification page with server-side Cloudflare API proxy.
- [x] Document token setup via wp-config.php without storing secrets in WordPress options.
- [x] Locked From address from the original receiving inbox.
- [ ] Delivery/bounce/complaint status webhooks and reconciliation.
- [x] Standalone control-centre delivery-event history, matched/unmatched filtering and manual reconciliation.
- [x] Standalone control centre is the sole Communication Suite management UI; legacy wp-admin page links redirect there.
- [x] Administrator/supervisor privileges are separated from agent email-desk access; internal staff messaging remains separately authorized.
- [x] Isolated supervisor UI for team and named-pool creation, rename, activate/deactivate, membership management, agent email availability/capacity, and inbox route editing; agent identities and roles remain owned by HelpCenter.
- [x] Authenticated REST edit endpoints for teams and named pools, with database coverage for preserved memberships/routes and inactive auto-assignment pause.
- [ ] Availability, workload and fair round-robin assignment tests.

## Phase 4 — Agent workspace and internal communications
- [x] Staff-only internal notes in the agent conversation view, with assigned-agent checks, a distinct REST action, audit history, and tests proving notes never enter the customer email outbox or customer-visible history.
- [x] Private per-agent email reply drafts with debounced autosave, server-side restoration, assignment authorization and transactional cleanup after reply queueing.
- [x] Agent follow-up reminders with due dates, optional notes, completion/cancellation actions, current-assignee notifications and duplicate-safe scheduled dispatch.
- [x] Agent email attachment experience with scanned-clean image thumbnails, PDF preview, secure download links, explicit scan-state messaging and attachment preview authorization tests.
- [ ] Responsive agent email inbox and conversation view.
- [x] Mobile selected-thread navigation: focus the open conversation on narrow screens, retain a clear route back to the queue, and guard long messages/attachments against horizontal overflow.
- [x] Preserve agent inbox context across conversation navigation and actions, and prioritize the open conversation on mobile by collapsing secondary availability/notification panels until returning to the queue.
- [x] Server-side read/reply authorization: verify agent identity and assignment at thread-read boundaries, enforce reply capability/assignment inside the locked write path, and keep archived conversations read-only with REST regression coverage.
- [ ] Direct messages, group chats, channels, moderators, mentions and search.
- [ ] Durable internal chat messages and outbox-based notifications.

## Phase 5 — Integration and release
- [ ] Explicit HCK ticket linking/conversion contract.
- [ ] Staging provisioning, end-to-end mail tests and deliverability checks.
- [ ] Production provisioning only after resource inventory and explicit approval.

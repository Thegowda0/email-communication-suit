# Development roadmap

## Phase 1 — Foundation (in progress)
- [x] Independent GitHub repository and plugin skeleton.
- [x] Isolated WordPress tables, roles and capabilities.
- [x] Company inbox registration with sender-only enforcement.
- [x] Cloudflare Worker health and signed inbound envelope endpoint.
- [x] D1 schema for teams, routing, threads, messages, attachments, audit and outbox.
- [x] Agent pool schema and atomic first-pass assignment primitive.
- [ ] Full local/CI test run and schema integration test.

## Phase 2 — Reliable email transport
- Raw MIME ingress and parser.
- R2 raw-message and attachment storage, quarantine and scanning state.
- SMTP2GO send adapter with locked original-inbox From identity.
- RFC email threading headers and delivery/bounce events.
- Queue consumers, retry policy and dead-letter handling.

## Phase 3 — Routing and agent workspace
- Admin CRUD for teams, agents, pools and routes.
- Availability and workload controls.
- Round-robin fairness and assignment concurrency tests.
- Responsive agent inbox, thread view, notes, drafts, attachments and follow-ups.
- Server-side read/reply authorization.

## Phase 4 — Internal communications
- Direct messages, group chats and channels.
- Membership, moderator permissions, mentions, reactions and search.
- Durable chat messages and outbox-based realtime notifications.

## Phase 5 — Integration and release
- Explicit HCK ticket linking/conversion contract.
- Staging provisioning, end-to-end tests and mail deliverability checks.
- Production provisioning only after resource inventory and approval.

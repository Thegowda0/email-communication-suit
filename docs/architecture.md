# Communication Suite architecture

## Boundaries

The WordPress plugin owns operator-facing administration, WordPress identity mapping, capabilities and the agent/customer UI integration. The dedicated Cloudflare service owns inbound email processing, durable email state, outbound delivery jobs, attachment objects and realtime event delivery.

The service is isolated from HelpCenter/HCK live chat and ticket storage. Linking or converting an email conversation to an HCK ticket must use an explicit integration contract and retain the original email thread.

## Target Cloudflare components

- Workers: authenticated API, inbound email webhook/Email Worker ingress, SMTP2GO delivery adapter.
- D1: inbox configuration, teams, memberships, routing, threads, messages, audit and idempotency records.
- R2: raw MIME, attachments and large message bodies where appropriate.
- Queues: inbound parsing, outbound delivery, retries and dead-letter handling.

Durable Objects and Vectorize are not part of this design.

## Message lifecycle

1. Receive raw email and verify the ingress source.
2. Resolve the recipient to an enabled receiving inbox; reject sender-only identities.
3. Parse MIME safely, validate attachment limits/types and persist raw source to private object storage.
4. Deduplicate using provider Message-ID and normalized content identity.
5. Persist thread/message and an outbox event before publishing notifications.
6. Apply route policy: team, shared pool, or manual queue.
7. Assign to an eligible agent using round-robin with workload and availability constraints.
8. On reply, authorize the assigned agent/team manager/admin and enforce inbox sending policy.
9. Set From to the original receiving company address, not the agent's personal address.
10. Send through SMTP2GO, preserve Message-ID/In-Reply-To/References, record delivery state and retry safely.

## Safety boundaries

No production provisioning or DNS/MX mutation is performed by the plugin. Provider credentials belong in Cloudflare secrets. MX changes require an inventory of the existing mail provider and explicit approval.

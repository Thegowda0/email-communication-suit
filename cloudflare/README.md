# Cloudflare communication service

## Implemented
- Worker health endpoint and signed JSON ingestion adapter.
- Native Cloudflare Email Service `email()` event handler.
- MIME parsing with PostalMime (plain text, HTML alternatives, headers and attachments).
- Private R2 archival of the original RFC 5322 message and attachment payloads.
- D1 thread/message/attachment/audit/outbox persistence.
- Sender-only address rejection and receiving-inbox enforcement.
- Initial agent assignment attempt after durable message persistence.
- Authenticated assigned-agent reply endpoint with stable idempotency keys.
- SMTP2GO outbound API adapter with API response validation.
- D1 outbox, Cloudflare Queue consumer, retry handling and scheduled pending-event recovery.
- Locked customer-facing From identity to the original receiving inbox; sender verification is required.

## Bindings
The staging Worker expects:
- D1 binding `DB`
- Private R2 bucket binding `RAW_EMAILS`

Set the D1 and R2 resource IDs/names in `wrangler.toml` only after the staging resources have been provisioned. Provider secrets must be configured using Wrangler secrets and must not be committed.

## Local Email Worker test
Run `npm install`, `npm run typecheck`, `npm test`, then `npm run dev`. Wrangler exposes its local Email Worker test endpoint at `/cdn-cgi/local/email`; submit a raw RFC 5322 message with a Message-ID header and the configured recipient.

## Not yet implemented
Queue consumers/outbox delivery, attachment malware scanning, outbound SMTP2GO adapter, delivery/bounce webhooks, full agent workspace and internal chat. Do not point production MX records or routing rules at this Worker yet.

# Security and operations

## Secrets

Use Cloudflare Worker secrets for `API_BEARER_TOKEN`, `INBOUND_WEBHOOK_SECRET`, and `SMTP2GO_API_KEY`. Never commit credentials or put them in client-side JavaScript or ordinary WordPress options.

## Inbound webhook

The first inbound API accepts a normalized JSON envelope at `POST /v1/inbound/email`. The sender must calculate an HMAC-SHA256 signature over the exact raw request body and send it as `X-HCCS-Signature: sha256=<hex>`. The Worker verifies the signature before parsing. This is a service-to-service adapter contract, not a raw MIME receiver yet.

## Idempotency and durability

Provider Message-ID is unique in the message table. The Worker persists message and outbox event in a D1 batch before returning accepted. Duplicate deliveries return a duplicate result. Outbox delivery to queues/realtime is the next service phase; pending events remain durable in D1 meanwhile.

## Email identity policy

The inbound recipient must map to an active inbox with receiving enabled. A local-part beginning with `noreply` or `no-reply` is rejected. The outbound sender must later be resolved from the thread's original inbox, and must never be supplied by the agent's browser.

## Current limitations

This initial Worker does not yet parse raw MIME, store attachments in R2, deliver SMTP2GO messages, or assign agents. Do not route production MX records to it until raw email ingress and provider verification are completed and tested.

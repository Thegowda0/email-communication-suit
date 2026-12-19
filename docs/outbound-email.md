# Outbound replies and SMTP2GO

## SMTP2GO adapter

The Worker sends through `POST https://api.smtp2go.com/v3/email/send` using the `X-Smtp2go-Api-Key` header. The key is a Cloudflare Worker secret named `SMTP2GO_API_KEY`; it is never stored in WordPress or sent to browser clients.

The adapter checks both HTTP status and SMTP2GO's JSON `data.succeeded`, `data.failed`, and `data.failures` fields. HTTP 200 alone is not treated as delivery success.

## Reply endpoint

`POST /v1/threads/{threadId}/reply`

Required headers:
- `Authorization: Bearer <service token>`
- `X-HCCS-Agent-ID: <WordPress agent user ID>`
- `Idempotency-Key: <stable key for this send attempt>`

JSON body accepts `textBody` and/or `htmlBody`. The API does not accept a browser-supplied From address, recipient or subject. It resolves the customer and From identity from the stored thread and inbox.

The server permits a reply only when the thread is assigned to the requesting agent, the inbox permits sending, and the sender identity has been marked verified. The sender identity is locked to the original receiving inbox. Replies carry Message-ID, In-Reply-To and References headers.

## Durable delivery

The reply and outbox event are written to D1 before the Worker queues delivery. A scheduled dispatcher retries pending outbox events. Queue delivery retries transient SMTP2GO failures; permanent provider rejection is recorded as failed. The delivery lock reduces duplicate sends during concurrent queue delivery. As with most external email APIs, a crash after provider acceptance but before local confirmation can still create an at-least-once duplicate risk; reconcile provider delivery records for those rare cases.

## Sender verification gate

The D1 `sender_verified` flag defaults to false. Sending remains blocked until a future admin verification workflow confirms that the address/domain is authorized in SMTP2GO. Do not manually set this flag just to bypass provider verification.

## Provider reference

SMTP2GO's standard send API documentation: https://developers.smtp2go.com/docs/send-an-email and https://developers.smtp2go.com/reference/send-standard-email.

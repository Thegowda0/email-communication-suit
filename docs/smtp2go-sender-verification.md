# SMTP2GO sender verification

The Worker exposes authenticated admin endpoints. All require
`Authorization: Bearer <API_BEARER_TOKEN>`. The SMTP2GO API key is only read
from the Cloudflare Worker secret `SMTP2GO_API_KEY`.

## Domain verification (recommended)

1. Register the domain:
   `POST /v1/admin/senders/domain`
   JSON: `{"domain":"example.com"}`
2. The service calls SMTP2GO `POST /v3/domain/add` with
   `auto_verify:false` and `requisition_ssl:false`. This intentionally does
   not attempt verification or request an SSL certificate.
3. Review the DNS instructions returned by SMTP2GO and add the provider-issued
   records manually at the authoritative DNS host. This service does not modify
   DNS.
4. Refresh status:
   `GET /v1/admin/senders/domain?domain=example.com`
   The service calls `POST /v3/domain/view`. Only an explicit provider
   verification state marks inboxes at that domain as sender-verified.

## Single sender fallback

Use this only when domain verification is not possible.

- Request verification: `POST /v1/admin/senders/email`
  JSON: `{"email_address":"support@example.com"}`
- Refresh: `GET /v1/admin/senders/email?email_address=support@example.com`

SMTP2GO sends its verification email to that address. A person with access to
that mailbox must complete the provider's confirmation flow. The service never
marks the address verified merely because the request was accepted.

## Safety rules

- No DNS or MX records are changed by these endpoints.
- The API key is never returned to callers.
- Unknown provider status fields fail closed and leave sending disabled.
- Domain verification authorizes all inboxes at that domain; single-sender
  verification authorizes only the exact email address.
- Outbound delivery still checks the D1 `sender_verified` flag before sending.

Official SMTP2GO references:
- https://developers.smtp2go.com/reference/add-sender-domain
- https://developers.smtp2go.com/reference/view-sender-domains
- https://developers.smtp2go.com/reference/add-a-single-sender-email
- https://developers.smtp2go.com/reference/view-all-single-sender-emails
- https://developers.smtp2go.com/docs/getting-started

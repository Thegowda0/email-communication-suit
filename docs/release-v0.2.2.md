# HelpCenter Communication Suite v0.2.2

## Inbound sender-authentication handling

The Cloudflare Email Worker continues to forward the original RFC 5322 bytes without parsing or rewriting them. The WordPress inbound receiver now reads the top-level header block and uses only the first `Authentication-Results` field.

A result is considered trusted only when that first field has the authentication service identifier `mx.cloudflare.net`. The parser unfolds header continuation lines, extracts SPF, DKIM and DMARC result tokens, and stores a compact audit event. If the first field is absent, malformed or identifies another service, the verdict is unavailable. The receiver never searches later repeated fields for a Cloudflare-looking value.

This follows Cloudflare's current Email Workers guidance. Cloudflare Email Routing performs SPF, DKIM and DMARC checks before invoking the Worker and applies the sender domain's published DMARC policy. The Communication Suite records the result for support and security diagnostics; it does not add a blanket rejection for every `dmarc=fail`, because that would reject legitimate mail from domains whose published policy is `p=none`.

## Validation

- Cloudflare Worker transport test verifies byte-for-byte preservation when the message contains multiple Authentication-Results headers.
- WordPress database lifecycle test verifies a folded Cloudflare-first header is trusted even when a later duplicate conflicts.
- WordPress database test verifies a forged/non-Cloudflare first field makes authentication unavailable even when a later field claims to be from Cloudflare.
- Existing PHP lint, WordPress database tests, Cloudflare typecheck/tests and plugin ZIP build run in GitHub Actions.

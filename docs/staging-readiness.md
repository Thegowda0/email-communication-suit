# Communication Suite staging readiness

Run from the WordPress installation root after activating the plugin and completing its database upgrade:

    wp hccs readiness
    wp hccs readiness --format=json

The command is read-only. It does not contact SMTP2GO or Cloudflare, reveal secret values, alter settings, claim or retry queue items, or send email. A non-zero exit indicates one or more hard prerequisites are missing.

## Hard prerequisites

- Required tables exist: inboxes, threads, messages, outbox, sender verifications and delivery events.
- HCCS_SMTP2GO_API_KEY is defined in wp-config.php.
- HCCS_INBOUND_WEBHOOK_SECRET and HCCS_SMTP2GO_WEBHOOK_TOKEN are each at least 32 characters.
- Outbound processing and delivery-event reconciliation have scheduled events.
- At least one active inbox is enabled to receive.
- At least one sender address or domain has locally stored SMTP2GO status verified.

The command checks local credential presence and sender state only. It does not validate the API key with SMTP2GO, DNS, SPF, DKIM, DMARC, MX records, the Cloudflare bridge, webhook reachability or mailbox delivery.

## Cron verification

WP-Cron execution is always reported as a warning. A scheduled timestamp does not prove execution. If DISABLE_WP_CRON is enabled, configure a server cron to invoke wp-cron.php. Confirm recent execution using hosting/server logs before live acceptance testing.

## Controlled live acceptance test

Only after the preflight has no blockers:

1. Use a dedicated staging WordPress site, staging inbox and approved sender domain/address.
2. Verify inbound routing from the actual provider/Cloudflare bridge into the staging inbox.
3. Send one explicitly approved test reply from the staging agent workspace to a mailbox controlled by the test operator.
4. Confirm outbound queue transitions, SMTP2GO provider events and actual mailbox receipt.
5. Reply from that controlled mailbox and confirm the reply is appended to the original thread.
6. Record timestamps, provider event IDs and message/thread IDs; redact email addresses and all credentials from shared logs.

Do not run this test against production customer inboxes. This checklist is not authorization to send email; obtain explicit approval for the test recipient and send action first.

## Automated command coverage

The CI suite runs `tests/readiness-cli-smoke.php`. It verifies WP-CLI command registration, successful JSON/table output, cron warning behavior, blocking prerequisite counts and the non-mutating database boundary. It uses a local WordPress database stub and does not require a live WP-CLI installation or provider credentials.

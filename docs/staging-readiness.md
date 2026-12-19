# Communication Suite staging readiness

Run from the WordPress installation root after activating the plugin and completing its database upgrade:

    wp hccs readiness
    wp hccs readiness --format=json

The command is read-only. It does not contact SMTP2GO or Cloudflare, reveal secret values, change settings, mutate queues or send email.

## Complete setup in the isolated Control Centre

1. Open /control/ and choose **Integrations**.
2. Under **Outbound email**, use Automatic mode to reuse one detected WordPress SMTP plugin, or save an SMTP2GO API key and select direct SMTP2GO. The plugin does not read or overwrite credentials stored by other SMTP plugins.
3. Send a WordPress mailer test to an operator-controlled mailbox, or test SMTP2GO API authentication, then confirm the message/test results at the actual provider and destination mailbox.
4. When direct SMTP2GO API is selected, use **Sender verification** to register and verify every sending domain/address. A message must not be sent from an identity SMTP2GO has not authorised.
5. For SMTP2GO delivery status, register the Suite's authenticated webhook from Integrations.
6. Under **Cloudflare inbound email**, provide a scoped token, account ID and receiving domain. Verify the account/zone and review the current MX records. If any non-Cloudflare MX records remain, onboarding is blocked before a Worker is uploaded or DNS is changed; migrate the existing provider first or use a dedicated receiving subdomain. Once MX preflight is clear, explicitly approve Email Routing/DNS activation. Re-running setup on a ready Cloudflare zone skips the DNS enable step and only reconciles missing inbox routes.
7. Under **Attachment malware scanning**, enable/configure the local ClamAV socket or register a trusted scanner filter. Run the ClamAV self-test after the daemon is installed and accessible. Attachments stay blocked until a scanner returns clean.

## Hard prerequisites

- Required WordPress tables exist: inboxes, threads, messages, outbox, sender verifications and delivery events.
- A usable outbound transport is selected. In Automatic mode this means one supported active mailer plugin or a saved SMTP2GO API key. Installed but inactive SMTP plugins are not used until activated.
- An inbound HMAC secret exists after the Cloudflare Worker setup is completed.
- The outbound processing and delivery-event reconciliation events are scheduled.
- At least one active inbox is enabled to receive.
- At least one active sending-enabled inbox is configured. When direct SMTP2GO API is selected, its exact sender/domain must be verified in SMTP2GO.
- SMTP2GO delivery webhook token may be generated during registration. Provider registration must be confirmed in the Control Centre.
- A real attachment scanner must be configured before using attachments; the scanner remains fail-closed.

The command checks local prerequisite state only. It does not verify SMTP2GO API access, send or deliver a mailbox message, verify DNS records, test SPF/DKIM/DMARC, invoke Cloudflare, receive an inbound message or probe the ClamAV daemon.

## Cron verification

A scheduled timestamp does not prove execution. If DISABLE_WP_CRON is enabled, configure a server cron to invoke wp-cron.php. Confirm recent execution using hosting/server logs before live acceptance testing.

## Controlled live acceptance test

Only after the preflight has no blockers:

1. Use a dedicated staging WordPress site, staging inbox and approved sender domain/address.
2. Send one explicitly approved outbound test message to an operator-controlled mailbox and confirm actual receipt.
3. Confirm the outbox status, provider email ID and provider delivery event.
4. Send a message from an external controlled mailbox to an enabled receiving inbox and confirm the Worker forwards it into the correct WordPress thread. Confirm the inbound log records a `sender_authentication` event; a trusted verdict must come only from the first top-level `Authentication-Results` field with authserv-id `mx.cloudflare.net`. A missing or untrusted first field is reported as unavailable rather than replaced by a later duplicate.
5. Reply from the controlled mailbox and confirm that reply is appended to the original conversation.
6. Test clean and quarantined attachment verdicts using the scanner's documented test procedure.
7. Record UTC timestamps, provider event IDs and message/thread IDs; redact addresses and all credentials from shared logs.

Cloudflare Email Routing activation changes domain-wide MX/SPF records. Do not perform this test on a production domain whose existing email provider must remain in service unless the domain's mail-routing migration has been planned and explicitly approved.

## Automated command coverage

CI runs tests/readiness-cli-smoke.php and tests/integrations-smoke.php. They cover readiness behavior, provider selection, encryption/redaction of saved secrets, WordPress SMTP plugin reuse, SMTP2GO API calls, webhook registration and outbound attachment packaging using mocked provider responses. They do not replace a live provider acceptance test.
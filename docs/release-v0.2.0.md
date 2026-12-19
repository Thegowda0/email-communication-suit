# HelpCenter Communication Suite v0.2.0

Release track: stable WordPress plugin update.

The installable plugin package is built from `wordpress-plugin/helpcenter-communication-suite/` and attached to this GitHub Release as `helpcenter-communication-suite.zip`. Existing installations with the HelpCenter Communication Suite updater can discover the latest stable release from the repository and install the package through WordPress Updates.

## Included in v0.2.0

- Isolated Control Centre integration setup for outbound email, SMTP2GO, Cloudflare inbound email and attachment malware scanning.
- Automatic reuse of one supported active WordPress SMTP plugin through `wp_mail()`, including the official SMTP2GO for WordPress plugin, without copying or overwriting its provider credentials.
- Direct SMTP2GO API transport as an alternative, encrypted credential storage, sender verification, connection tests and idempotent webhook registration/update.
- Cloudflare account and zone verification, inbound email Worker deployment, HMAC secret provisioning, Worker health test, MX preview and per-inbox Email Routing rule creation after explicit DNS/MX confirmation.
- Dashboard-managed local ClamAV socket configuration, detection and EICAR self-test. Attachments remain fail-closed unless a trusted scanner explicitly returns clean.
- Dedicated Control Centre pages for inbound diagnostics, retention policies and system health.
- Expanded regression tests for WordPress mailer selection, SMTP2GO delivery and attachments, encrypted credentials, settings isolation, and mocked Cloudflare deployment and routing.

## Setup after updating WordPress

1. Open `/control/` → **Integrations**.
2. Leave **Automatic** selected to reuse one active supported SMTP plugin. If no supported mailer plugin is active, enter an SMTP2GO API key and save it to use the direct SMTP2GO API.
3. Send a test message to a mailbox you control and verify actual receipt. For direct SMTP2GO API delivery, complete sender/domain verification and register the delivery webhook in Integrations.
4. For inbound email, provide a scoped Cloudflare API token, account ID and receiving domain. Verify the zone, review current MX records and explicitly approve Email Routing activation before creating the Worker and receiving rules.
5. Configure a local ClamAV daemon or another trusted scanner before using attachments. Run the scanner self-test after the daemon is installed and accessible.
6. Review **System health**, **Inbound log** and **Delivery queue** after controlled end-to-end testing.

Provider credentials and generated webhook/HMAC tokens are encrypted in the WordPress database. Existing wp-config.php constants remain supported as legacy overrides. SMTP plugin credentials are not read or changed by the Communication Suite.

## Operational boundaries

This release publishes the WordPress plugin update package. It does not install the package on a WordPress site, create provider credentials, install the operating-system ClamAV daemon, or perform a live DNS/MX migration. Cloudflare Email Routing activation affects domain-wide inbound MX/SPF configuration and requires explicit administrator approval. Complete controlled live tests before relying on production inbound email, outbound delivery or attachment scanning.

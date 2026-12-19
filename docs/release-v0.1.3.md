# HelpCenter Communication Suite v0.1.3

Release track: stable WordPress plugin update.

The installable package is built from `wordpress-plugin/helpcenter-communication-suite/` and published as the `helpcenter-communication-suite.zip` asset on the matching GitHub Release. The WordPress updater checks the repository's latest stable GitHub Release and offers the attached package when its version is newer than the installed plugin.

## Included in this release

- WordPress-native shared email inboxes, team/pool routing, agent workspaces and supervisor control centre.
- Internal agent direct/group conversations, participant permissions, unread tracking and in-app notifications.
- SMTP2GO outbound email queue, retry handling, RFC Message-ID threading and delivery-event webhook receiver.
- Encrypted attachment storage, fail-closed scanner coordination, quarantined-file review/disposal and optional local ClamAV adapter.
- Read-only staging readiness preflight and expanded WordPress/MySQL integration coverage.
- Cloudflare Email Worker transport bridge source and tests; the Worker is not deployed by this release.

## Operational requirements before enabling live email

- Configure SMTP2GO API credentials and verify each sending inbox/domain.
- Configure the SMTP2GO delivery webhook token and provider callback.
- Deploy and configure the Cloudflare inbound Email Worker, WordPress endpoint URL and matching HMAC secret; configure DNS/MX/email routing separately.
- Configure a real attachment scanner. The local ClamAV adapter requires a running, tested clamd daemon; attachments remain blocked unless scanning returns an explicit clean verdict.
- Complete controlled live tests for inbound email, outbound delivery, webhooks and attachment scanning.

This release publishes the plugin update package. It does not modify a WordPress installation, deploy Cloudflare resources, or change DNS/MX records.

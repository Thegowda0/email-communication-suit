# HelpCenter Communication Suite v0.2.1

Release track: stable WordPress plugin update.

The installable WordPress package is attached to this GitHub Release as `helpcenter-communication-suite.zip`. Existing installations with the plugin updater can discover this stable release through WordPress Updates.

## Included in v0.2.1

- SMTP2GO webhook registration reuses its saved provider webhook ID and updates the same endpoint on subsequent setup attempts.
- Cloudflare Email Routing setup now checks current zone status, skips repeated DNS enablement on ready zones, and recognises already-configured per-inbox Worker rules.
- Cloudflare onboarding reads the target domain's MX records before deploying a Worker. Existing non-Cloudflare MX records block setup before any Worker deployment or DNS change.
- Cloudflare DNS-read failures fail closed; the setup wizard will not assume that an unreadable MX list is empty.
- Unauthenticated inbound requests and SMTP2GO delivery callbacks no longer generate or persist webhook secrets as a side effect.
- The isolated Control Centre inventories installed and active mailer plugins separately. An inactive plugin is displayed but is not selected for delivery.
- Added regression tests for SMTP2GO webhook idempotency, Cloudflare external-MX protection, DNS permission failures, repeat setup on an enabled Email Routing zone, and active/inactive SMTP plugin detection.

## Setup and upgrade

1. Update the plugin to v0.2.1 from **WordPress → Dashboard → Updates**, or install the attached ZIP.
2. Open `/control/` → **Integrations** and review the selected outbound transport.
3. If a mailer plugin is installed but inactive, activate and configure one provider from WordPress Plugins; the Control Centre identifies it as inactive and does not assume it can send. Automatic mode reuses exactly one supported active mailer through `wp_mail()`.
4. If using direct SMTP2GO API, verify the sending domain/address and register the delivery webhook. Repeating webhook setup updates the existing provider webhook instead of adding a second one.
5. For Cloudflare inbound email, connect a scoped token and verify the zone. Review the MX preflight. Existing non-Cloudflare MX records must be migrated or a dedicated receiving subdomain chosen before Email Routing onboarding can proceed.
6. Once the Cloudflare zone is enabled and ready, re-running setup reconciles new receiving-inbox rules without repeating the DNS onboarding request.

## Cloudflare MX safety

Cloudflare Email Routing onboarding requires Cloudflare DNS and does not onboard a zone while non-Cloudflare MX records remain. The plugin deliberately does not delete or replace Google Workspace, Microsoft 365 or other provider MX records. Plan and complete an inbound email migration before switching the domain, or use a dedicated receiving subdomain where appropriate. Cloudflare documents this existing-MX restriction and the Email Routing enable/rules APIs:
- https://developers.cloudflare.com/email-service/get-started/route-emails/
- https://developers.cloudflare.com/api/email-routing/methods/enable/
- https://developers.cloudflare.com/api/email-routing/rules/methods/create/

## Operational boundaries

The release publishes the plugin update package only. It does not connect to your SMTP2GO or Cloudflare account, deploy Worker resources to your account, change DNS, install the plugin on a live WordPress site, or install the operating-system ClamAV daemon. Configure provider credentials and complete controlled live mail tests in the isolated Control Centre before relying on production email.

# Outbound email and mailer selection

Customer replies are persisted to the WordPress hccs_* message/outbox tables before transport. The selected mail transport is managed in the isolated **Control Centre → Integrations** screen.

## Automatic selection

Automatic mode follows this order:

1. Detect one supported active WordPress mailer plugin and send via WordPress wp_mail().
2. This includes the official SMTP2GO for WordPress plugin. It takes over wp_mail(); the Suite delegates to it rather than attempting a second direct API send. The existing plugin's credentials and configuration are left untouched. The official plugin description confirms that it replaces the built-in wp_mail() transport. https://wordpress.org/plugins/smtp2go/
3. If multiple supported mailer plugins are active, fail closed and ask an administrator to disable duplicates.
4. If no supported mailer plugin is active but the Suite has a saved SMTP2GO API key, use the SMTP2GO API directly.
5. Otherwise the mail transport remains unconfigured and no outbound email is attempted.

The administrator can explicitly select **WordPress mailer** or **SMTP2GO API** in the same screen.

## Existing mailer plugin scenario

When WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP, SMTP Mailer, SendGrid, Mailgun, Amazon SES Mailer or the official SMTP2GO WordPress plugin is active, the Suite calls wp_mail() and relies on the active mailer plugin to deliver the message. It does not read another plugin's private credential storage, copy its API key, replace its server settings or deactivate it. A test-email action in the Control Centre sends one clearly labelled message to the operator-entered test mailbox.

Do not keep multiple competing SMTP plugins active. Automatic mode will refuse to choose between multiple detected mailers until the administrator resolves the conflict.

## Installed versus active SMTP plugins

The Control Centre inventories both installed and active known mailer plugins. An installed but inactive plugin is shown as **installed but inactive**; Automatic mode does not call it because it is not currently intercepting WordPress mail. Activate and configure one provider from WordPress Plugins, then return to the Control Centre and send a test. The Suite never activates a third-party plugin, changes its credentials, or assumes that an inactive plugin can deliver mail.

When more than one supported mailer is active, Automatic fails closed and asks the administrator to leave one primary transport active. This avoids ambiguous `wp_mail()` interception.

## Direct SMTP2GO API scenario

If no mailer plugin is active, enter an SMTP2GO API key under **Control Centre → Integrations** and save. The key is encrypted at rest; its plaintext is never returned to the browser. Use **Test SMTP2GO connection** to verify account API access without sending email.

For direct SMTP2GO delivery, each active sending inbox must be authorised in SMTP2GO. Use **Control Centre → Sender verification** to register the domain or a single From address and refresh the verification state after completing the provider's DNS/email step. Outbound sending remains blocked until the exact sender or its domain is verified.

The API adapter calls SMTP2GO's standard POST /v3/email/send endpoint and checks both HTTP status and the provider's JSON acceptance counts. It sends attachments as base64 file blobs, preserves RFC Message-ID, In-Reply-To and References, and records the provider email ID for later event matching.

A fast-accept response means the provider accepted the message for processing; it is not proof of recipient mailbox delivery. Delivery status is updated later through SMTP2GO webhook events. A provider-accepted send followed by a lost HTTP response can still produce an at-least-once duplicate on retry because provider idempotency is not assumed.

## SMTP2GO delivery webhook

Use **Control Centre → Integrations → SMTP2GO delivery notifications → Register / refresh SMTP2GO webhook**. The Suite generates and stores a unique bearer token, checks for an existing webhook with the same endpoint and updates it rather than creating a duplicate. The provider webhook is configured for processed, delivered, bounce, reject, spam, unsubscribe, open and click events. SMTP2GO's API documents URL, event list, JSON output and bearer authentication fields. https://developers.smtp2go.com/reference/add-webhook https://developers.smtp2go.com/reference/edit-webhook

The public WordPress receiver is POST /wp-json/hccs/v1/webhooks/smtp2go. It validates the bearer token, stores provider events, deduplicates them, correlates events by SMTP2GO email ID or RFC Message-ID, and keeps unmatched events for later reconciliation. When another WordPress SMTP plugin is selected, its existing delivery system remains in charge; a separate SMTP2GO webhook can still be connected for the SMTP2GO account, but it does not automatically correlate messages unless that provider supplies matching identifiers.

## Attachments and scanning

Reply attachments must pass the fail-closed scanner before the outbox worker sends them. Customer attachment bytes remain encrypted at rest. The selected WordPress mailer receives temporary attachment files; direct SMTP2GO receives base64 attachment blobs. Temporary plaintext files created for wp_mail() are removed in a finally block after the send call.

If no scanner returns an explicit clean result, attachments remain blocked. Configure a local ClamAV daemon or a trusted scanner adapter through the hccs_scan_attachment filter before enabling attachment use in production.

## Scheduling and diagnostics

The WordPress outbox worker uses transactional claims and retries transient errors with bounded backoff. Configure reliable server cron for WP-Cron on production hosting. Use **Control Centre → Integrations** for connection and setup actions, then run wp hccs readiness from the WordPress root for a read-only prerequisite check. The readiness command does not send mail or contact providers.
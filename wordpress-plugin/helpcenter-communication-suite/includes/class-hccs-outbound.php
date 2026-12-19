<?php
if (!defined('ABSPATH')) { exit; }

/**
 * WordPress-owned outbound delivery queue. SMTP2GO is only the transport.
 * Configure HCCS_SMTP2GO_API_KEY in wp-config.php; never expose it to browsers.
 */
final class HCCS_Outbound {
    private const CRON_HOOK = 'hccs_process_outbox';
    private const API_URL = 'https://api.smtp2go.com/v3/email/send';
    private const MAX_ATTEMPTS = 8;

    public static function init(): void {
        add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
        add_action(self::CRON_HOOK, array(__CLASS__, 'process_batch'));
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 30, 'hccs_every_minute', self::CRON_HOOK);
        }
    }

    public static function cron_schedules(array $schedules): array {
        $schedules['hccs_every_minute'] = array(
            'interval' => 60,
            'display' => __('Every minute (Communication Suite)', 'helpcenter-communication-suite'),
        );
        return $schedules;
    }

    public static function process_batch(): void {
        for ($i = 0; $i < 10; $i++) {
            $event = self::claim_next();
            if (!$event) {
                break;
            }
            self::deliver($event);
        }
    }

    private static function claim_next(): ?array {
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_outbox';
        $now = current_time('mysql', true);
        $stale = gmdate('Y-m-d H:i:s', time() - 600);

        if ($wpdb->query('START TRANSACTION') === false) {
            return null;
        }
        $event = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE (status='pending' AND available_at <= %s)
                OR (status='processing' AND locked_at IS NOT NULL AND locked_at < %s)
             ORDER BY CASE WHEN status='processing' THEN 0 ELSE 1 END,
                      CASE WHEN attempts >= " . self::MAX_ATTEMPTS . " THEN 0 ELSE 1 END,
                      outbox_id ASC LIMIT 1 FOR UPDATE",
            $now,
            $stale
        ), ARRAY_A);
        if (!$event) {
            $wpdb->query('COMMIT');
            return null;
        }
        $current_attempts = (int) $event['attempts'];
        if ($current_attempts >= self::MAX_ATTEMPTS) {
            // A worker may die after claiming a lease and never execute
            // fail_event(). Exhaust that abandoned delivery on its next stale
            // recovery instead of retrying forever.
            $failed = $wpdb->update($table, array(
                'status' => 'failed',
                'locked_at' => null,
                'lock_token' => '',
            ), array('outbox_id' => (int) $event['outbox_id']), array('%s','%s','%s'), array('%d'));
            if ($failed !== 1) {
                $wpdb->query('ROLLBACK');
                return null;
            }
            $payload = json_decode((string) ($event['payload'] ?? ''), true);
            $message_id = absint($payload['message_id'] ?? $event['aggregate_id']);
            if ($message_id && ($event['event_type'] ?? '') === 'email.send' && ($event['aggregate_type'] ?? '') === 'message') {
                $message_updated = $wpdb->update($wpdb->prefix . 'hccs_messages', array(
                    'delivery_status' => 'failed',
                ), array('message_id' => $message_id, 'delivery_status' => 'queued'), array('%s'), array('%d','%s'));
                if ($message_updated === false) {
                    $wpdb->query('ROLLBACK');
                    return null;
                }
            }
            if ($wpdb->query('COMMIT') === false) {
                $wpdb->query('ROLLBACK');
                return null;
            }
            if ($message_id && ($event['event_type'] ?? '') === 'email.send') {
                HCCS_Inboxes::audit('message.delivery_failed', 'message', $message_id, array(
                    'attempt' => $current_attempts,
                    'reason' => 'The delivery worker lease expired after the maximum number of attempts.',
                    'retry' => false,
                    'reason_code' => 'stale_lease_attempts_exhausted',
                ));
            }
            return null;
        }
        $attempts = $current_attempts + 1;
        try {
            $lock_token = bin2hex(random_bytes(32));
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            return null;
        }
        $updated = $wpdb->update($table, array(
            'status' => 'processing',
            'attempts' => $attempts,
            'locked_at' => $now,
            'lock_token' => $lock_token,
        ), array('outbox_id' => (int) $event['outbox_id']), array('%s','%d','%s','%s'), array('%d'));
        if ($updated !== 1) {
            $wpdb->query('ROLLBACK');
            return null;
        }
        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return null;
        }
        $event['attempts'] = $attempts;
        $event['lock_token'] = $lock_token;
        return $event;
    }

    private static function deliver(array $event): void {
        global $wpdb;
        if (($event['event_type'] ?? '') !== 'email.send' || ($event['aggregate_type'] ?? '') !== 'message') {
            self::fail_event($event, __('Unsupported outbox event type.', 'helpcenter-communication-suite'), true);
            return;
        }
        $payload = json_decode((string) $event['payload'], true);
        $message_id = absint($payload['message_id'] ?? $event['aggregate_id']);
        if (!$message_id) {
            self::fail_event($event, __('Outbox payload has no message ID.', 'helpcenter-communication-suite'), true);
            return;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT m.*, t.thread_id, t.customer_email, i.inbox_id, i.email_address AS inbox_email, i.display_name AS inbox_name,
                    i.sending_enabled, i.status AS inbox_status
             FROM {$wpdb->prefix}hccs_messages m
             INNER JOIN {$wpdb->prefix}hccs_threads t ON t.thread_id=m.thread_id
             INNER JOIN {$wpdb->prefix}hccs_inboxes i ON i.inbox_id=t.inbox_id
             WHERE m.message_id=%d",
            $message_id
        ), ARRAY_A);
        if (!$row || $row['direction'] !== 'outbound' || $row['visibility'] !== 'customer') {
            self::fail_event($event, __('The queued message is missing or is not a customer-facing outbound message.', 'helpcenter-communication-suite'), true);
            return;
        }
        if (empty($row['sending_enabled']) || $row['inbox_status'] !== 'active') {
            self::fail_event($event, __('The sending inbox is disabled or inactive.', 'helpcenter-communication-suite'), true);
            return;
        }
        if (!defined('HCCS_SMTP2GO_API_KEY') || !is_string(HCCS_SMTP2GO_API_KEY) || trim(HCCS_SMTP2GO_API_KEY) === '') {
            self::fail_event($event, __('SMTP2GO is not configured. Define HCCS_SMTP2GO_API_KEY in wp-config.php.', 'helpcenter-communication-suite'), true);
            return;
        }
        if (!is_email($row['inbox_email']) || !is_email($row['recipient_email'])) {
            self::fail_event($event, __('The sender or recipient email address is invalid.', 'helpcenter-communication-suite'), true);
            return;
        }
        if (!HCCS_Sender_Verification::is_verified_sender((string) $row['inbox_email'])) {
            self::fail_event($event, __('The sending address is not verified in SMTP2GO. Verify the exact sender address or its domain, then retry this message.', 'helpcenter-communication-suite'), true);
            HCCS_Inboxes::audit('message.delivery_blocked_unverified_sender', 'message', $message_id, array(
                'inbox_id' => (int) $row['inbox_id'],
                'sender_domain' => strtolower(substr(strrchr((string) $row['inbox_email'], '@') ?: '', 1)),
            ));
            return;
        }

        $subject = sanitize_text_field((string) $row['subject']);
        $body = (string) $row['text_body'];
        $attachment_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT attachment_id,file_name,mime_type,file_size,scan_status
             FROM {$wpdb->prefix}hccs_attachments WHERE message_id=%d ORDER BY attachment_id ASC",
            $message_id
        ), ARRAY_A);
        if ($subject === '' || (trim($body) === '' && !$attachment_rows)) {
            self::fail_event($event, __('The queued email has no subject or message content.', 'helpcenter-communication-suite'), true);
            return;
        }
        foreach ($attachment_rows as $attachment_row) {
            if ($attachment_row['scan_status'] === 'quarantined') {
                self::fail_event($event, __('A reply attachment was quarantined and cannot be sent.', 'helpcenter-communication-suite'), true);
                return;
            }
            if ($attachment_row['scan_status'] !== 'clean') {
                self::defer_for_attachment_scan($event);
                return;
            }
        }
        $smtp_attachments = array();
        $total_attachment_bytes = 0;
        foreach ($attachment_rows as $attachment_row) {
            $attachment_data = HCCS_Attachments::read_for_scanner((int)$attachment_row['attachment_id']);
            if (is_wp_error($attachment_data)) {
                self::fail_event($event, __('A reply attachment could not be read from private storage.', 'helpcenter-communication-suite'), true);
                return;
            }
            $bytes = (string)$attachment_data['data'];
            $total_attachment_bytes += strlen($bytes);
            if ($total_attachment_bytes > 40 * MB_IN_BYTES) {
                self::fail_event($event, __('The combined reply attachments exceed the safe 40 MB limit.', 'helpcenter-communication-suite'), true);
                return;
            }
            $smtp_attachments[] = array(
                'filename' => sanitize_file_name((string)$attachment_data['file_name']),
                'fileblob' => base64_encode($bytes),
                'mimetype' => sanitize_mime_type((string)$attachment_data['mime_type']),
            );
        }

        $domain = substr(strrchr($row['inbox_email'], '@') ?: '@localhost.invalid', 1);
        $rfc_message_id = (string) ($row['provider_message_id'] ?? '');
        if ($rfc_message_id === '') {
            $domain = strtolower((string) preg_replace('/[^a-zA-Z0-9.-]/', '', $domain));
            if ($domain === '') { $domain = 'localhost.invalid'; }
            $rfc_message_id = '<hccs-' . $message_id . '@' . $domain . '>';
        }
        $headers = array(
            array('header' => 'Message-ID', 'value' => $rfc_message_id),
        );
        if (!empty($row['in_reply_to'])) {
            $headers[] = array('header' => 'In-Reply-To', 'value' => self::clean_header((string) $row['in_reply_to']));
        }
        if (!empty($row['references_header'])) {
            $headers[] = array('header' => 'References', 'value' => self::clean_header((string) $row['references_header']));
        }

        // Persist a stable RFC Message-ID before transport so a fast customer
        // reply can be threaded even if it arrives before the API call returns.
        if (empty($row['provider_message_id'])) {
            $saved_id = $wpdb->update($wpdb->prefix . 'hccs_messages', array(
                'provider_message_id' => $rfc_message_id,
            ), array('message_id' => $message_id, 'provider_message_id' => null), array('%s'), array('%d','%s'));
            if ($saved_id === false) {
                self::fail_event($event, __('Could not persist the outbound Message-ID.', 'helpcenter-communication-suite'), false);
                return;
            }
        }

        if (!self::owns_lease($event)) return;

        $sender_name = trim((string) $row['inbox_name']);
        $sender = $sender_name !== '' ? $sender_name . ' <' . $row['inbox_email'] . '>' : $row['inbox_email'];
        $response = wp_remote_post(self::API_URL, array(
            'timeout' => 25,
            'redirection' => 0,
            'headers' => array(
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-Smtp2go-Api-Key' => trim(HCCS_SMTP2GO_API_KEY),
            ),
            'body' => wp_json_encode(array(
                'sender' => $sender,
                'to' => array($row['recipient_email']),
                'subject' => $subject,
                'text_body' => trim($body) !== '' ? $body : __('Please find the attached file.', 'helpcenter-communication-suite'),
                'html_body' => nl2br(esc_html(trim($body) !== '' ? $body : __('Please find the attached file.', 'helpcenter-communication-suite')), false),
                'attachments' => $smtp_attachments,
                'custom_headers' => $headers,
                'fastaccept' => true,
            )),
        ));

        if (is_wp_error($response)) {
            self::fail_event($event, $response->get_error_message(), false);
            return;
        }
        $http_code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        $delivery = is_array($data) ? ($data['data'] ?? array()) : array();
        $failed = !is_array($delivery) || !empty($delivery['failed']) || empty($delivery['succeeded']) || $http_code < 200 || $http_code >= 300;
        if ($failed) {
            $reason = 'SMTP2GO rejected the message (HTTP ' . $http_code . ').';
            if (!empty($delivery['failures']) && is_array($delivery['failures'])) {
                $reason .= ' ' . implode('; ', array_map('sanitize_text_field', $delivery['failures']));
            } elseif (!empty($delivery['error'])) {
                $reason .= ' ' . sanitize_text_field((string) $delivery['error']);
            }
            self::fail_event($event, $reason, $http_code >= 400 && $http_code < 500 && $http_code !== 429);
            return;
        }

        $now = current_time('mysql', true);
        $message_table = $wpdb->prefix . 'hccs_messages';
        // Finalize queue and message state atomically. A stale worker cannot
        // overwrite a newer claim, and a DB failure cannot split their status.
        if ($wpdb->query('START TRANSACTION') === false) return;
        $finalized = $wpdb->update($wpdb->prefix . 'hccs_outbox', array(
            'status' => 'sent',
            'locked_at' => null,
            'lock_token' => '',
        ), array(
            'outbox_id' => (int) $event['outbox_id'],
            'status' => 'processing',
            'lock_token' => (string) ($event['lock_token'] ?? ''),
        ), array('%s','%s','%s'), array('%d','%s','%s'));
        if ($finalized !== 1) {
            $wpdb->query('ROLLBACK');
            return;
        }
        // A webhook can arrive before the send API response. Never overwrite a
        // final provider event with the older "processed" acceptance state.
        $message_updated = $wpdb->update($message_table, array(
            'provider_message_id' => $rfc_message_id,
            'provider_email_id' => sanitize_text_field((string) ($delivery['email_id'] ?? '')),
        ), array('message_id' => $message_id), array('%s','%s'), array('%d'));
        $status_updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$message_table}
             SET delivery_status='sent', provider_delivery_status='processed'
             WHERE message_id=%d AND delivery_status='queued' AND provider_delivery_status='unknown'",
            $message_id
        ));
        if ($message_updated === false || $status_updated === false || $wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return;
        }
        // A webhook may have arrived before SMTP2GO returned its email_id.
        // Reconcile those retained events now that both provider identifiers
        // are persisted on the message.
        HCCS_Delivery_Webhook::reconcile_unmatched(100);
        HCCS_Inboxes::audit('message.delivery_accepted', 'message', $message_id, array(
            'smtp2go_email_id' => sanitize_text_field((string) ($delivery['email_id'] ?? '')),
            'transport' => 'smtp2go',
            'accepted_at' => $now,
        ));
    }

    private static function owns_lease(array $event): bool {
        global $wpdb;
        $token = (string) ($event['lock_token'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return false;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_outbox
             WHERE outbox_id=%d AND status='processing' AND lock_token=%s",
            (int) $event['outbox_id'], $token
        )) === 1;
    }

    private static function defer_for_attachment_scan(array $event): void {
        global $wpdb;
        $available = gmdate('Y-m-d H:i:s', time() + 120);
        $wpdb->update($wpdb->prefix . 'hccs_outbox', array(
            'status' => 'pending',
            'attempts' => max(0, (int)($event['attempts'] ?? 1) - 1),
            'available_at' => $available,
            'locked_at' => null,
            'lock_token' => '',
        ), array('outbox_id' => (int)$event['outbox_id'], 'status' => 'processing', 'lock_token' => (string)($event['lock_token'] ?? '')), array('%s','%d','%s','%s','%s'), array('%d','%s','%s'));
    }

    private static function fail_event(array $event, string $reason, bool $permanent): void {
        global $wpdb;
        $attempts = (int) ($event['attempts'] ?? 1);
        $terminal = $permanent || $attempts >= self::MAX_ATTEMPTS;
        $delay = min(3600, 60 * (2 ** min(6, max(0, $attempts - 1))));
        if ($wpdb->query('START TRANSACTION') === false) return;
        $updated = $wpdb->update($wpdb->prefix . 'hccs_outbox', array(
            'status' => $terminal ? 'failed' : 'pending',
            'available_at' => gmdate('Y-m-d H:i:s', time() + $delay),
            'locked_at' => null,
            'lock_token' => '',
        ), array('outbox_id' => (int) $event['outbox_id'], 'status' => 'processing', 'lock_token' => (string)($event['lock_token'] ?? '')), array('%s','%s','%s','%s'), array('%d','%s','%s'));
        if ($updated !== 1) {
            $wpdb->query('ROLLBACK');
            return;
        }
        $payload = json_decode((string) ($event['payload'] ?? ''), true);
        $message_id = absint($payload['message_id'] ?? $event['aggregate_id']);
        if ($message_id) {
            // A provider webhook can win the race with a slow/failed API
            // response. Only change messages that still have no provider event;
            // never downgrade a state already confirmed by SMTP2GO.
            $message_updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}hccs_messages
                 SET delivery_status=%s
                 WHERE message_id=%d AND delivery_status IN ('queued','sent')
                   AND provider_delivery_status='unknown'",
                $terminal ? 'failed' : 'queued',
                $message_id
            ));
            if ($message_updated === false) {
                $wpdb->query('ROLLBACK');
                return;
            }
        }
        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return;
        }
        if ($message_id) {
            HCCS_Inboxes::audit($terminal ? 'message.delivery_failed' : 'message.delivery_retry', 'message', $message_id, array(
                'attempt' => $attempts,
                'reason' => sanitize_text_field($reason),
                'retry' => !$terminal,
            ));
        }
    }

    private static function clean_header(string $value): string {
        $value = preg_replace('/[\r\n]+/', ' ', $value);
        return trim(substr((string) $value, 0, 900));
    }
}

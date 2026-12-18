<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Authenticated SMTP2GO delivery-event receiver. WordPress owns event history
 * and message state; SMTP2GO is only the outbound transport/event source.
 */
final class HCCS_Delivery_Webhook {
    public static function register_routes(): void {
        register_rest_route('hccs/v1', '/webhooks/smtp2go', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'receive'),
            'permission_callback' => array(__CLASS__, 'authorize'),
        ));
    }

    public static function authorize(WP_REST_Request $request): bool {
        if (!defined('HCCS_SMTP2GO_WEBHOOK_TOKEN') || !is_string(HCCS_SMTP2GO_WEBHOOK_TOKEN)) {
            return false;
        }
        $expected = trim(HCCS_SMTP2GO_WEBHOOK_TOKEN);
        if (strlen($expected) < 32) { return false; }
        $header = trim((string) $request->get_header('authorization'));
        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) { return false; }
        return hash_equals($expected, trim($matches[1]));
    }

    /**
     * Attach previously unmatched provider events once a message's provider
     * identifiers become available. Ambiguous matches are deliberately left
     * unresolved for supervisor review rather than attached to the wrong email.
     */
    public static function reconcile_unmatched(int $limit = 100): array {
        global $wpdb;
        $events = $wpdb->prefix . 'hccs_delivery_events';
        $messages = $wpdb->prefix . 'hccs_messages';
        $limit = max(1, min(500, $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$events}
             WHERE message_id IS NULL
               AND (provider_email_id IS NOT NULL OR provider_message_id IS NOT NULL)
             ORDER BY delivery_event_id ASC LIMIT %d",
            $limit
        ), ARRAY_A);
        $result = array('matched' => 0, 'ambiguous' => 0, 'unmatched' => 0, 'failed' => 0);
        foreach ($rows as $event) {
            $clauses = array();
            $args = array();
            if (!empty($event['provider_email_id'])) {
                $clauses[] = 'provider_email_id=%s';
                $args[] = $event['provider_email_id'];
            }
            if (!empty($event['provider_message_id'])) {
                $clauses[] = 'provider_message_id=%s';
                $args[] = $event['provider_message_id'];
            }
            if (!$clauses) { $result['unmatched']++; continue; }
            $sql = "SELECT message_id FROM {$messages} WHERE (" . implode(' OR ', $clauses) . ')';
            if (!empty($event['recipient_email'])) {
                $sql .= ' AND recipient_email=%s';
                $args[] = $event['recipient_email'];
            }
            $candidates = $wpdb->get_col($wpdb->prepare($sql, $args));
            if (count($candidates) > 1) { $result['ambiguous']++; continue; }
            if (!$candidates) { $result['unmatched']++; continue; }
            $message_id = (int) $candidates[0];
            // Link the event and apply its delivery state atomically. Without
            // this transaction a failed message update would permanently remove
            // the event from the unmatched retry queue.
            if ($wpdb->query('START TRANSACTION') === false) { $result['failed']++; continue; }
            $locked_event = $wpdb->get_var($wpdb->prepare(
                "SELECT delivery_event_id FROM {$events} WHERE delivery_event_id=%d AND message_id IS NULL FOR UPDATE",
                (int) $event['delivery_event_id']
            ));
            if (!$locked_event) {
                $wpdb->query('COMMIT');
                continue;
            }
            $linked = $wpdb->update($events, array('message_id' => $message_id),
                array('delivery_event_id' => (int) $event['delivery_event_id'], 'message_id' => null),
                array('%d'), array('%d','%d'));
            if ($linked !== 1 || !self::apply_event_state($message_id)) {
                $wpdb->query('ROLLBACK');
                $result['failed']++;
                continue;
            }
            if ($wpdb->query('COMMIT') === false) {
                $wpdb->query('ROLLBACK');
                $result['failed']++;
                continue;
            }
            HCCS_Inboxes::audit('message.provider_event_reconciled', 'message', $message_id, array(
                'delivery_event_id' => (int) $event['delivery_event_id'],
                'provider_event_id' => (string) $event['provider_event_id'],
                'event_type' => (string) $event['event_type'],
            ));
            $result['matched']++;
        }
        return $result;
    }

    private static function apply_event_state(int $message_id): bool {
        global $wpdb;
        $messages = $wpdb->prefix . 'hccs_messages';
        $events = $wpdb->prefix . 'hccs_delivery_events';
        $status_map = array(
            'processed' => 'processing',
            'delivered' => 'delivered',
            'bounce' => 'bounced',
            'reject' => 'rejected',
            'spam' => 'spam',
        );
        // Provider webhooks can arrive out of order. Derive state from the
        // newest state-changing provider event, not the last HTTP request.
        // When SMTP2GO omits its event timestamp, received_at is the fallback.
        $latest = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT event_type FROM {$events}
             WHERE message_id=%d AND event_type IN ('processed','delivered','bounce','reject','spam')
             ORDER BY COALESCE(event_time, received_at) DESC, delivery_event_id DESC
             LIMIT 1",
            $message_id
        ));
        if (!isset($status_map[$latest])) { return true; }
        $current = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT delivery_status FROM {$messages} WHERE message_id=%d", $message_id
        ));
        $terminal = array('sent','delivered','bounced','rejected','spam');
        if ($latest === 'processed' && in_array($current, $terminal, true)) { return true; }
        return $wpdb->update($messages, array(
            'delivery_status' => $status_map[$latest],
            'provider_delivery_status' => $latest,
        ), array('message_id' => $message_id), array('%s','%s'), array('%d')) !== false;
    }

    public static function receive(WP_REST_Request $request): WP_REST_Response {
        global $wpdb;
        $payload = $request->get_json_params();
        if (!is_array($payload)) { $payload = $request->get_body_params(); }
        if (!is_array($payload) || !$payload) {
            return new WP_REST_Response(array('error' => 'invalid_payload'), 400);
        }

        $event = sanitize_key((string) ($payload['event'] ?? ''));
        $allowed = array('processed','delivered','bounce','spam','unsubscribe','resubscribe','reject','open','click');
        if (!in_array($event, $allowed, true)) {
            return new WP_REST_Response(array('error' => 'unsupported_event'), 400);
        }
        $provider_event_id = sanitize_text_field((string) ($payload['id'] ?? ''));
        $provider_email_id = sanitize_text_field((string) ($payload['email_id'] ?? ''));
        $provider_message_id = sanitize_text_field((string) ($payload['message-id'] ?? $payload['message_id'] ?? ''));
        $recipient = sanitize_email((string) ($payload['rcpt'] ?? ''));
        $detail = sanitize_textarea_field((string) ($payload['message'] ?? ''));
        $event_time_raw = sanitize_text_field((string) ($payload['time'] ?? ''));
        $event_time = null;
        if ($event_time_raw !== '') {
            $timestamp = strtotime($event_time_raw);
            if ($timestamp !== false) { $event_time = gmdate('Y-m-d H:i:s', $timestamp); }
        }
        if ($provider_event_id === '') {
            $provider_event_id = 'sha256:' . hash('sha256', wp_json_encode($payload));
        }
        $encoded_payload = wp_json_encode($payload);
        if (!is_string($encoded_payload) || strlen($encoded_payload) > 65536) {
            return new WP_REST_Response(array('error' => 'payload_too_large'), 413);
        }

        $messages = $wpdb->prefix . 'hccs_messages';
        $events = $wpdb->prefix . 'hccs_delivery_events';
        $message_id = null;
        if ($provider_email_id !== '' || $provider_message_id !== '') {
            $where = array();
            $args = array();
            if ($provider_email_id !== '') { $where[] = 'provider_email_id=%s'; $args[] = $provider_email_id; }
            if ($provider_message_id !== '') { $where[] = 'provider_message_id=%s'; $args[] = $provider_message_id; }
            $sql = 'SELECT message_id FROM ' . $messages . ' WHERE (' . implode(' OR ', $where) . ')';
            if ($recipient !== '') {
                $sql .= ' AND recipient_email=%s';
                $args[] = $recipient;
            }
            $candidates = $wpdb->get_col($wpdb->prepare($sql, $args));
            // Never guess when a provider identifier maps to multiple rows.
            $message_id = count($candidates) === 1 ? (int) $candidates[0] : null;
        }

        if ($wpdb->query('START TRANSACTION') === false) {
            return new WP_REST_Response(array('error' => 'event_persistence_failed'), 500);
        }
        if ($message_id) {
            $locked_message = $wpdb->get_var($wpdb->prepare(
                "SELECT message_id FROM {$messages} WHERE message_id=%d FOR UPDATE",
                $message_id
            ));
            if (!$locked_message) {
                $wpdb->query('ROLLBACK');
                return new WP_REST_Response(array('error' => 'message_lock_failed'), 500);
            }
        }

        $inserted = $wpdb->insert($events, array(
            'provider_event_id' => $provider_event_id,
            'message_id' => $message_id,
            'provider_email_id' => $provider_email_id !== '' ? $provider_email_id : null,
            'provider_message_id' => $provider_message_id !== '' ? $provider_message_id : null,
            'event_type' => $event,
            'event_time' => $event_time,
            'recipient_email' => $recipient,
            'detail_message' => $detail,
            'payload_json' => $encoded_payload,
            'received_at' => current_time('mysql', true),
        ), array('%s','%d','%s','%s','%s','%s','%s','%s','%s','%s'));
        if ($inserted === false) {
            $wpdb->query('ROLLBACK');
            $duplicate = $wpdb->get_var($wpdb->prepare("SELECT delivery_event_id FROM {$events} WHERE provider_event_id=%s", $provider_event_id));
            if ($duplicate) {
                return new WP_REST_Response(array('accepted' => true, 'duplicate' => true), 200);
            }
            return new WP_REST_Response(array('error' => 'event_persistence_failed'), 500);
        }

        if ($message_id) {
            if ($provider_email_id !== '') {
                $provider_id_updated = $wpdb->update($messages, array('provider_email_id' => $provider_email_id),
                    array('message_id' => $message_id), array('%s'), array('%d'));
                if ($provider_id_updated === false) {
                    $wpdb->query('ROLLBACK');
                    return new WP_REST_Response(array('error' => 'message_update_failed'), 500);
                }
            }
            if (!self::apply_event_state($message_id)) {
                $wpdb->query('ROLLBACK');
                return new WP_REST_Response(array('error' => 'message_state_update_failed'), 500);
            }
        }

        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return new WP_REST_Response(array('error' => 'event_commit_failed'), 500);
        }

        if (!$message_id) {
            // The provider may have sent the webhook before the outbound worker
            // persisted SMTP2GO's email_id. Give the send transaction time to
            // finish, then retry reconciliation once in the background.
            if (!wp_next_scheduled('hccs_reconcile_delivery_events')) {
                wp_schedule_single_event(time() + 60, 'hccs_reconcile_delivery_events');
            }
        }

        if ($message_id) {
            HCCS_Inboxes::audit('message.provider_' . $event, 'message', $message_id, array(
                'provider_event_id' => $provider_event_id,
                'provider_email_id' => $provider_email_id,
                'recipient' => $recipient,
                'event_time' => $event_time,
                'detail' => $detail,
            ));
        }

        return new WP_REST_Response(array('accepted' => true, 'duplicate' => true), 200);
            }
            return new WP_REST_Response(array('error' => 'event_persistence_failed'), 500);
        }

        if (!$message_id) {
            // The provider may have sent the webhook before the outbound worker
            // persisted SMTP2GO's email_id. Give the send transaction time to
            // finish, then retry reconciliation once in the background.
            if (!wp_next_scheduled('hccs_reconcile_delivery_events')) {
                wp_schedule_single_event(time() + 60, 'hccs_reconcile_delivery_events');
            }
        }

        if ($message_id) {
            if ($provider_email_id !== '') {
                $wpdb->update($messages, array('provider_email_id' => $provider_email_id),
                    array('message_id' => $message_id), array('%s'), array('%d'));
            }
            self::apply_event_state($message_id);
            HCCS_Inboxes::audit('message.provider_' . $event, 'message', $message_id, array(
                'provider_event_id' => $provider_event_id,
                'provider_email_id' => $provider_email_id,
                'recipient' => $recipient,
                'event_time' => $event_time,
                'detail' => $detail,
            ));
        }

        return new WP_REST_Response(array(
            'accepted' => true,
            'matched' => (bool) $message_id,
            'message_id' => $message_id,
        ), 200);
    }
}

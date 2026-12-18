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
            $sql = 'SELECT message_id FROM ' . $messages . ' WHERE ' . implode(' OR ', $where) . ' ORDER BY message_id DESC LIMIT 1';
            $message_id = (int) $wpdb->get_var($wpdb->prepare($sql, $args));
            if (!$message_id) { $message_id = null; }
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
            $duplicate = $wpdb->get_var($wpdb->prepare("SELECT delivery_event_id FROM {$events} WHERE provider_event_id=%s", $provider_event_id));
            if ($duplicate) {
                return new WP_REST_Response(array('accepted' => true, 'duplicate' => true), 200);
            }
            return new WP_REST_Response(array('error' => 'event_persistence_failed'), 500);
        }

        if ($message_id) {
            $status_map = array(
                'processed' => 'processing',
                'delivered' => 'delivered',
                'bounce' => 'bounced',
                'reject' => 'rejected',
                'spam' => 'spam',
            );
            $update = array();
            $formats = array();
            if ($provider_email_id !== '') {
                $update['provider_email_id'] = $provider_email_id;
                $formats[] = '%s';
            }
            if (isset($status_map[$event])) {
                $current_status = (string) $wpdb->get_var($wpdb->prepare(
                    "SELECT delivery_status FROM {$messages} WHERE message_id=%d",
                    $message_id
                ));
                $terminal_statuses = array('sent','delivered','bounced','rejected','spam');
                // SMTP2GO may retry webhook delivery; a delayed "processed"
                // event must not roll back a final delivery outcome.
                if ($event !== 'processed' || !in_array($current_status, $terminal_statuses, true)) {
                    $update['delivery_status'] = $status_map[$event];
                    $formats[] = '%s';
                    $update['provider_delivery_status'] = $event;
                    $formats[] = '%s';
                }
            }
            if ($update) {
                $wpdb->update($messages, $update, array('message_id' => $message_id), $formats, array('%d'));
            }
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

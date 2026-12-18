<?php
if (!defined('ABSPATH')) { exit; }

final class HCCS_Inboxes {
    public static function normalize_address(string $address): string {
        return strtolower(trim(sanitize_email($address)));
    }

    public static function is_sender_only(string $address): bool {
        $local = strtolower((string) strtok($address, '@'));
        return str_starts_with($local, 'noreply') || str_starts_with($local, 'no-reply');
    }

    public static function create(array $input) {
        global $wpdb;
        $email = self::normalize_address((string) ($input['email_address'] ?? ''));
        if (!$email || !is_email($email)) {
            return new WP_Error('hccs_invalid_email', __('Enter a valid email address.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $receiving = !empty($input['receiving_enabled']) ? 1 : 0;
        $sending = !empty($input['sending_enabled']) ? 1 : 0;
        if (self::is_sender_only($email)) { $receiving = 0; }
        if (!$receiving && !$sending) {
            return new WP_Error('hccs_no_capability', __('Enable receiving or sending for this address.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $table = $wpdb->prefix . 'hccs_inboxes';
        $now = current_time('mysql', true);
        $result = $wpdb->insert($table, array(
            'email_address' => $email,
            'display_name' => sanitize_text_field((string) ($input['display_name'] ?? '')),
            'receiving_enabled' => $receiving,
            'sending_enabled' => $sending,
            'reply_policy' => ($receiving && $sending) ? 'allowed' : 'blocked',
            'routing_mode' => in_array(($input['routing_mode'] ?? 'team'), array('team','shared_pool','manual'), true) ? $input['routing_mode'] : 'team',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ), array('%s','%s','%d','%d','%s','%s','%s','%s','%s'));
        if (!$result) {
            return new WP_Error('hccs_inbox_create_failed', __('Could not create this inbox. It may already exist.', 'helpcenter-communication-suite'), array('status' => 409));
        }
        $id = (int) $wpdb->insert_id;
        self::audit('inbox.created', 'inbox', $id, array('email_address' => $email, 'receiving_enabled' => $receiving, 'sending_enabled' => $sending));
        return self::get($id);
    }

    public static function get(int $id): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}hccs_inboxes WHERE inbox_id = %d", $id), ARRAY_A);
        return $row ?: null;
    }

    public static function all(): array {
        global $wpdb;
        return $wpdb->get_results("SELECT * FROM {$wpdb->prefix}hccs_inboxes ORDER BY inbox_id DESC LIMIT 500", ARRAY_A) ?: array();
    }

    public static function audit(string $event, string $type, int $id, array $details = array()): void {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'hccs_audit', array(
            'actor_user_id' => get_current_user_id() ?: null,
            'event_type' => strtolower((string) preg_replace('/[^a-zA-Z0-9_.-]/', '', $event)),
            'object_type' => sanitize_key($type),
            'object_id' => $id,
            'details_json' => wp_json_encode($details),
            'created_at' => current_time('mysql', true),
        ));
    }
}

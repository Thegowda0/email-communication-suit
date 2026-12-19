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

        $mode = sanitize_key((string) ($input['routing_mode'] ?? 'team'));
        if (!in_array($mode, array('team', 'pool', 'shared_pool', 'manual'), true)) {
            return new WP_Error('hccs_route_mode', __('Select a valid inbox routing mode.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $team_id = absint($input['team_id'] ?? 0);
        if ($mode === 'team' && (!$team_id || !HCCS_Teams::is_active_team($team_id))) {
            return new WP_Error('hccs_route_team', __('Select an active team for team-specific routing.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $pool_key = sanitize_key((string) ($input['pool_key'] ?? ''));
        if ($mode === 'pool' && !HCCS_Teams::is_active_pool($pool_key)) return new WP_Error('hccs_route_pool', __('Select an active named pool for pool routing.', 'helpcenter-communication-suite'), array('status' => 400));
        if ($mode !== 'team') { $team_id = 0; }
        if ($mode !== 'pool') { $pool_key = ''; }

        $table = $wpdb->prefix . 'hccs_inboxes';
        $routes = $wpdb->prefix . 'hccs_routes';
        $now = current_time('mysql', true);
        $wpdb->query('START TRANSACTION');
        $result = $wpdb->insert($table, array(
            'email_address' => $email,
            'display_name' => sanitize_text_field((string) ($input['display_name'] ?? '')),
            'receiving_enabled' => $receiving,
            'sending_enabled' => $sending,
            'reply_policy' => ($receiving && $sending) ? 'allowed' : 'blocked',
            'routing_mode' => $mode,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ), array('%s','%s','%d','%d','%s','%s','%s','%s','%s'));
        if (!$result) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_inbox_create_failed', __('Could not create this inbox. It may already exist.', 'helpcenter-communication-suite'), array('status' => 409));
        }
        $id = (int) $wpdb->insert_id;
        $route_inserted = $wpdb->insert($routes, array(
            'inbox_id' => $id,
            'route_mode' => $mode,
            'team_id' => $team_id ?: null,
            'pool_key' => $pool_key !== '' ? $pool_key : null,
            'assignment_strategy' => 'round_robin',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ), array('%d','%s','%d','%s','%s','%s','%s','%s'));
        if (!$route_inserted) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_route_save', __('The inbox routing rule could not be saved; no inbox was created.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $wpdb->query('COMMIT');
        self::audit('inbox.created', 'inbox', $id, array(
            'email_address' => $email,
            'receiving_enabled' => $receiving,
            'sending_enabled' => $sending,
            'routing_mode' => $mode,
            'team_id' => $team_id,
            'pool_key' => $pool_key,
        ));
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
        $table = $wpdb->prefix . 'hccs_audit';
        $row = array(
            'actor_user_id' => get_current_user_id() ?: null,
            'event_type' => strtolower((string) preg_replace('/[^a-zA-Z0-9_.-]/', '', $event)),
            'object_type' => sanitize_key($type),
            'object_id' => $id,
            'details_json' => wp_json_encode($details),
            'created_at' => current_time('mysql', true),
        );

        // Serialize writers so concurrent requests cannot fork the hash chain.
        $lock_name = 'hccs_audit_' . substr(md5($wpdb->prefix), 0, 24);
        $locked = (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name)) === 1;
        if (!$locked) {
            // Preserve the event even if the DB advisory lock is unavailable.
            // The integrity verifier will flag this unchained record.
            $wpdb->insert($table, $row);
            return;
        }

        try {
            $previous = (string) $wpdb->get_var("SELECT event_hash FROM {$table} WHERE event_hash IS NOT NULL ORDER BY audit_id DESC LIMIT 1");
            if ($previous === '') $previous = str_repeat('0', 64);
            if ($wpdb->insert($table, $row) === false) return;
            $audit_id = (int) $wpdb->insert_id;
            $payload = array(
                'audit_id' => $audit_id,
                'actor_user_id' => $row['actor_user_id'] === null ? null : (int) $row['actor_user_id'],
                'event_type' => $row['event_type'],
                'object_type' => $row['object_type'],
                'object_id' => (int) $row['object_id'],
                'details_json' => $row['details_json'],
                'created_at' => $row['created_at'],
                'previous_hash' => $previous,
            );
            $canonical = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $secret = function_exists('wp_salt') ? wp_salt('auth') : '';
            if (!is_string($canonical) || $secret === '') return;
            $hash = hash_hmac('sha256', $canonical, $secret);
            $wpdb->update($table, array('previous_hash' => $previous, 'event_hash' => $hash), array('audit_id' => $audit_id), array('%s','%s'), array('%d'));
            update_option('hccs_audit_chain_head', array('audit_id' => $audit_id, 'event_hash' => $hash), false);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
        }
    }
}

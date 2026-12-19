<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Opaque, revocable Communication Suite session primitives.
 *
 * This class deliberately does not set cookies or replace WordPress request
 * identity yet. Portal, REST and attachment integration is performed as one
 * coordinated follow-up so a partially migrated request cannot bypass checks.
 */
final class HCCS_Sessions {
    public const TOKEN_BYTES = 32;
    public const DEFAULT_TTL = 43200;
    public const REMEMBER_TTL = 1209600;


    /**
     * Register lifecycle hooks that invalidate outstanding portal sessions
     * when the underlying WordPress identity is removed or its password changes.
     */
    public static function init(): void {
        add_action('wp_set_password', static function ($password, $user_id): void {
            self::revoke_user((int) $user_id);
        }, 10, 2);

        add_action('password_reset', static function ($user): void {
            if ($user instanceof WP_User) {
                self::revoke_user((int) $user->ID);
            }
        }, 10, 1);

        add_action('profile_update', static function ($user_id, $old_user_data): void {
            $current = get_user_by('id', (int) $user_id);
            if ($current && $old_user_data instanceof WP_User
                && !hash_equals((string) $old_user_data->user_pass, (string) $current->user_pass)) {
                self::revoke_user((int) $user_id);
            }
        }, 10, 2);

        add_action('delete_user', static function ($user_id): void {
            self::revoke_user((int) $user_id);
        }, 10, 1);

        add_action('wpmu_delete_user', static function ($user_id): void {
            self::revoke_user((int) $user_id);
        }, 10, 1);
    }

    /**
     * Create a scoped session and return its one-time bearer token.
     * Only the SHA-256 token digest is persisted.
     *
     * @return array|WP_Error
     */
    public static function create(int $user_id, string $scope, bool $remember = false) {
        if ($user_id < 1 || !in_array($scope, array('admin', 'agent'), true)) {
            return new WP_Error('hccs_session_context', __('Invalid session context.', 'helpcenter-communication-suite'));
        }

        $user = get_user_by('id', $user_id);
        if (!$user || !self::user_can_scope($user, $scope)) {
            return new WP_Error('hccs_session_forbidden', __('This account is not authorized for this session.', 'helpcenter-communication-suite'), array('status' => 403));
        }

        try {
            $token = rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
        } catch (Throwable $error) {
            return new WP_Error('hccs_session_random', __('A secure session could not be created.', 'helpcenter-communication-suite'));
        }

        $now = time();
        $ttl = $remember ? self::REMEMBER_TTL : self::DEFAULT_TTL;
        global $wpdb;
        $inserted = $wpdb->insert(
            $wpdb->prefix . 'hccs_sessions',
            array(
                'user_id' => $user_id,
                'session_token_hash' => hash('sha256', $token),
                'session_scope' => $scope,
                'expires_at' => gmdate('Y-m-d H:i:s', $now + $ttl),
                'created_at' => gmdate('Y-m-d H:i:s', $now),
            ),
            array('%d', '%s', '%s', '%s', '%s')
        );
        if ($inserted !== 1) {
            return new WP_Error('hccs_session_storage', __('The session could not be saved.', 'helpcenter-communication-suite'));
        }

        return array(
            'token' => $token,
            'session_id' => (int) $wpdb->insert_id,
            'user_id' => $user_id,
            'scope' => $scope,
            'expires_at' => gmdate('Y-m-d H:i:s', $now + $ttl),
        );
    }

    /**
     * Resolve and revalidate a bearer token. Expired, revoked, malformed or
     * no-longer-authorized sessions fail closed.
     *
     * @return array|false
     */
    public static function resolve(string $token, string $required_scope) {
        if (!in_array($required_scope, array('admin', 'agent'), true) || !preg_match('/^[A-Za-z0-9_-]{40,64}$/', $token)) {
            return false;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'hccs_sessions';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT session_id,user_id,session_scope,expires_at FROM {$table}
             WHERE session_token_hash=%s AND revoked_at IS NULL AND expires_at>%s LIMIT 1",
            hash('sha256', $token),
            gmdate('Y-m-d H:i:s')
        ), ARRAY_A);
        if (!$row || !hash_equals((string) $row['session_scope'], $required_scope)) {
            return false;
        }

        $user = get_user_by('id', (int) $row['user_id']);
        if (!$user || !self::user_can_scope($user, $required_scope)) {
            self::revoke_id((int) $row['session_id']);
            return false;
        }

        $wpdb->update($table, array('last_seen_at' => gmdate('Y-m-d H:i:s')), array('session_id' => (int) $row['session_id']), array('%s'), array('%d'));
        return array(
            'session_id' => (int) $row['session_id'],
            'user_id' => (int) $row['user_id'],
            'scope' => $required_scope,
            'expires_at' => (string) $row['expires_at'],
        );
    }

    public static function revoke(string $token): bool {
        if (!preg_match('/^[A-Za-z0-9_-]{40,64}$/', $token)) return false;
        global $wpdb;
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}hccs_sessions SET revoked_at=%s WHERE session_token_hash=%s AND revoked_at IS NULL",
            gmdate('Y-m-d H:i:s'),
            hash('sha256', $token)
        ));
        return $updated === 1;
    }

    public static function revoke_user(int $user_id, ?string $scope = null): int {
        if ($user_id < 1 || ($scope !== null && !in_array($scope, array('admin', 'agent'), true))) return 0;
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_sessions';
        $sql = "UPDATE {$table} SET revoked_at=%s WHERE user_id=%d AND revoked_at IS NULL";
        $args = array(gmdate('Y-m-d H:i:s'), $user_id);
        if ($scope !== null) {
            $sql .= " AND session_scope=%s";
            $args[] = $scope;
        }
        return max(0, (int) $wpdb->query($wpdb->prepare($sql, $args)));
    }

    private static function revoke_id(int $session_id): void {
        if ($session_id < 1) return;
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}hccs_sessions SET revoked_at=%s WHERE session_id=%d AND revoked_at IS NULL",
            gmdate('Y-m-d H:i:s'),
            $session_id
        ));
    }

    private static function user_can_scope($user, string $scope): bool {
        return $scope === 'admin'
            ? HCCS_Authorization::can_manage_suite($user)
            : HCCS_Authorization::can_access_agent_workspace($user);
    }
}

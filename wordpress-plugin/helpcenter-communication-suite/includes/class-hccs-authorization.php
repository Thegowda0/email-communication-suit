<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Reuses the existing HelpCenter/HCK identity and permission model.
 * Communication Suite adds conversation-level assignment checks, not new roles.
 */
final class HCCS_Authorization {
    public static function is_agent($user = null): bool {
        $user = $user instanceof WP_User ? $user : wp_get_current_user();
        if (!$user || !$user->exists()) return false;
        return in_array('hc_support_agent', (array) $user->roles, true)
            || user_can($user, 'hc_agent_portal_access')
            || user_can($user, 'hc_manage_ai_escalations');
    }

    public static function is_supervisor($user = null): bool {
        $user = $user instanceof WP_User ? $user : wp_get_current_user();
        if (!$user || !$user->exists()) return false;
        if (user_can($user, 'manage_options')) return true;
        // The legacy HCK helper accepts an explicit WordPress user ID. Passing
        // the checked user's ID avoids relying on whichever user is globally current.
        return function_exists('hck_is_supervisor_user')
            && (bool) hck_is_supervisor_user((int) $user->ID);
    }

    /**
     * Agent workspace access is an explicit agent permission.
     * Administrator/supervisor status alone must never grant access to the
     * agent-facing workspace or its REST endpoints. A person who genuinely
     * performs both jobs must be granted both sets of permissions.
     */
    public static function can_access_agent_workspace($user = null): bool {
        return self::is_agent($user);
    }

    public static function can_manage_suite($user = null): bool {
        return self::is_supervisor($user);
    }

    /**
     * Internal staff conversations are available to agents and supervisors,
     * without granting supervisors access to the customer-email agent desk.
     */
    public static function can_access_internal_messaging($user = null): bool {
        return self::is_agent($user) || self::can_manage_suite($user);
    }

    public static function can_reply_to_conversation(int $thread_id, int $user_id): bool {
        $user = get_user_by('id', $user_id);
        if (!$user || !self::can_access_agent_workspace($user)) return false;
        if (self::is_supervisor($user)) return true;
        if (!user_can($user, 'hck_reply_tickets')) return false;
        global $wpdb;
        $assigned = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT assigned_user_id FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
            $thread_id
        ));
        return $assigned === $user_id;
    }
}

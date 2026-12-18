<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Communication Suite team membership and inbox routing.
 * This never creates or changes WordPress/HCK roles or ticket assignments.
 */
final class HCCS_Teams {
    public static function eligible_agents(): array {
        $users = get_users(array(
            'fields' => 'all',
            'number' => 0,
            'orderby' => 'display_name',
            'order' => 'ASC',
        ));
        $agents = array();
        foreach ($users as $user) {
            if (HCCS_Authorization::is_agent($user)) {
                $agents[] = $user;
            }
        }
        return $agents;
    }

    public static function all(): array {
        global $wpdb;
        $teams = $wpdb->get_results(
            "SELECT t.*, COUNT(tm.user_id) AS member_count,
                SUM(CASE WHEN tm.is_manager=1 THEN 1 ELSE 0 END) AS manager_count
             FROM {$wpdb->prefix}hccs_teams t
             LEFT JOIN {$wpdb->prefix}hccs_team_members tm ON tm.team_id=t.team_id
             GROUP BY t.team_id ORDER BY t.team_name ASC",
            ARRAY_A
        );
        $teams = $teams ?: array();
        foreach ($teams as &$team) {
            $team['members'] = self::members((int) $team['team_id']);
        }
        return $teams ?: array();
    }

    public static function members(int $team_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT tm.*, u.display_name, u.user_email
             FROM {$wpdb->prefix}hccs_team_members tm
             INNER JOIN {$wpdb->users} u ON u.ID=tm.user_id
             WHERE tm.team_id=%d ORDER BY tm.is_manager DESC, u.display_name ASC",
            $team_id
        ), ARRAY_A) ?: array();
    }

    public static function create(array $input) {
        global $wpdb;
        $name = sanitize_text_field((string) ($input['team_name'] ?? ''));
        if ($name === '' || (function_exists('mb_strlen') ? mb_strlen($name) : strlen($name)) > 100) {
            return new WP_Error('hccs_team_name', __('Enter a team name of up to 100 characters.', 'helpcenter-communication-suite'));
        }
        $slug = sanitize_title($name);
        if ($slug === '') {
            return new WP_Error('hccs_team_slug', __('This team name cannot be used.', 'helpcenter-communication-suite'));
        }
        $now = current_time('mysql', true);
        $ok = $wpdb->insert($wpdb->prefix . 'hccs_teams', array(
            'team_name' => $name,
            'team_slug' => $slug,
            'status' => 'active',
            'created_by' => get_current_user_id(),
            'created_at' => $now,
            'updated_at' => $now,
        ), array('%s','%s','%s','%d','%s','%s'));
        if (!$ok) {
            return new WP_Error('hccs_team_exists', __('Could not create the team. A team with a similar name may already exist.', 'helpcenter-communication-suite'));
        }
        $id = (int) $wpdb->insert_id;
        HCCS_Inboxes::audit('team.created', 'team', $id, array('team_name' => $name));
        return $id;
    }

    public static function save_member(int $team_id, int $user_id, bool $manager, bool $eligible = true) {
        global $wpdb;
        if (!self::team_exists($team_id)) {
            return new WP_Error('hccs_team_missing', __('The selected team does not exist.', 'helpcenter-communication-suite'));
        }
        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::is_agent($user)) {
            return new WP_Error('hccs_agent_invalid', __('Select an existing HelpCenter support agent.', 'helpcenter-communication-suite'));
        }
        $now = current_time('mysql', true);
        $ok = $wpdb->replace($wpdb->prefix . 'hccs_team_members', array(
            'team_id' => $team_id,
            'user_id' => $user_id,
            'is_manager' => $manager ? 1 : 0,
            'is_eligible' => $eligible ? 1 : 0,
            'max_open_threads' => 0,
            'created_at' => $now,
        ), array('%d','%d','%d','%d','%d','%s'));
        if (!$ok) {
            return new WP_Error('hccs_member_save', __('Could not save this team membership.', 'helpcenter-communication-suite'));
        }
        HCCS_Inboxes::audit('team.member_saved', 'team', $team_id, array('user_id' => $user_id, 'is_manager' => $manager, 'is_eligible' => $eligible));
        return true;
    }

    public static function remove_member(int $team_id, int $user_id): bool {
        global $wpdb;
        $deleted = $wpdb->delete($wpdb->prefix . 'hccs_team_members', array('team_id' => $team_id, 'user_id' => $user_id), array('%d','%d'));
        if ($deleted) {
            HCCS_Inboxes::audit('team.member_removed', 'team', $team_id, array('user_id' => $user_id));
        }
        return (bool) $deleted;
    }

    public static function save_inbox_route(int $inbox_id, string $mode, int $team_id = 0) {
        global $wpdb;
        $inbox = HCCS_Inboxes::get($inbox_id);
        if (!$inbox) {
            return new WP_Error('hccs_inbox_missing', __('The selected inbox does not exist.', 'helpcenter-communication-suite'));
        }
        if (!in_array($mode, array('team', 'shared_pool', 'manual'), true)) {
            return new WP_Error('hccs_route_mode', __('Select a valid routing mode.', 'helpcenter-communication-suite'));
        }
        if ($mode === 'team') {
            if (!$team_id || !self::team_exists($team_id)) {
                return new WP_Error('hccs_route_team', __('Select a valid team for team-specific routing.', 'helpcenter-communication-suite'));
            }
        } else {
            $team_id = 0;
        }

        $table = $wpdb->prefix . 'hccs_routes';
        $now = current_time('mysql', true);
        $wpdb->query('START TRANSACTION');
        $deleted = $wpdb->delete($table, array('inbox_id' => $inbox_id, 'status' => 'active'), array('%d','%s'));
        $inserted = $wpdb->insert($table, array(
            'inbox_id' => $inbox_id,
            'route_mode' => $mode,
            'team_id' => $team_id ?: null,
            'pool_key' => null,
            'assignment_strategy' => 'round_robin',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ), array('%d','%s','%d','%s','%s','%s','%s','%s'));
        $inbox_updated = $inserted ? $wpdb->update(
            $wpdb->prefix . 'hccs_inboxes',
            array('routing_mode' => $mode, 'updated_at' => $now),
            array('inbox_id' => $inbox_id),
            array('%s','%s'),
            array('%d')
        ) : false;
        if (!$inserted || $inbox_updated === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_route_save', __('Could not save the inbox routing rule.', 'helpcenter-communication-suite'));
        }
        $wpdb->query('COMMIT');
        HCCS_Inboxes::audit('inbox.route_saved', 'inbox', $inbox_id, array('route_mode' => $mode, 'team_id' => $team_id));
        return true;
    }

    public static function routes(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT r.*, i.email_address, t.team_name
             FROM {$wpdb->prefix}hccs_routes r
             INNER JOIN {$wpdb->prefix}hccs_inboxes i ON i.inbox_id=r.inbox_id
             LEFT JOIN {$wpdb->prefix}hccs_teams t ON t.team_id=r.team_id
             WHERE r.status='active' ORDER BY i.email_address ASC",
            ARRAY_A
        ) ?: array();
    }

    public static function route_for_inbox(int $inbox_id): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hccs_routes WHERE inbox_id=%d AND status='active' ORDER BY route_id DESC LIMIT 1",
            $inbox_id
        ), ARRAY_A);
        return $row ?: null;
    }

    private static function team_exists(int $team_id): bool {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_teams WHERE team_id=%d AND status='active'",
            $team_id
        )) > 0;
    }
}

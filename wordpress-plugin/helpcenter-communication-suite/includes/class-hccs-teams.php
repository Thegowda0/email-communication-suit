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

    /**
     * Rename or deactivate a team without deleting its membership or route references.
     * Inactive teams stay visible to supervisors but are excluded from auto-assignment.
     */
    public static function update_team(int $team_id, string $name, string $status = 'active') {
        global $wpdb;
        $name = sanitize_text_field($name);
        $status = sanitize_key($status);
        if ($team_id < 1 || $name === '' || (function_exists('mb_strlen') ? mb_strlen($name) : strlen($name)) > 100) {
            return new WP_Error('hccs_team_update_invalid', __('Enter a valid team name of up to 100 characters.', 'helpcenter-communication-suite'));
        }
        if (!in_array($status, array('active', 'inactive'), true)) {
            return new WP_Error('hccs_team_status', __('Choose Active or Inactive for the team.', 'helpcenter-communication-suite'));
        }
        $table = $wpdb->prefix . 'hccs_teams';
        $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE team_id=%d", $team_id));
        if (!$exists) return new WP_Error('hccs_team_missing', __('The selected team does not exist.', 'helpcenter-communication-suite'));
        $slug = sanitize_title($name);
        if ($slug === '') return new WP_Error('hccs_team_slug', __('This team name cannot be used.', 'helpcenter-communication-suite'));
        $duplicate = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE team_slug=%s AND team_id<>%d", $slug, $team_id));
        if ($duplicate) return new WP_Error('hccs_team_exists', __('Another team already uses this name. Choose a different team name.', 'helpcenter-communication-suite'));

        $previous = $wpdb->get_row($wpdb->prepare("SELECT team_name,status FROM {$table} WHERE team_id=%d", $team_id), ARRAY_A);
        $updated = $wpdb->update(
            $table,
            array('team_name' => $name, 'team_slug' => $slug, 'status' => $status, 'updated_at' => current_time('mysql', true)),
            array('team_id' => $team_id),
            array('%s', '%s', '%s', '%s'),
            array('%d')
        );
        if ($updated === false) return new WP_Error('hccs_team_update_failed', __('Could not update this team.', 'helpcenter-communication-suite'));
        HCCS_Inboxes::audit('team.updated', 'team', $team_id, array(
            'previous_name' => (string) ($previous['team_name'] ?? ''),
            'team_name' => $name,
            'previous_status' => (string) ($previous['status'] ?? ''),
            'status' => $status,
        ));
        return true;
    }

    public static function save_member(int $team_id, int $user_id, bool $manager, bool $eligible = true, int $max_open_threads = 0) {
        global $wpdb;
        if (!self::team_record_exists($team_id)) {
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
            'max_open_threads' => max(0, min(10000, $max_open_threads)),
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

    public static function create_pool(array $input) {
        global $wpdb;
        $name = sanitize_text_field((string) ($input['pool_name'] ?? $input['name'] ?? ''));
        if ($name === '' || (function_exists('mb_strlen') ? mb_strlen($name) : strlen($name)) > 100) return new WP_Error('hccs_pool_name', __('Enter a pool name of up to 100 characters.', 'helpcenter-communication-suite'));
        $key = sanitize_key((string) ($input['pool_key'] ?? ''));
        if ($key === '') $key = sanitize_title($name);
        $key = substr($key, 0, 90);
        if ($key === '') return new WP_Error('hccs_pool_key', __('This pool name cannot be used.', 'helpcenter-communication-suite'));
        $now = current_time('mysql', true);
        $ok = $wpdb->insert($wpdb->prefix . 'hccs_pools', array('pool_key'=>$key,'pool_name'=>$name,'status'=>'active','created_by'=>get_current_user_id(),'created_at'=>$now,'updated_at'=>$now), array('%s','%s','%s','%d','%s','%s'));
        if (!$ok) return new WP_Error('hccs_pool_exists', __('Could not create the pool. Its key may already exist.', 'helpcenter-communication-suite'));
        $id = (int) $wpdb->insert_id;
        HCCS_Inboxes::audit('pool.created', 'pool', $id, array('pool_key'=>$key,'pool_name'=>$name));
        return $id;
    }

    /**
     * Change a pool's display name or status while preserving its stable key.
     * Inbox routes continue to point to the same key when a pool is renamed.
     */
    public static function update_pool(string $pool_key, string $name, string $status = 'active') {
        global $wpdb;
        $pool_key = sanitize_key($pool_key);
        $name = sanitize_text_field($name);
        $status = sanitize_key($status);
        if ($pool_key === '' || $name === '' || (function_exists('mb_strlen') ? mb_strlen($name) : strlen($name)) > 100) {
            return new WP_Error('hccs_pool_update_invalid', __('Enter a valid pool name of up to 100 characters.', 'helpcenter-communication-suite'));
        }
        if (!in_array($status, array('active', 'inactive'), true)) {
            return new WP_Error('hccs_pool_status', __('Choose Active or Inactive for the pool.', 'helpcenter-communication-suite'));
        }
        $table = $wpdb->prefix . 'hccs_pools';
        $previous = $wpdb->get_row($wpdb->prepare("SELECT pool_id,pool_name,status FROM {$table} WHERE pool_key=%s LIMIT 1", $pool_key), ARRAY_A);
        if (!$previous) return new WP_Error('hccs_pool_missing', __('The selected pool does not exist.', 'helpcenter-communication-suite'));
        $updated = $wpdb->update(
            $table,
            array('pool_name' => $name, 'status' => $status, 'updated_at' => current_time('mysql', true)),
            array('pool_id' => (int) $previous['pool_id']),
            array('%s', '%s', '%s'),
            array('%d')
        );
        if ($updated === false) return new WP_Error('hccs_pool_update_failed', __('Could not update this pool.', 'helpcenter-communication-suite'));
        HCCS_Inboxes::audit('pool.updated', 'pool', (int) $previous['pool_id'], array(
            'pool_key' => $pool_key,
            'previous_name' => (string) $previous['pool_name'],
            'pool_name' => $name,
            'previous_status' => (string) $previous['status'],
            'status' => $status,
        ));
        return true;
    }

    public static function all_pools(): array {
        global $wpdb;
        $pools = $wpdb->get_results("SELECT p.*,COUNT(pm.user_id) AS member_count FROM {$wpdb->prefix}hccs_pools p LEFT JOIN {$wpdb->prefix}hccs_pool_members pm ON pm.pool_id=p.pool_id GROUP BY p.pool_id ORDER BY p.pool_name ASC", ARRAY_A) ?: array();
        foreach ($pools as &$pool) {
            $pool['members'] = $wpdb->get_results($wpdb->prepare(
                "SELECT pm.user_id,pm.is_eligible,u.display_name,u.user_email
                 FROM {$wpdb->prefix}hccs_pool_members pm
                 INNER JOIN {$wpdb->users} u ON u.ID=pm.user_id
                 WHERE pm.pool_id=%d ORDER BY u.display_name ASC",
                (int) $pool['pool_id']
            ), ARRAY_A) ?: array();
        }
        unset($pool);
        return $pools;
    }

    public static function save_pool_member(string $pool_key, int $user_id, bool $eligible = true) {
        global $wpdb;
        $pool_key = sanitize_key($pool_key);
        $pool = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}hccs_pools WHERE pool_key=%s LIMIT 1", $pool_key), ARRAY_A);
        if (!$pool) return new WP_Error('hccs_pool_missing', __('Select an existing pool.', 'helpcenter-communication-suite'));
        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::is_agent($user)) return new WP_Error('hccs_agent_invalid', __('Select an existing HelpCenter support agent.', 'helpcenter-communication-suite'));
        $ok = $wpdb->replace($wpdb->prefix . 'hccs_pool_members', array('pool_id'=>(int)$pool['pool_id'],'user_id'=>$user_id,'is_eligible'=>$eligible?1:0,'created_at'=>current_time('mysql',true)), array('%d','%d','%d','%s'));
        if (!$ok) return new WP_Error('hccs_pool_member_save', __('Could not save this pool membership.', 'helpcenter-communication-suite'));
        HCCS_Inboxes::audit('pool.member_saved', 'pool', (int)$pool['pool_id'], array('user_id'=>$user_id,'is_eligible'=>$eligible));
        return true;
    }

    public static function remove_pool_member(string $pool_key, int $user_id): bool {
        global $wpdb;
        $pool = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}hccs_pools WHERE pool_key=%s LIMIT 1", sanitize_key($pool_key)), ARRAY_A);
        if (!$pool) return false;
        $deleted = $wpdb->delete($wpdb->prefix . 'hccs_pool_members', array('pool_id'=>(int)$pool['pool_id'],'user_id'=>$user_id), array('%d','%d'));
        if ($deleted) HCCS_Inboxes::audit('pool.member_removed', 'pool', (int)$pool['pool_id'], array('user_id'=>$user_id));
        return (bool)$deleted;
    }

    public static function is_active_pool(string $pool_key): bool { return self::get_active_pool($pool_key) !== null; }

    private static function get_active_pool(string $pool_key): ?array {
        global $wpdb;
        $key = sanitize_key($pool_key);
        if ($key === '') return null;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}hccs_pools WHERE pool_key=%s AND status='active' LIMIT 1", $key), ARRAY_A);
        return $row ?: null;
    }

    public static function save_inbox_route(int $inbox_id, string $mode, int $team_id = 0, string $pool_key = '') {
        global $wpdb;
        $inbox = HCCS_Inboxes::get($inbox_id);
        if (!$inbox) {
            return new WP_Error('hccs_inbox_missing', __('The selected inbox does not exist.', 'helpcenter-communication-suite'));
        }
        if (!in_array($mode, array('team', 'pool', 'shared_pool', 'manual'), true)) {
            return new WP_Error('hccs_route_mode', __('Select a valid routing mode.', 'helpcenter-communication-suite'));
        }
        if ($mode === 'team') {
            if (!$team_id || !self::team_exists($team_id)) {
                return new WP_Error('hccs_route_team', __('Select a valid team for team-specific routing.', 'helpcenter-communication-suite'));
            }
        } else {
            $team_id = 0;
        }
        if ($mode === 'pool' && !self::is_active_pool($pool_key)) return new WP_Error('hccs_route_pool', __('Select an active named pool for pool routing.', 'helpcenter-communication-suite'));
        if ($mode !== 'pool') $pool_key = '';

        $table = $wpdb->prefix . 'hccs_routes';
        $now = current_time('mysql', true);
        $wpdb->query('START TRANSACTION');
        $deleted = $wpdb->delete($table, array('inbox_id' => $inbox_id, 'status' => 'active'), array('%d','%s'));
        $inserted = $wpdb->insert($table, array(
            'inbox_id' => $inbox_id,
            'route_mode' => $mode,
            'team_id' => $team_id ?: null,
            'pool_key' => $pool_key !== '' ? $pool_key : null,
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
        HCCS_Inboxes::audit('inbox.route_saved', 'inbox', $inbox_id, array('route_mode' => $mode, 'team_id' => $team_id, 'pool_key' => $pool_key));
        return true;
    }

    public static function routes(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT r.*, i.email_address, t.team_name, p.pool_name
             FROM {$wpdb->prefix}hccs_routes r
             INNER JOIN {$wpdb->prefix}hccs_inboxes i ON i.inbox_id=r.inbox_id
             LEFT JOIN {$wpdb->prefix}hccs_teams t ON t.team_id=r.team_id
             LEFT JOIN {$wpdb->prefix}hccs_pools p ON p.pool_key=r.pool_key
             WHERE r.status='active' ORDER BY i.email_address ASC",
            ARRAY_A
        ) ?: array();
    }


    /** Check whether an agent may compose from a configured shared inbox. */
    public static function can_use_inbox(int $user_id, int $inbox_id): bool {
        $user=get_user_by('id',$user_id);
        if(!$user || !HCCS_Authorization::can_access_agent_workspace($user)) return false;
        if(!HCCS_Authorization::is_supervisor($user) && !user_can($user,'hck_reply_tickets')) return false;
        $inbox=HCCS_Inboxes::get($inbox_id);
        if(!$inbox || empty($inbox['sending_enabled']) || (string)$inbox['status']!=='active') return false;
        if(HCCS_Authorization::is_supervisor($user)) return true;
        $route=self::route_for_inbox($inbox_id); if(!$route) return false;
        global $wpdb;
        $teams=$wpdb->prefix.'hccs_teams'; $members=$wpdb->prefix.'hccs_team_members';
        $pools=$wpdb->prefix.'hccs_pools'; $pool_members=$wpdb->prefix.'hccs_pool_members';
        $mode=(string)($route['route_mode']??'');
        if($mode==='team') return (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$members} tm INNER JOIN {$teams} t ON t.team_id=tm.team_id AND t.status='active' WHERE tm.team_id=%d AND tm.user_id=%d",
            (int)($route['team_id']??0),$user_id
        ))>0;
        if($mode==='pool') return (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$pool_members} pm INNER JOIN {$pools} p ON p.pool_id=pm.pool_id AND p.status='active' WHERE p.pool_key=%s AND pm.user_id=%d",
            (string)($route['pool_key']??''),$user_id
        ))>0;
        if($mode==='shared_pool') return (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$members} tm INNER JOIN {$teams} t ON t.team_id=tm.team_id AND t.status='active' WHERE tm.user_id=%d",
            $user_id
        ))>0;
        return false;
    }

    /** Return active sending inboxes the signed-in agent may use. */
    public static function sending_inboxes_for_agent(int $user_id): array {
        $rows=array();
        foreach(HCCS_Inboxes::all() as $inbox) {
            $id=(int)($inbox['inbox_id']??0);
            if($id>0 && self::can_use_inbox($user_id,$id)) $rows[]=$inbox;
        }
        return $rows;
    }

    public static function route_for_inbox(int $inbox_id): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hccs_routes WHERE inbox_id=%d AND status='active' ORDER BY route_id DESC LIMIT 1",
            $inbox_id
        ), ARRAY_A);
        return $row ?: null;
    }

    /**
     * Set an agent's Communication Suite availability and global open-thread cap.
     * This does not alter HelpCenter/HCK availability or permissions.
     */
    public static function set_agent_presence(int $user_id, string $status, int $max_open_threads = 10) {
        global $wpdb;
        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::is_agent($user)) {
            return new WP_Error('hccs_agent_invalid', __('Select an existing HelpCenter support agent.', 'helpcenter-communication-suite'));
        }
        if (!in_array($status, array('available', 'away', 'unavailable'), true)) {
            return new WP_Error('hccs_presence_status', __('Select a valid email availability status.', 'helpcenter-communication-suite'));
        }
        $max_open_threads = max(1, min(500, $max_open_threads));
        $table = $wpdb->prefix . 'hccs_agent_presence';
        $now = current_time('mysql', true);
        $sql = $wpdb->prepare(
            "INSERT INTO {$table} (user_id, availability_status, max_open_threads, updated_at)
             VALUES (%d, %s, %d, %s)
             ON DUPLICATE KEY UPDATE availability_status=VALUES(availability_status),
                 max_open_threads=VALUES(max_open_threads), updated_at=VALUES(updated_at)",
            $user_id, $status, $max_open_threads, $now
        );
        if ($wpdb->query($sql) === false) {
            return new WP_Error('hccs_presence_save', __('Could not save agent availability.', 'helpcenter-communication-suite'));
        }
        HCCS_Inboxes::audit('agent.presence_updated', 'agent', $user_id, array('availability_status' => $status, 'max_open_threads' => $max_open_threads));
        return true;
    }

    /**
     * Update online activity without changing the agent's chosen availability.
     * Heartbeats are intentionally separate from the email assignment status.
     */
    public static function touch_agent_presence(int $user_id): bool {
        global $wpdb;
        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::is_agent($user)) return false;
        $table = $wpdb->prefix . 'hccs_agent_presence';
        $now = current_time('mysql', true);
        $updated = $wpdb->update($table, array('last_seen_at'=>$now), array('user_id'=>$user_id), array('%s'), array('%d'));
        if ($updated === false) return false;
        if ($updated === 0) {
            $inserted = $wpdb->insert($table, array(
                'user_id'=>$user_id,
                'availability_status'=>'unavailable',
                'max_open_threads'=>10,
                'last_seen_at'=>$now,
                'updated_at'=>$now,
            ), array('%d','%s','%d','%s','%s'));
            if (!$inserted) {
                // Another request may have inserted the row concurrently.
                $wpdb->update($table, array('last_seen_at'=>$now), array('user_id'=>$user_id), array('%s'), array('%d'));
            }
        }
        return true;
    }

    public static function get_agent_presence(int $user_id): array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT availability_status, max_open_threads, last_seen_at FROM {$wpdb->prefix}hccs_agent_presence WHERE user_id=%d",
            $user_id
        ), ARRAY_A);
        return $row ?: array('availability_status' => 'unavailable', 'max_open_threads' => 10, 'last_seen_at' => null);
    }

    public static function agent_presence(): array {
        global $wpdb;
        $agents = self::eligible_agents();
        $table = $wpdb->prefix . 'hccs_agent_presence';
        $rows = $wpdb->get_results("SELECT * FROM {$table}", ARRAY_A) ?: array();
        $by_user = array();
        foreach ($rows as $row) $by_user[(int) $row['user_id']] = $row;
        $result = array();
        foreach ($agents as $agent) {
            $presence = $by_user[(int) $agent->ID] ?? array(
                'availability_status' => 'unavailable',
                'max_open_threads' => 10,
            );
            $result[] = array(
                'user_id' => (int) $agent->ID,
                'display_name' => $agent->display_name,
                'user_email' => $agent->user_email,
                'availability_status' => $presence['availability_status'],
                'max_open_threads' => (int) $presence['max_open_threads'],
                'last_seen_at' => $presence['last_seen_at'] ?? null,
                'online' => !empty($presence['last_seen_at']) && strtotime($presence['last_seen_at'] . ' UTC') >= time() - 90,
            );
        }
        return $result;
    }

    /**
     * Assign a newly persisted email thread according to its inbox route.
     * Call this only after the thread row has been committed.
     */
    public static function assign_thread(int $thread_id) {
        global $wpdb;
        $threads = $wpdb->prefix . 'hccs_threads';
        $routes = $wpdb->prefix . 'hccs_routes';
        $presence = $wpdb->prefix . 'hccs_agent_presence';
        $members = $wpdb->prefix . 'hccs_team_members';
        $team_table = $wpdb->prefix . 'hccs_teams';
        $now = current_time('mysql', true);

        $wpdb->query('START TRANSACTION');
        $thread = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$threads} WHERE thread_id=%d FOR UPDATE",
            $thread_id
        ), ARRAY_A);
        if (!$thread) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_thread_missing', __('The email conversation could not be found.', 'helpcenter-communication-suite'));
        }
        if (!empty($thread['assigned_user_id'])) {
            $wpdb->query('COMMIT');
            return array('assigned' => false, 'reason' => 'already_assigned');
        }
        if (in_array($thread['status'], array('closed', 'archived'), true)) {
            $wpdb->query('COMMIT');
            return array('assigned' => false, 'reason' => 'not_open');
        }
        if (!empty($thread['assignment_locked'])) {
            $wpdb->query('COMMIT');
            return array('assigned' => false, 'reason' => 'manual_override');
        }

        $route = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$routes} WHERE inbox_id=%d AND status='active' ORDER BY route_id DESC LIMIT 1 FOR UPDATE",
            (int) $thread['inbox_id']
        ), ARRAY_A);
        if (!$route) {
            $wpdb->query('COMMIT');
            return array('assigned' => false, 'reason' => 'no_route');
        }
        $mode = (string) $route['route_mode'];
        if ($mode === 'manual') {
            $wpdb->query('COMMIT');
            return array('assigned' => false, 'reason' => 'manual');
        }
        if (!in_array($mode, array('team', 'pool', 'shared_pool'), true)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_route_invalid', __('The inbox has an invalid routing mode.', 'helpcenter-communication-suite'));
        }

        if ($mode === 'team') {
            $team_id = (int) $route['team_id'];
            if (!$team_id) {
                $wpdb->query('COMMIT');
                return array('assigned' => false, 'reason' => 'team_not_configured');
            }
            if (!self::team_exists($team_id)) {
                $wpdb->query('COMMIT');
                return array('assigned' => false, 'reason' => 'team_inactive');
            }
            $candidate_sql = $wpdb->prepare(
                "SELECT tm.user_id, tm.team_id, tm.max_open_threads AS team_limit,
                        ap.max_open_threads AS global_limit, ap.last_assigned_at,
                        (SELECT COUNT(*) FROM {$threads} active_t
                         WHERE active_t.assigned_user_id=tm.user_id
                           AND active_t.status NOT IN ('closed','archived')) AS open_count
                 FROM {$members} tm
                 INNER JOIN {$presence} ap ON ap.user_id=tm.user_id
                 WHERE tm.team_id=%d AND tm.is_eligible=1
                   AND ap.availability_status='available'
",
                $team_id
            );
        } elseif ($mode === 'pool') {
            $pool = self::get_active_pool((string) ($route['pool_key'] ?? ''));
            if (!$pool) {
                $wpdb->query('COMMIT');
                return array('assigned' => false, 'reason' => 'pool_not_configured');
            }
            $pool_members = $wpdb->prefix . 'hccs_pool_members';
            $candidate_sql = $wpdb->prepare(
                "SELECT pm.user_id, NULL AS team_id, 0 AS team_limit,
                        ap.max_open_threads AS global_limit, ap.last_assigned_at,
                        (SELECT COUNT(*) FROM {$threads} active_t WHERE active_t.assigned_user_id=pm.user_id AND active_t.status NOT IN ('closed','archived')) AS open_count
                 FROM {$pool_members} pm INNER JOIN {$presence} ap ON ap.user_id=pm.user_id
                 WHERE pm.pool_id=%d AND pm.is_eligible=1 AND ap.availability_status='available'",
                (int) $pool['pool_id']
            );
        } else {
            $candidate_sql = "SELECT tm.user_id, MIN(tm.team_id) AS team_id,
                        MAX(NULLIF(tm.max_open_threads,0)) AS team_limit,
                        ap.max_open_threads AS global_limit, ap.last_assigned_at,
                        (SELECT COUNT(*) FROM {$threads} active_t
                         WHERE active_t.assigned_user_id=tm.user_id
                           AND active_t.status NOT IN ('closed','archived')) AS open_count
                 FROM {$members} tm
                 INNER JOIN {$team_table} active_team ON active_team.team_id=tm.team_id AND active_team.status='active'
                 INNER JOIN {$presence} ap ON ap.user_id=tm.user_id
                 WHERE tm.is_eligible=1 AND ap.availability_status='available'
                 GROUP BY tm.user_id, ap.max_open_threads, ap.last_assigned_at
";
        }
        $candidates = $wpdb->get_results($candidate_sql, ARRAY_A) ?: array();
        $eligible = array();
        usort($candidates, static function (array $a, array $b): int { return (int) $a['user_id'] <=> (int) $b['user_id']; });
        foreach ($candidates as $candidate) {
            // Lock the agent's global presence row so concurrent inboxes cannot
            // both consume the same remaining capacity.
            $locked_presence = $wpdb->get_row($wpdb->prepare(
                "SELECT availability_status, max_open_threads, last_assigned_at
                 FROM {$presence} WHERE user_id=%d FOR UPDATE",
                (int) $candidate['user_id']
            ), ARRAY_A);
            if (!$locked_presence || $locked_presence['availability_status'] !== 'available') continue;
            $open_count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$threads}
                 WHERE assigned_user_id=%d AND status NOT IN ('closed','archived')",
                (int) $candidate['user_id']
            ));
            $limit = !empty($candidate['team_limit']) ? (int) $candidate['team_limit'] : (int) $locked_presence['max_open_threads'];
            if ($limit > 0 && $open_count < $limit) {
                $candidate['open_count'] = $open_count;
                $candidate['last_assigned_at'] = $locked_presence['last_assigned_at'];
                $candidate['effective_limit'] = $limit;
                $eligible[] = $candidate;
            }
        }
        if (!$eligible) {
            $wpdb->query('COMMIT');
            return array('assigned' => false, 'reason' => 'no_available_capacity');
        }

        usort($eligible, static function (array $a, array $b): int {
            $loadA = (int) $a['open_count'] / max(1, (int) $a['effective_limit']);
            $loadB = (int) $b['open_count'] / max(1, (int) $b['effective_limit']);
            if ($loadA !== $loadB) return $loadA <=> $loadB;
            $lastA = $a['last_assigned_at'] ?: '0000-00-00 00:00:00';
            $lastB = $b['last_assigned_at'] ?: '0000-00-00 00:00:00';
            if ($lastA !== $lastB) return strcmp($lastA, $lastB);
            return (int) $a['user_id'] <=> (int) $b['user_id'];
        });
        $chosen = $eligible[0];
        $updated = $wpdb->update(
            $threads,
            array('assigned_user_id' => (int) $chosen['user_id'], 'assigned_team_id' => $mode === 'team' ? (int) $chosen['team_id'] : null, 'updated_at' => $now),
            array('thread_id' => $thread_id, 'assigned_user_id' => null),
            array('%d','%d','%s'),
            array('%d','%d')
        );
        if ($updated !== 1) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_assignment_race', __('The conversation assignment changed. Retry assignment.', 'helpcenter-communication-suite'));
        }
        $presence_updated = $wpdb->update(
            $presence,
            array('last_assigned_at' => $now, 'updated_at' => $now),
            array('user_id' => (int) $chosen['user_id']),
            array('%s','%s'),
            array('%d')
        );
        if ($presence_updated === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_assignment_save', __('The assignment could not be completed.', 'helpcenter-communication-suite'));
        }
        $wpdb->query('COMMIT');
        HCCS_Thread_Notifications::assignment_changed($thread_id, 0, (int) $chosen['user_id'], get_current_user_id());
        HCCS_Inboxes::audit('thread.auto_assigned', 'thread', $thread_id, array('user_id' => (int) $chosen['user_id'], 'team_id' => $mode === 'team' ? (int) $chosen['team_id'] : 0, 'route_mode' => $mode));
        return array('assigned' => true, 'user_id' => (int) $chosen['user_id'], 'team_id' => $mode === 'team' ? (int) $chosen['team_id'] : 0);
    }

    /**
     * Retry assignment for a bounded batch of open, unassigned routed conversations.
     * This recovers from temporary agent unavailability or transient assignment errors
     * without requiring another customer email to arrive.
     */
    public static function retry_unassigned_threads(int $limit = 50): array {
        global $wpdb;
        $limit = max(1, min(200, $limit));
        $threads = $wpdb->prefix . 'hccs_threads';
        $routes = $wpdb->prefix . 'hccs_routes';
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT t.thread_id
             FROM {$threads} t
             INNER JOIN {$routes} r ON r.inbox_id=t.inbox_id AND r.status='active'
             WHERE t.assigned_user_id IS NULL
               AND t.assignment_locked=0
               AND t.status NOT IN ('closed','archived')
               AND r.route_mode IN ('team','pool','shared_pool')
             ORDER BY t.last_message_at ASC, t.thread_id ASC
             LIMIT %d",
            $limit
        )) ?: array();

        $result = array('examined' => count($ids), 'assigned' => 0, 'unassigned' => 0, 'failed' => 0);
        foreach ($ids as $thread_id) {
            $assignment = self::assign_thread((int) $thread_id);
            if (is_wp_error($assignment)) {
                $result['failed']++;
            } elseif (!empty($assignment['assigned'])) {
                $result['assigned']++;
            } else {
                $result['unassigned']++;
            }
        }
        return $result;
    }

    public static function is_active_team(int $team_id): bool {
        return $team_id > 0 && self::team_exists($team_id);
    }

    private static function team_record_exists(int $team_id): bool {
        global $wpdb;
        return $team_id > 0 && (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_teams WHERE team_id=%d",
            $team_id
        )) > 0;
    }

    private static function team_exists(int $team_id): bool {
        global $wpdb;
        return $team_id > 0 && (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_teams WHERE team_id=%d AND status='active'",
            $team_id
        )) > 0;
    }
}

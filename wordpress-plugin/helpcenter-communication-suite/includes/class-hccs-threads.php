<?php
if (!defined('ABSPATH')) { exit; }

/**
 * WordPress-native conversation access and reply persistence.
 * Provider transport is deliberately outside this class.
 */
final class HCCS_Threads {
    /**
     * Administrative queue for customer email conversations.
     * Supervisors can review unassigned, active, closed, or all threads;
     * regular agent access remains restricted to for_agent().
     */
    /**
     * Normalize the shared search controls and return only SQL fragments backed
     * by a fixed whitelist. All user-provided values remain prepared parameters.
     */
    private static function thread_list_filters(array $filters): array {
        $clauses = array();
        $params = array();
        $query_value = $filters['q'] ?? '';
        $query = is_scalar($query_value) ? sanitize_text_field((string) $query_value) : '';
        $query = function_exists('mb_substr') ? mb_substr($query, 0, 120) : substr($query, 0, 120);
        if ($query !== '') {
            $like = '%' . $GLOBALS['wpdb']->esc_like($query) . '%';
            $clauses[] = '(t.customer_name LIKE %s OR t.customer_email LIKE %s OR t.subject LIKE %s)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $priority_value = $filters['priority'] ?? 'all';
        $priority = is_scalar($priority_value) ? sanitize_key((string) $priority_value) : 'all';
        if (in_array($priority, array('low', 'normal', 'high', 'urgent'), true)) {
            $clauses[] = 't.priority=%s';
            $params[] = $priority;
        }

        $inbox_value = $filters['inbox_id'] ?? 0;
        $inbox_id = is_scalar($inbox_value) ? absint($inbox_value) : 0;
        if ($inbox_id > 0) {
            $clauses[] = 't.inbox_id=%d';
            $params[] = $inbox_id;
        }

        if (isset($filters['assigned_user_id']) && is_scalar($filters['assigned_user_id']) && (int) $filters['assigned_user_id'] >= 0) {
            $assigned_user_id = (int) $filters['assigned_user_id'];
            if ($assigned_user_id === 0) {
                $clauses[] = 't.assigned_user_id IS NULL';
            } else {
                $clauses[] = 't.assigned_user_id=%d';
                $params[] = $assigned_user_id;
            }
        }

        foreach (array('date_from', 'date_to') as $date_key) {
            $date_value = $filters[$date_key] ?? '';
            $date = is_scalar($date_value) ? (string) $date_value : '';
            if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $date)) {
                continue;
            }
            $parts = array_map('intval', explode('-', $date));
            if (count($parts) !== 3 || !checkdate($parts[1], $parts[2], $parts[0])) {
                continue;
            }
            if ($date_key === 'date_from') {
                $clauses[] = 't.last_message_at >= %s';
                $params[] = $date . ' 00:00:00';
            } else {
                $next_day = (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
                $clauses[] = 't.last_message_at < %s';
                $params[] = $next_day;
            }
        }

        $sort_value = $filters['sort'] ?? 'recent';
        $sort = is_scalar($sort_value) ? sanitize_key((string) $sort_value) : 'recent';
        $orders = array(
            'recent' => 't.last_message_at DESC, t.thread_id DESC',
            'oldest' => 't.last_message_at ASC, t.thread_id ASC',
            'priority' => "FIELD(t.priority,'urgent','high','normal','low') ASC, t.last_message_at DESC, t.thread_id DESC",
            'customer' => "LOWER(COALESCE(NULLIF(t.customer_name,''),t.customer_email)) ASC, t.thread_id DESC",
        );
        if (!isset($orders[$sort])) $sort = 'recent';

        return array('clauses' => $clauses, 'params' => $params, 'sort' => $sort, 'order_sql' => $orders[$sort]);
    }

    public static function for_admin(string $view = 'unassigned', array $filters = array()): array {
        return self::for_admin_page($view, $filters, 1, 200)['items'];
    }

    public static function for_admin_page(string $view = 'unassigned', array $filters = array(), int $page = 1, int $per_page = 25): array {
        global $wpdb;
        $threads = $wpdb->prefix . 'hccs_threads';
        $inboxes = $wpdb->prefix . 'hccs_inboxes';
        $users = $wpdb->users;

        $view = in_array($view, array('unassigned', 'open', 'closed', 'all'), true) ? $view : 'unassigned';
        if ($view === 'unassigned') {
            $where = array("t.assigned_user_id IS NULL AND t.status NOT IN ('closed','archived')");
        } elseif ($view === 'open') {
            $where = array("t.status NOT IN ('closed','archived')");
        } elseif ($view === 'closed') {
            $where = array("t.status='closed'");
        } else {
            $where = array('1=1');
        }
        $list_filters = self::thread_list_filters($filters);
        $where = array_merge($where, $list_filters['clauses']);
        $where_sql = implode(' AND ', $where);
        $joins = " FROM {$threads} t INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id ";
        $count_sql = "SELECT COUNT(*)" . $joins . "WHERE {$where_sql}";
        if (!empty($list_filters['params'])) $count_sql = $wpdb->prepare($count_sql, ...$list_filters['params']);
        $total = (int) $wpdb->get_var($count_sql);
        $page = max(1, $page);
        $per_page = in_array($per_page, array(10, 25, 50, 200), true) ? $per_page : 25;
        $total_pages = (int) ceil($total / $per_page);
        if ($total_pages > 0) $page = min($page, $total_pages);
        else $page = 1;
        $offset = ($page - 1) * $per_page;

        $sql = "SELECT t.*, i.email_address AS inbox_email,
                       u.display_name AS assigned_agent_name,
                       u.user_email AS assigned_agent_email
                {$joins}
                LEFT JOIN {$users} u ON u.ID=t.assigned_user_id
                WHERE {$where_sql}
                ORDER BY {$list_filters['order_sql']}
                LIMIT %d OFFSET %d";
        $params = array_merge($list_filters['params'], array($per_page, $offset));
        $sql = $wpdb->prepare($sql, ...$params);
        return array(
            'items' => $wpdb->get_results($sql, ARRAY_A) ?: array(),
            'page' => $page,
            'per_page' => $per_page,
            'total' => $total,
            'total_pages' => $total_pages,
        );
    }

    /**
     * Supervisor-controlled assignment and reassignment.
     * The thread row is locked so a concurrent change cannot silently
     * overwrite a newer assignment. Passing 0 returns the thread to queue.
     */
    public static function assign_to_agent(int $thread_id, int $assigned_user_id) {
        global $wpdb;
        if (!HCCS_Authorization::can_manage_suite()) {
            return new WP_Error('hccs_assignment_forbidden', __('Only Communication Suite supervisors can change conversation assignments.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        if ($thread_id < 1 || $assigned_user_id < 0) {
            return new WP_Error('hccs_assignment_invalid', __('Select a valid conversation and agent.', 'helpcenter-communication-suite'), array('status' => 400));
        }

        if ($assigned_user_id > 0) {
            $agent = get_user_by('id', $assigned_user_id);
            if (!$agent || !HCCS_Authorization::can_access_agent_workspace($agent)) {
                return new WP_Error('hccs_assignment_agent_invalid', __('Select an existing HelpCenter support agent.', 'helpcenter-communication-suite'), array('status' => 400));
            }
        }

        $table = $wpdb->prefix . 'hccs_threads';
        $now = current_time('mysql', true);
        $wpdb->query('START TRANSACTION');
        $thread = $wpdb->get_row($wpdb->prepare(
            "SELECT thread_id, assigned_user_id, assigned_team_id, assignment_locked, status
             FROM {$table} WHERE thread_id=%d FOR UPDATE",
            $thread_id
        ), ARRAY_A);

        if (!$thread) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_thread_missing', __('The email conversation could not be found.', 'helpcenter-communication-suite'), array('status' => 404));
        }
        if (in_array((string) $thread['status'], array('closed', 'archived'), true)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_thread_not_assignable', __('Closed or archived conversations cannot be assigned. Reopen the conversation first.', 'helpcenter-communication-suite'), array('status' => 409));
        }

        $previous_user_id = (int) ($thread['assigned_user_id'] ?? 0);
        $was_locked = !empty($thread['assignment_locked']);
        if ($previous_user_id === $assigned_user_id && $was_locked) {
            $wpdb->query('COMMIT');
            return array(
                'changed' => false,
                'thread_id' => $thread_id,
                'previous_user_id' => $previous_user_id,
                'assigned_user_id' => $assigned_user_id,
                'assignment_locked' => true,
            );
        }

        $updated = $wpdb->update(
            $table,
            array(
                'assigned_user_id' => $assigned_user_id > 0 ? $assigned_user_id : null,
                'assignment_locked' => 1,
                'updated_at' => $now,
            ),
            array('thread_id' => $thread_id),
            array('%d', '%d', '%s'),
            array('%d')
        );
        if ($updated === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_assignment_save', __('The conversation assignment could not be saved. Refresh and try again.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $persisted = $wpdb->get_row($wpdb->prepare(
            "SELECT assigned_user_id, assignment_locked FROM {$table} WHERE thread_id=%d",
            $thread_id
        ), ARRAY_A);
        $persisted_user_id = (int) ($persisted['assigned_user_id'] ?? 0);
        if (!$persisted || $persisted_user_id !== $assigned_user_id || empty($persisted['assignment_locked'])) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_assignment_save', __('The conversation assignment could not be verified after saving. Refresh and try again.', 'helpcenter-communication-suite'), array('status' => 500));
        }

        $wpdb->query('COMMIT');
        HCCS_Thread_Notifications::assignment_changed($thread_id, $previous_user_id, $assigned_user_id, get_current_user_id());
        HCCS_Inboxes::audit(
            $assigned_user_id > 0 ? 'thread.manually_assigned' : 'thread.unassigned',
            'thread',
            $thread_id,
            array(
                'previous_user_id' => $previous_user_id ?: null,
                'assigned_user_id' => $assigned_user_id ?: null,
                'actor_user_id' => get_current_user_id(),
            )
        );

        return array(
            'changed' => true,
            'thread_id' => $thread_id,
            'previous_user_id' => $previous_user_id,
            'assigned_user_id' => $assigned_user_id,
            'assignment_locked' => true,
        );
    }

    /**
     * Atomically apply one supervisor-selected assignment to a set of active
     * conversations. Every row is locked and validated before any update.
     */
    public static function bulk_assign_to_agent(array $thread_ids, int $assigned_user_id) {
        global $wpdb;
        if (!HCCS_Authorization::can_manage_suite()) {
            return new WP_Error('hccs_bulk_assignment_forbidden', __('Only Communication Suite supervisors can change conversation assignments.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $thread_ids = array_values(array_unique(array_filter(array_map('absint', $thread_ids))));
        sort($thread_ids, SORT_NUMERIC);
        if (!$thread_ids || count($thread_ids) > 50 || $assigned_user_id < 0) {
            return new WP_Error('hccs_bulk_assignment_invalid', __('Select between 1 and 50 conversations and a valid agent.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        if ($assigned_user_id > 0) {
            $agent = get_user_by('id', $assigned_user_id);
            if (!$agent || !HCCS_Authorization::can_access_agent_workspace($agent)) {
                return new WP_Error('hccs_assignment_agent_invalid', __('Select an existing HelpCenter support agent.', 'helpcenter-communication-suite'), array('status' => 400));
            }
        }

        $table = $wpdb->prefix . 'hccs_threads';
        $placeholders = implode(',', array_fill(0, count($thread_ids), '%d'));
        $select = "SELECT thread_id,assigned_user_id,assignment_locked,status FROM {$table}
                   WHERE thread_id IN ({$placeholders}) ORDER BY thread_id ASC FOR UPDATE";
        $select = call_user_func_array(array($wpdb, 'prepare'), array_merge(array($select), $thread_ids));
        $wpdb->query('START TRANSACTION');
        $rows = $wpdb->get_results($select, ARRAY_A) ?: array();
        if (count($rows) !== count($thread_ids)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_bulk_threads_missing', __('One or more selected conversations no longer exist. Refresh the queue and try again.', 'helpcenter-communication-suite'), array('status' => 404));
        }
        foreach ($rows as $row) {
            if (in_array((string) $row['status'], array('closed', 'archived'), true)) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('hccs_bulk_thread_not_assignable', __('Bulk assignment was cancelled because at least one selected conversation is closed or archived.', 'helpcenter-communication-suite'), array('status' => 409));
            }
        }

        $changes = array();
        foreach ($rows as $row) {
            $thread_id = (int) $row['thread_id'];
            $previous_user_id = (int) ($row['assigned_user_id'] ?? 0);
            $was_locked = !empty($row['assignment_locked']);
            if ($previous_user_id === $assigned_user_id && $was_locked) continue;

            $updated = $wpdb->update(
                $table,
                array('assigned_user_id' => $assigned_user_id > 0 ? $assigned_user_id : null, 'assignment_locked' => 1, 'updated_at' => current_time('mysql', true)),
                array('thread_id' => $thread_id),
                array('%d', '%d', '%s'),
                array('%d')
            );
            if ($updated === false) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('hccs_bulk_assignment_save', __('Bulk assignment could not be saved. No selected conversation was changed.', 'helpcenter-communication-suite'), array('status' => 500));
            }
            $persisted = $wpdb->get_row($wpdb->prepare(
                "SELECT assigned_user_id,assignment_locked FROM {$table} WHERE thread_id=%d",
                $thread_id
            ), ARRAY_A);
            if (!$persisted || (int) ($persisted['assigned_user_id'] ?? 0) !== $assigned_user_id || empty($persisted['assignment_locked'])) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('hccs_bulk_assignment_verify', __('Bulk assignment could not be verified. No selected conversation was changed.', 'helpcenter-communication-suite'), array('status' => 500));
            }
            $changes[] = array('thread_id' => $thread_id, 'previous_user_id' => $previous_user_id, 'assigned_user_id' => $assigned_user_id);
        }

        $wpdb->query('COMMIT');
        foreach ($changes as $change) {
            if ($change['previous_user_id'] !== $change['assigned_user_id']) {
                HCCS_Thread_Notifications::assignment_changed(
                    $change['thread_id'],
                    $change['previous_user_id'],
                    $change['assigned_user_id'],
                    get_current_user_id()
                );
            }
            HCCS_Inboxes::audit(
                $change['assigned_user_id'] > 0 ? 'thread.bulk_assigned' : 'thread.bulk_unassigned',
                'thread',
                $change['thread_id'],
                array(
                    'previous_user_id' => $change['previous_user_id'] ?: null,
                    'assigned_user_id' => $change['assigned_user_id'] ?: null,
                    'actor_user_id' => get_current_user_id(),
                    'bulk' => true,
                )
            );
        }
        return array(
            'changed_count' => count($changes),
            'thread_ids' => $thread_ids,
            'assigned_user_id' => $assigned_user_id,
        );
    }

    /**
     * Close a conversation from the assigned agent workspace.
     * The ownership check is repeated under a row lock to prevent stale pages
     * from closing a thread after it has been reassigned.
     */
    public static function close_for_agent(int $thread_id, int $user_id) {
        global $wpdb;
        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::can_access_agent_workspace($user)) {
            return new WP_Error('hccs_close_forbidden', __('Your account cannot close email conversations.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $is_supervisor = HCCS_Authorization::is_supervisor($user);
        if (!$is_supervisor && !user_can($user, 'hck_reply_tickets')) {
            return new WP_Error('hccs_close_forbidden', __('Your HCK account does not have permission to manage email conversations.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        if ($thread_id < 1) {
            return new WP_Error('hccs_thread_missing', __('The email conversation could not be found.', 'helpcenter-communication-suite'), array('status' => 404));
        }

        $table = $wpdb->prefix . 'hccs_threads';
        $wpdb->query('START TRANSACTION');
        $thread = $wpdb->get_row($wpdb->prepare(
            "SELECT thread_id, assigned_user_id, status FROM {$table} WHERE thread_id=%d FOR UPDATE",
            $thread_id
        ), ARRAY_A);
        if (!$thread) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_thread_missing', __('The email conversation could not be found.', 'helpcenter-communication-suite'), array('status' => 404));
        }
        if (!$is_supervisor && (int) $thread['assigned_user_id'] !== $user_id) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_close_forbidden', __('You can close only conversations assigned to your account.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        if ((string) $thread['status'] === 'archived') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_thread_archived', __('Archived conversations cannot be closed from the agent workspace.', 'helpcenter-communication-suite'), array('status' => 409));
        }
        if ((string) $thread['status'] === 'closed') {
            $wpdb->query('COMMIT');
            return array('changed' => false, 'thread_id' => $thread_id, 'status' => 'closed');
        }

        $updated = $wpdb->update(
            $table,
            array('status' => 'closed', 'updated_at' => current_time('mysql', true)),
            array('thread_id' => $thread_id),
            array('%s', '%s'),
            array('%d')
        );
        if ($updated !== 1) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_thread_close_failed', __('The conversation could not be closed. Refresh and try again.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $wpdb->query('COMMIT');
        HCCS_Thread_Notifications::notify_assignee($thread_id, 'closed', $user_id);
        HCCS_Inboxes::audit('thread.closed', 'thread', $thread_id, array('actor_user_id' => $user_id));
        return array('changed' => true, 'thread_id' => $thread_id, 'status' => 'closed');
    }

    /**
     * Reopen a closed conversation from the supervisor control centre.
     * Archived records remain immutable through this workflow.
     */
    public static function reopen_for_admin(int $thread_id) {
        global $wpdb;
        if (!HCCS_Authorization::can_manage_suite()) {
            return new WP_Error('hccs_reopen_forbidden', __('Only Communication Suite supervisors can reopen conversations.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        if ($thread_id < 1) {
            return new WP_Error('hccs_thread_missing', __('The email conversation could not be found.', 'helpcenter-communication-suite'), array('status' => 404));
        }

        $table = $wpdb->prefix . 'hccs_threads';
        $wpdb->query('START TRANSACTION');
        $thread = $wpdb->get_row($wpdb->prepare(
            "SELECT thread_id, status FROM {$table} WHERE thread_id=%d FOR UPDATE",
            $thread_id
        ), ARRAY_A);
        if (!$thread) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_thread_missing', __('The email conversation could not be found.', 'helpcenter-communication-suite'), array('status' => 404));
        }
        if ((string) $thread['status'] !== 'closed') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_thread_not_reopenable', __('Only closed conversations can be reopened. Archived conversations remain read-only.', 'helpcenter-communication-suite'), array('status' => 409));
        }

        $updated = $wpdb->update(
            $table,
            array('status' => 'open', 'updated_at' => current_time('mysql', true)),
            array('thread_id' => $thread_id),
            array('%s', '%s'),
            array('%d')
        );
        if ($updated !== 1) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_thread_reopen_failed', __('The conversation could not be reopened. Refresh and try again.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $wpdb->query('COMMIT');
        HCCS_Thread_Notifications::notify_assignee($thread_id, 'reopened', get_current_user_id());
        HCCS_Inboxes::audit('thread.reopened', 'thread', $thread_id, array('actor_user_id' => get_current_user_id()));
        return array('changed' => true, 'thread_id' => $thread_id, 'status' => 'open');
    }

    /** Supervisor-only, customer-visible thread history for the admin control centre. */
    public static function get_for_admin(int $thread_id) {
        global $wpdb;
        if(!HCCS_Authorization::can_manage_suite())return new WP_Error('hccs_thread_admin_forbidden',__('Only Communication Suite supervisors can view the admin conversation history.','helpcenter-communication-suite'),array('status'=>403));
        if($thread_id<1)return new WP_Error('hccs_thread_missing',__('The email conversation could not be found.','helpcenter-communication-suite'),array('status'=>404));
        $p=$wpdb->prefix.'hccs_';
        $thread=$wpdb->get_row($wpdb->prepare(
            "SELECT t.*,i.email_address AS inbox_email,i.sending_enabled,i.reply_policy,
                    assigned.display_name AS assigned_agent_name,assigned.user_email AS assigned_agent_email
             FROM {$p}threads t INNER JOIN {$p}inboxes i ON i.inbox_id=t.inbox_id
             LEFT JOIN {$wpdb->users} assigned ON assigned.ID=t.assigned_user_id WHERE t.thread_id=%d",
            $thread_id
        ),ARRAY_A);
        if(!$thread)return new WP_Error('hccs_thread_missing',__('The email conversation could not be found.','helpcenter-communication-suite'),array('status'=>404));
        $messages=$wpdb->get_results($wpdb->prepare(
            "SELECT m.message_id,m.sender_email,m.recipient_email,m.subject,m.text_body,m.html_body,m.direction,m.visibility,
                    m.delivery_status,m.provider_delivery_status,m.created_at,m.actor_user_id,u.display_name AS actor_name
             FROM {$p}messages m LEFT JOIN {$wpdb->users} u ON u.ID=m.actor_user_id
             WHERE m.thread_id=%d AND m.visibility='customer' ORDER BY m.created_at ASC,m.message_id ASC LIMIT 1000",
            $thread_id
        ),ARRAY_A)?:array();
        foreach($messages as &$message)$message['attachments']=$wpdb->get_results($wpdb->prepare(
            "SELECT attachment_id,file_name,mime_type,file_size,scan_status FROM {$p}attachments WHERE message_id=%d ORDER BY attachment_id ASC",
            (int)$message['message_id']
        ),ARRAY_A)?:array();
        unset($message);
        return array('thread'=>$thread,'messages'=>$messages);
    }

    public static function for_agent(int $user_id, string $view = 'assigned', array $filters = array()): array {
        return self::for_agent_page($user_id, $view, $filters, 1, 200)['items'];
    }

    public static function for_agent_page(int $user_id, string $view = 'assigned', array $filters = array(), int $page = 1, int $per_page = 25): array {
        global $wpdb;
        $threads = $wpdb->prefix . 'hccs_threads';
        $inboxes = $wpdb->prefix . 'hccs_inboxes';
        $notifications = $wpdb->prefix . 'hccs_thread_notifications';
        $user = get_user_by('id', $user_id);
        $is_supervisor = $user && HCCS_Authorization::is_supervisor($user);
        if (!$user || !HCCS_Authorization::can_access_agent_workspace($user)) {
            return array('items' => array(), 'page' => 1, 'per_page' => 25, 'total' => 0, 'total_pages' => 0);
        }
        $view = in_array($view, array('closed', 'sent'), true) ? $view : 'assigned';
        $where = array();
        $where_params = array();
        if ($view === 'sent') {
            $where[] = "EXISTS (SELECT 1 FROM {$wpdb->prefix}hccs_messages sent_m WHERE sent_m.thread_id=t.thread_id AND sent_m.actor_user_id=%d AND sent_m.direction='outbound' AND sent_m.visibility='customer')";
            $where_params[] = $user_id;
        } elseif ($is_supervisor) {
            $where[] = $view === 'closed' ? "t.status='closed'" : "t.status NOT IN ('closed','archived')";
        } elseif ($view === 'closed') {
            $where[] = 't.assigned_user_id=%d';
            $where_params[] = $user_id;
            $where[] = "t.status='closed'";
        } else {
            $where[] = 't.assigned_user_id=%d';
            $where_params[] = $user_id;
            $where[] = "t.status NOT IN ('closed','archived')";
        }

        $list_filters = self::thread_list_filters($filters);
        $where = array_merge($where, $list_filters['clauses']);
        $where_params = array_merge($where_params, $list_filters['params']);
        $where_sql = implode(' AND ', $where);
        $joins = " FROM {$threads} t INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id ";
        $count_sql = "SELECT COUNT(*)" . $joins . "WHERE {$where_sql}";
        if ($where_params) $count_sql = $wpdb->prepare($count_sql, ...$where_params);
        $total = (int) $wpdb->get_var($count_sql);

        $page = max(1, $page);
        $per_page = in_array($per_page, array(10, 25, 50, 200), true) ? $per_page : 25;
        $total_pages = (int) ceil($total / $per_page);
        if ($total_pages > 0) $page = min($page, $total_pages);
        else $page = 1;
        $offset = ($page - 1) * $per_page;

        $unread = "(SELECT COUNT(*) FROM {$notifications} n WHERE n.thread_id=t.thread_id AND n.user_id=%d AND n.is_read=0) AS unread_count";
        $sql = "SELECT t.*,i.email_address AS inbox_email,{$unread}
                {$joins}
                WHERE {$where_sql}
                ORDER BY {$list_filters['order_sql']}
                LIMIT %d OFFSET %d";
        $params = array_merge(array($user_id), $where_params, array($per_page, $offset));
        $sql = $wpdb->prepare($sql, ...$params);
        return array(
            'items' => $wpdb->get_results($sql, ARRAY_A) ?: array(),
            'page' => $page,
            'per_page' => $per_page,
            'total' => $total,
            'total_pages' => $total_pages,
        );
    }

    /** Return saved filter views belonging only to the signed-in user and context. */
    public static function saved_thread_views(int $user_id, string $context): array {
        if ($user_id < 1 || $user_id !== get_current_user_id() || !in_array($context, array('agent', 'admin'), true)) return array();
        $user = get_user_by('id', $user_id);
        if ($context === 'admin' && !HCCS_Authorization::can_manage_suite()) return array();
        if ($context === 'agent' && (!$user || !HCCS_Authorization::can_access_agent_workspace($user))) return array();
        $stored = get_user_meta($user_id, 'hccs_thread_saved_views_' . $context, true);
        if (!is_array($stored)) return array();
        $views = array();
        foreach ($stored as $id => $row) {
            if (!is_array($row)) continue;
            $name_value = $row['name'] ?? '';
            $name = is_scalar($name_value) ? sanitize_text_field((string) $name_value) : '';
            if ($name === '') continue;
            $filters = self::sanitize_saved_thread_view_filters((array) ($row['filters'] ?? array()));
            $views[] = array('id' => sanitize_key((string) $id), 'name' => $name, 'filters' => $filters);
        }
        return array_slice($views, 0, 10);
    }

    private static function sanitize_saved_thread_view_filters(array $filters): array {
        $source = $filters;
        $priority_value = $source['priority'] ?? 'all';
        $priority = is_scalar($priority_value) ? sanitize_key((string) $priority_value) : 'all';
        if (!in_array($priority, array('all', 'low', 'normal', 'high', 'urgent'), true)) $priority = 'all';
        $sort_value = $source['sort'] ?? 'recent';
        $sort = is_scalar($sort_value) ? sanitize_key((string) $sort_value) : 'recent';
        if (!in_array($sort, array('recent', 'oldest', 'priority', 'customer'), true)) $sort = 'recent';
        $result = array(
            'q' => is_scalar($source['q'] ?? '') ? substr(sanitize_text_field((string) ($source['q'] ?? '')), 0, 120) : '',
            'priority' => $priority,
            'sort' => $sort,
            'date_from' => '',
            'date_to' => '',
        );
        foreach (array('date_from', 'date_to') as $key) {
            $date_value = $source[$key] ?? '';
            $date = is_scalar($date_value) ? (string) $date_value : '';
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $parts = array_map('intval', explode('-', $date));
                if (count($parts) === 3 && checkdate($parts[1], $parts[2], $parts[0])) $result[$key] = $date;
            }
        }
        return $result;
    }

    public static function save_thread_view(int $user_id, string $context, string $name, array $filters) {
        if ($user_id < 1 || $user_id !== get_current_user_id() || !in_array($context, array('agent', 'admin'), true)) {
            return new WP_Error('hccs_saved_view_forbidden', __('You cannot save a conversation view for another account.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $user = get_user_by('id', $user_id);
        if ($context === 'admin' && !HCCS_Authorization::can_manage_suite()) {
            return new WP_Error('hccs_saved_view_forbidden', __('Only supervisors can save control-centre views.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        if ($context === 'agent' && (!$user || !HCCS_Authorization::can_access_agent_workspace($user))) {
            return new WP_Error('hccs_saved_view_forbidden', __('Your account cannot save agent inbox views.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $name = trim(sanitize_text_field($name));
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 48) : substr($name, 0, 48);
        if ($name === '') return new WP_Error('hccs_saved_view_name', __('Enter a name for this saved view.', 'helpcenter-communication-suite'), array('status' => 400));
        $id = sanitize_key(substr(sanitize_title($name), 0, 48));
        if ($id === '') return new WP_Error('hccs_saved_view_name', __('Enter a valid name for this saved view.', 'helpcenter-communication-suite'), array('status' => 400));

        $stored = get_user_meta($user_id, 'hccs_thread_saved_views_' . $context, true);
        if (!is_array($stored)) $stored = array();
        if (!isset($stored[$id]) && count($stored) >= 10) {
            return new WP_Error('hccs_saved_view_limit', __('You can save up to 10 views in this workspace. Delete one before adding another.', 'helpcenter-communication-suite'), array('status' => 409));
        }
        $stored[$id] = array('name' => $name, 'filters' => self::sanitize_saved_thread_view_filters($filters));
        update_user_meta($user_id, 'hccs_thread_saved_views_' . $context, $stored);
        return array('id' => $id, 'name' => $name, 'filters' => $stored[$id]['filters']);
    }

    public static function delete_thread_view(int $user_id, string $context, string $view_id) {
        if ($user_id < 1 || $user_id !== get_current_user_id() || !in_array($context, array('agent', 'admin'), true)) {
            return new WP_Error('hccs_saved_view_forbidden', __('You cannot delete a conversation view for another account.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $user = get_user_by('id', $user_id);
        if (($context === 'admin' && !HCCS_Authorization::can_manage_suite()) || ($context === 'agent' && (!$user || !HCCS_Authorization::can_access_agent_workspace($user)))) {
            return new WP_Error('hccs_saved_view_forbidden', __('Your account cannot manage saved views in this workspace.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $view_id = sanitize_key($view_id);
        $stored = get_user_meta($user_id, 'hccs_thread_saved_views_' . $context, true);
        if (!is_array($stored) || !isset($stored[$view_id])) {
            return new WP_Error('hccs_saved_view_missing', __('The saved view could not be found.', 'helpcenter-communication-suite'), array('status' => 404));
        }
        unset($stored[$view_id]);
        update_user_meta($user_id, 'hccs_thread_saved_views_' . $context, $stored);
        return true;
    }

    /**
     * Schedule a reminder for an assigned email conversation.
     * ISO-8601 instants are normalized to UTC before persistence.
     */
    public static function schedule_follow_up(int $thread_id, int $user_id, string $due_at, string $note = '') {
        global $wpdb;
        $due_at = trim($due_at);
        $note = trim(sanitize_textarea_field($note));
        $note_length = function_exists('mb_strlen') ? mb_strlen($note) : strlen($note);
        if ($thread_id < 1 || $user_id < 1 || $note_length > 500) {
            return new WP_Error('hccs_follow_up_invalid', __('Enter a valid follow-up with a note of up to 500 characters.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}(?::\\d{2})?(?:\\.\\d+)?(?:Z|[+-]\\d{2}:\\d{2})$/', $due_at)) {
            return new WP_Error('hccs_follow_up_date', __('Choose a valid ISO-8601 follow-up date and time.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        try {
            $due = (new DateTimeImmutable($due_at))->setTimezone(new DateTimeZone('UTC'));
        } catch (Exception $exception) {
            return new WP_Error('hccs_follow_up_date', __('Choose a valid follow-up date and time.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $now_timestamp = time();
        $due_timestamp = $due->getTimestamp();
        if ($due_timestamp < $now_timestamp + 60 || $due_timestamp > $now_timestamp + (365 * DAY_IN_SECONDS)) {
            return new WP_Error('hccs_follow_up_range', __('Choose a follow-up at least one minute from now and within the next 365 days.', 'helpcenter-communication-suite'), array('status' => 400));
        }

        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::can_access_agent_workspace($user)) {
            return new WP_Error('hccs_follow_up_forbidden', __('Your account cannot schedule agent follow-ups.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $is_supervisor = HCCS_Authorization::is_supervisor($user);
        if (!$is_supervisor && !user_can($user, 'hck_reply_tickets')) {
            return new WP_Error('hccs_follow_up_forbidden', __('Your HCK account does not have permission to manage email conversations.', 'helpcenter-communication-suite'), array('status' => 403));
        }

        $threads_table = $wpdb->prefix . 'hccs_threads';
        $followups_table = $wpdb->prefix . 'hccs_follow_ups';
        if ($wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('hccs_follow_up_transaction', __('Could not start follow-up scheduling. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $thread = $wpdb->get_row($wpdb->prepare(
            "SELECT thread_id, assigned_user_id, status FROM {$threads_table} WHERE thread_id=%d FOR UPDATE",
            $thread_id
        ), ARRAY_A);
        if (!$thread || (!$is_supervisor && (int) $thread['assigned_user_id'] !== $user_id)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_follow_up_assignment', __('You can schedule follow-ups only for conversations assigned to your account.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        if (in_array((string) $thread['status'], array('closed', 'archived'), true)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_follow_up_closed', __('Reopen this conversation before scheduling a follow-up.', 'helpcenter-communication-suite'), array('status' => 409));
        }
        $active_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$followups_table} WHERE thread_id=%d AND status='pending'",
            $thread_id
        ));
        if ($active_count >= 20) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_follow_up_limit', __('This conversation already has 20 pending follow-ups. Complete or cancel one before adding another.', 'helpcenter-communication-suite'), array('status' => 409));
        }

        $now = current_time('mysql', true);
        $due_sql = $due->format('Y-m-d H:i:s');
        $inserted = $wpdb->insert($followups_table, array(
            'thread_id' => $thread_id,
            'created_by_user_id' => $user_id,
            'due_at' => $due_sql,
            'note' => $note,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ), array('%d', '%d', '%s', '%s', '%s', '%s', '%s'));
        if (!$inserted) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_follow_up_save_failed', __('The follow-up could not be saved. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $follow_up_id = (int) $wpdb->insert_id;
        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_follow_up_commit_failed', __('The follow-up could not be committed. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        HCCS_Inboxes::audit('thread.follow_up_scheduled', 'follow_up', $follow_up_id, array(
            'thread_id' => $thread_id,
            'created_by_user_id' => $user_id,
            'due_at' => $due_sql,
        ));
        return array('follow_up_id' => $follow_up_id, 'thread_id' => $thread_id, 'due_at' => $due_sql, 'status' => 'pending');
    }

    /**
     * Complete or cancel a pending follow-up after rechecking access while
     * holding the associated conversation lock.
     */
    public static function update_follow_up(int $follow_up_id, int $user_id, string $action) {
        global $wpdb;
        $action = sanitize_key($action);
        if ($follow_up_id < 1 || $user_id < 1 || !in_array($action, array('complete', 'cancel'), true)) {
            return new WP_Error('hccs_follow_up_action', __('Choose a valid follow-up action.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::can_access_agent_workspace($user)) {
            return new WP_Error('hccs_follow_up_forbidden', __('Your account cannot update agent follow-ups.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $is_supervisor = HCCS_Authorization::is_supervisor($user);
        if (!$is_supervisor && !user_can($user, 'hck_reply_tickets')) {
            return new WP_Error('hccs_follow_up_forbidden', __('Your HCK account does not have permission to manage email conversations.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $threads_table = $wpdb->prefix . 'hccs_threads';
        $followups_table = $wpdb->prefix . 'hccs_follow_ups';
        if ($wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('hccs_follow_up_transaction', __('Could not start the follow-up update. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $follow_up = $wpdb->get_row($wpdb->prepare(
            "SELECT f.*, t.assigned_user_id FROM {$followups_table} f
             INNER JOIN {$threads_table} t ON t.thread_id=f.thread_id
             WHERE f.follow_up_id=%d FOR UPDATE",
            $follow_up_id
        ), ARRAY_A);
        if (!$follow_up || (!$is_supervisor && (int) $follow_up['assigned_user_id'] !== $user_id)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_follow_up_assignment', __('This follow-up is not attached to a conversation assigned to your account.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        if ((string) $follow_up['status'] !== 'pending') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_follow_up_state', __('This follow-up has already been completed or cancelled.', 'helpcenter-communication-suite'), array('status' => 409));
        }
        $now = current_time('mysql', true);
        if ($action === 'complete') {
            $updated = $wpdb->update($followups_table, array(
                'status' => 'completed',
                'completed_by_user_id' => $user_id,
                'completed_at' => $now,
                'updated_at' => $now,
            ), array('follow_up_id' => $follow_up_id), array('%s', '%d', '%s', '%s'), array('%d'));
        } else {
            $updated = $wpdb->update($followups_table, array(
                'status' => 'cancelled',
                'cancelled_by_user_id' => $user_id,
                'cancelled_at' => $now,
                'updated_at' => $now,
            ), array('follow_up_id' => $follow_up_id), array('%s', '%d', '%s', '%s'), array('%d'));
        }
        if ($updated !== 1) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_follow_up_update_failed', __('The follow-up state could not be updated. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_follow_up_commit_failed', __('The follow-up update could not be committed.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        HCCS_Inboxes::audit('thread.follow_up_' . ($action === 'complete' ? 'completed' : 'cancelled'), 'follow_up', $follow_up_id, array(
            'thread_id' => (int) $follow_up['thread_id'],
            'actor_user_id' => $user_id,
        ));
        return array('follow_up_id' => $follow_up_id, 'thread_id' => (int) $follow_up['thread_id'], 'status' => $action === 'complete' ? 'completed' : 'cancelled');
    }

    /**
     * Dispatch reminders in bounded batches. The conversation's current
     * assignee receives one notification. Unassigned threads remain pending.
     */
    public static function dispatch_due_follow_ups(int $limit = 100): int {
        global $wpdb;
        $limit = max(1, min(500, $limit));
        $followups_table = $wpdb->prefix . 'hccs_follow_ups';
        $threads_table = $wpdb->prefix . 'hccs_threads';
        $now = current_time('mysql', true);
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT follow_up_id FROM {$followups_table}
             WHERE status='pending' AND reminder_sent_at IS NULL AND due_at<=%s
             ORDER BY due_at ASC, follow_up_id ASC LIMIT %d",
            $now,
            $limit
        )) ?: array();
        $dispatched = 0;
        foreach ($ids as $id) {
            if ($wpdb->query('START TRANSACTION') === false) continue;
            $follow_up = $wpdb->get_row($wpdb->prepare(
                "SELECT f.follow_up_id, f.thread_id, f.status, f.reminder_sent_at,
                        t.assigned_user_id, t.status AS thread_status
                 FROM {$followups_table} f
                 INNER JOIN {$threads_table} t ON t.thread_id=f.thread_id
                 WHERE f.follow_up_id=%d FOR UPDATE",
                (int) $id
            ), ARRAY_A);
            if (!$follow_up || $follow_up['status'] !== 'pending' || !empty($follow_up['reminder_sent_at'])) {
                $wpdb->query('ROLLBACK');
                continue;
            }
            if (in_array((string) $follow_up['thread_status'], array('closed', 'archived'), true)) {
                $wpdb->update($followups_table, array('status' => 'cancelled', 'updated_at' => $now), array('follow_up_id' => (int) $id), array('%s', '%s'), array('%d'));
                $wpdb->query('COMMIT');
                continue;
            }
            $assignee_id = (int) $follow_up['assigned_user_id'];
            if ($assignee_id < 1 || !get_user_by('id', $assignee_id)) {
                $wpdb->query('COMMIT');
                continue;
            }
            if (!HCCS_Thread_Notifications::record($assignee_id, (int) $follow_up['thread_id'], 'follow_up_due', 0)) {
                $wpdb->query('ROLLBACK');
                continue;
            }
            $updated = $wpdb->update($followups_table, array(
                'reminder_sent_at' => $now,
                'notified_user_id' => $assignee_id,
                'updated_at' => $now,
            ), array('follow_up_id' => (int) $id, 'status' => 'pending'), array('%s', '%d', '%s'), array('%d', '%s'));
            if ($updated !== 1) {
                $wpdb->query('ROLLBACK');
                continue;
            }
            if ($wpdb->query('COMMIT') !== false) $dispatched++;
            else $wpdb->query('ROLLBACK');
        }
        return $dispatched;
    }

    public static function get_for_agent(int $thread_id, int $user_id) {
        global $wpdb;
        $threads = $wpdb->prefix . 'hccs_threads';
        $inboxes = $wpdb->prefix . 'hccs_inboxes';
        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::can_access_agent_workspace($user)) {
            return new WP_Error('hccs_thread_forbidden', __('Your account cannot access the Communication Suite agent workspace.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $is_supervisor = HCCS_Authorization::is_supervisor($user);
        if ($is_supervisor) {
            $thread = $wpdb->get_row($wpdb->prepare(
                "SELECT t.*, i.email_address AS inbox_email, i.sending_enabled, i.reply_policy
                 FROM {$threads} t INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id
                 WHERE t.thread_id=%d", $thread_id
            ), ARRAY_A);
        } else {
            $thread = $wpdb->get_row($wpdb->prepare(
                "SELECT t.*, i.email_address AS inbox_email, i.sending_enabled, i.reply_policy
                 FROM {$threads} t INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id
                 WHERE t.thread_id=%d AND (t.assigned_user_id=%d OR EXISTS (
                    SELECT 1 FROM {$wpdb->prefix}hccs_messages own_sent
                    WHERE own_sent.thread_id=t.thread_id AND own_sent.actor_user_id=%d
                      AND own_sent.direction='outbound' AND own_sent.visibility='customer'
                 ))",
                $thread_id, $user_id, $user_id
            ), ARRAY_A);
        }
        if (!$thread) {
            return new WP_Error('hccs_thread_forbidden', __('This conversation is not assigned to your account.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $messages = $wpdb->get_results($wpdb->prepare(
            "SELECT m.message_id, m.sender_email, m.recipient_email, m.subject, m.text_body, m.direction, m.visibility,
                    m.delivery_status, m.created_at, m.actor_user_id, m.recipient_details_json, u.display_name AS actor_name
             FROM {$wpdb->prefix}hccs_messages m
             LEFT JOIN {$wpdb->users} u ON u.ID=m.actor_user_id
             WHERE m.thread_id=%d AND m.visibility IN ('customer','internal')
             ORDER BY m.created_at ASC, m.message_id ASC LIMIT 1000",
            $thread_id
        ), ARRAY_A) ?: array();
        foreach ($messages as &$message) {
            $message['attachments'] = $wpdb->get_results($wpdb->prepare(
                "SELECT attachment_id, file_name, mime_type, file_size, scan_status
                 FROM {$wpdb->prefix}hccs_attachments WHERE message_id=%d ORDER BY attachment_id ASC",
                (int) $message['message_id']
            ), ARRAY_A) ?: array();
        }
        foreach ($messages as &$message) {
            $recipient_details=json_decode((string)($message['recipient_details_json']??''),true);
            $message['recipients']=is_array($recipient_details)?$recipient_details:array();
        }
        unset($message);
        $follow_ups = $wpdb->get_results($wpdb->prepare(
            "SELECT f.follow_up_id, f.thread_id, f.created_by_user_id, f.due_at, f.note, f.status,
                    f.reminder_sent_at, f.notified_user_id, f.created_at, f.completed_at, f.cancelled_at,
                    creator.display_name AS creator_name
             FROM {$wpdb->prefix}hccs_follow_ups f
             LEFT JOIN {$wpdb->users} creator ON creator.ID=f.created_by_user_id
             WHERE f.thread_id=%d
             ORDER BY CASE WHEN f.status='pending' THEN 0 ELSE 1 END, f.due_at ASC, f.follow_up_id DESC
             LIMIT 20",
            $thread_id
        ), ARRAY_A) ?: array();
        HCCS_Thread_Notifications::mark_thread_read($user_id, $thread_id);
        return array('thread' => $thread, 'messages' => $messages, 'follow_ups' => $follow_ups);
    }

    /**
     * Save a private staff note on an assigned email conversation.
     * Notes use the existing message table but are never queued for email delivery.
     */
    public static function add_internal_note(int $thread_id, int $user_id, string $body) {
        global $wpdb;
        $body = trim(sanitize_textarea_field($body));
        if ($thread_id < 1 || $body === '' || (function_exists('mb_strlen') ? mb_strlen($body) : strlen($body)) > 20000) {
            return new WP_Error('hccs_note_invalid', __('Enter an internal note of up to 20,000 characters.', 'helpcenter-communication-suite'), array('status' => 400));
        }

        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::can_access_agent_workspace($user)) {
            return new WP_Error('hccs_note_forbidden', __('Your account cannot add internal notes in the agent workspace.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $is_supervisor = HCCS_Authorization::is_supervisor($user);
        if (!$is_supervisor && !user_can($user, 'hck_reply_tickets')) {
            return new WP_Error('hccs_note_forbidden', __('Your HCK account does not have permission to update email conversations.', 'helpcenter-communication-suite'), array('status' => 403));
        }

        $threads_table = $wpdb->prefix . 'hccs_threads';
        $messages_table = $wpdb->prefix . 'hccs_messages';
        if ($wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('hccs_note_transaction', __('Could not start the internal note transaction. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $thread = $wpdb->get_row($wpdb->prepare(
            "SELECT thread_id, assigned_user_id, subject, customer_email, status
             FROM {$threads_table} WHERE thread_id=%d FOR UPDATE",
            $thread_id
        ), ARRAY_A);
        if (!$thread || (!$is_supervisor && (int) $thread['assigned_user_id'] !== $user_id)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_note_assignment', __('You can add notes only to conversations assigned to your account.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        if (in_array((string) $thread['status'], array('closed', 'archived'), true)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_note_closed', __('Reopen this conversation before adding an internal note.', 'helpcenter-communication-suite'), array('status' => 409));
        }

        $now = current_time('mysql', true);
        $inserted = $wpdb->insert($messages_table, array(
            'thread_id' => $thread_id,
            'provider_message_id' => null,
            'provider_email_id' => null,
            'in_reply_to' => null,
            'references_header' => null,
            'sender_email' => sanitize_email((string) $user->user_email),
            'recipient_email' => sanitize_email((string) $user->user_email),
            'subject' => sanitize_text_field((string) $thread['subject']),
            'text_body' => $body,
            'html_body' => null,
            'direction' => 'internal',
            'visibility' => 'internal',
            'delivery_status' => 'not_applicable',
            'actor_user_id' => $user_id,
            'created_at' => $now,
        ));
        if (!$inserted) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_note_save_failed', __('The internal note could not be saved. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $message_id = (int) $wpdb->insert_id;
        $updated = $wpdb->update(
            $threads_table,
            array('last_message_at' => $now, 'updated_at' => $now),
            array('thread_id' => $thread_id),
            array('%s', '%s'),
            array('%d')
        );
        if ($updated === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_note_thread_update_failed', __('The note was not saved because the conversation could not be updated.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_note_commit_failed', __('The internal note could not be committed. Please refresh before retrying.', 'helpcenter-communication-suite'), array('status' => 500));
        }

        HCCS_Inboxes::audit('thread.internal_note_added', 'message', $message_id, array(
            'thread_id' => $thread_id,
            'actor_user_id' => $user_id,
        ));
        return array('message_id' => $message_id, 'thread_id' => $thread_id, 'visibility' => 'internal');
    }

    /**
     * Load the current agent's private reply draft for an assigned conversation.
     * Drafts are never shared between agents, including supervisors.
     */
    public static function get_reply_draft(int $thread_id, int $user_id): string {
        global $wpdb;
        if ($thread_id < 1 || $user_id < 1) return '';
        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::can_access_agent_workspace($user)) return '';
        $is_supervisor = HCCS_Authorization::is_supervisor($user);
        if (!$is_supervisor && !user_can($user, 'hck_reply_tickets')) return '';

        $thread = $wpdb->get_row($wpdb->prepare(
            "SELECT assigned_user_id, status FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
            $thread_id
        ), ARRAY_A);
        if (!$thread || (!$is_supervisor && (int) $thread['assigned_user_id'] !== $user_id)) return '';
        if (in_array((string) $thread['status'], array('closed', 'archived'), true)) return '';

        $body = $wpdb->get_var($wpdb->prepare(
            "SELECT body FROM {$wpdb->prefix}hccs_drafts WHERE thread_id=%d AND user_id=%d LIMIT 1",
            $thread_id,
            $user_id
        ));
        return is_string($body) ? $body : '';
    }

    /**
     * Persist or clear a private agent reply draft while holding the thread lock.
     * An empty body deletes only this user's draft for this thread.
     */
    public static function save_reply_draft(int $thread_id, int $user_id, string $body) {
        global $wpdb;
        $body = trim(sanitize_textarea_field($body));
        $length = function_exists('mb_strlen') ? mb_strlen($body) : strlen($body);
        if ($thread_id < 1 || $user_id < 1 || $length > 200000) {
            return new WP_Error('hccs_draft_invalid', __('Enter a reply draft of up to 200,000 characters.', 'helpcenter-communication-suite'), array('status' => 400));
        }

        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::can_access_agent_workspace($user)) {
            return new WP_Error('hccs_draft_forbidden', __('Your account cannot access agent reply drafts.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $is_supervisor = HCCS_Authorization::is_supervisor($user);
        if (!$is_supervisor && !user_can($user, 'hck_reply_tickets')) {
            return new WP_Error('hccs_draft_forbidden', __('Your HCK account does not have permission to reply to conversations.', 'helpcenter-communication-suite'), array('status' => 403));
        }

        $threads_table = $wpdb->prefix . 'hccs_threads';
        $inboxes_table = $wpdb->prefix . 'hccs_inboxes';
        $drafts_table = $wpdb->prefix . 'hccs_drafts';
        if ($wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('hccs_draft_transaction', __('Could not start draft saving. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }

        $thread = $wpdb->get_row($wpdb->prepare(
            "SELECT t.thread_id, t.assigned_user_id, t.status, i.sending_enabled, i.reply_policy
             FROM {$threads_table} t
             INNER JOIN {$inboxes_table} i ON i.inbox_id=t.inbox_id
             WHERE t.thread_id=%d FOR UPDATE",
            $thread_id
        ), ARRAY_A);
        if (!$thread || (!$is_supervisor && (int) $thread['assigned_user_id'] !== $user_id)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_draft_assignment', __('This conversation is no longer assigned to your account.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        if (in_array((string) $thread['status'], array('closed', 'archived'), true) || empty($thread['sending_enabled']) || (string) $thread['reply_policy'] !== 'allowed') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_draft_disabled', __('Reply drafts are disabled for this conversation.', 'helpcenter-communication-suite'), array('status' => 409));
        }

        $now = current_time('mysql', true);
        if ($body === '') {
            $saved = $wpdb->delete($drafts_table, array('thread_id' => $thread_id, 'user_id' => $user_id), array('%d', '%d'));
            if ($saved === false) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('hccs_draft_save_failed', __('The empty draft could not be cleared. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
            }
            $has_draft = false;
        } else {
            $saved = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$drafts_table} (thread_id, user_id, body, updated_at)
                 VALUES (%d, %d, %s, %s)
                 ON DUPLICATE KEY UPDATE body=VALUES(body), updated_at=VALUES(updated_at)",
                $thread_id,
                $user_id,
                $body,
                $now
            ));
            if ($saved === false) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('hccs_draft_save_failed', __('The reply draft could not be saved. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
            }
            $has_draft = true;
        }

        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_draft_commit_failed', __('The reply draft could not be committed. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        return array('saved' => $has_draft, 'thread_id' => $thread_id, 'updated_at' => $now);
    }


    /** Atomically create a new outbound email thread, message and outbox row. */
    public static function create_outbound(int $user_id, int $inbox_id, array $to, array $cc, string $subject, string $body, string $client_message_id) {
        global $wpdb;
        $user=get_user_by('id',$user_id);
        if(!$user || !HCCS_Authorization::can_access_agent_workspace($user) || (!HCCS_Authorization::is_supervisor($user) && !user_can($user,'hck_reply_tickets'))) {
            return new WP_Error('hccs_compose_forbidden',__('Your account cannot compose customer email from this workspace.','helpcenter-communication-suite'),array('status'=>403));
        }
        if($inbox_id<1 || !HCCS_Teams::can_use_inbox($user_id,$inbox_id)) return new WP_Error('hccs_compose_inbox_forbidden',__('You are not authorized to send from that company inbox.','helpcenter-communication-suite'),array('status'=>403));
        if(!preg_match('/^[A-Za-z0-9._:-]{16,64}$/',$client_message_id)) return new WP_Error('hccs_compose_idempotency',__('A valid compose request ID is required. Refresh and try again.','helpcenter-communication-suite'),array('status'=>400));
        $normalize=static function(array $items) {
            $result=array(); $seen=array();
            foreach($items as $item) {
                if(!is_scalar($item)) return new WP_Error('hccs_compose_recipient',__('A To or Cc address is invalid.','helpcenter-communication-suite'),array('status'=>400));
                $address=sanitize_email(trim((string)$item));
                if(!is_email($address)) return new WP_Error('hccs_compose_recipient',__('A To or Cc address is invalid.','helpcenter-communication-suite'),array('status'=>400));
                $key=strtolower($address); if(isset($seen[$key])) continue; $seen[$key]=true; $result[]=$address;
            }
            return $result;
        };
        $to=$normalize($to); if(is_wp_error($to)) return $to;
        $cc=$normalize($cc); if(is_wp_error($cc)) return $cc;
        if(!$to || count($to)+count($cc)>20) return new WP_Error('hccs_compose_recipient_limit',__('Add at least one To recipient and use no more than 20 unique To/Cc recipients.','helpcenter-communication-suite'),array('status'=>400));
        $to_keys=array_fill_keys(array_map('strtolower',$to),true);
        $cc=array_values(array_filter($cc,static function($address) use($to_keys){return !isset($to_keys[strtolower($address)]);}));
        $subject=trim(sanitize_text_field($subject)); $body=trim(sanitize_textarea_field($body));
        if($subject==='' || strlen($subject)>998 || $body==='' || strlen($body)>200000) return new WP_Error('hccs_compose_content',__('Enter a subject and message.','helpcenter-communication-suite'),array('status'=>400));
        $messages=$wpdb->prefix.'hccs_messages'; $threads=$wpdb->prefix.'hccs_threads'; $outbox=$wpdb->prefix.'hccs_outbox';
        $existing=$wpdb->get_row($wpdb->prepare("SELECT message_id,thread_id,actor_user_id,delivery_status FROM {$messages} WHERE client_message_id=%s LIMIT 1",$client_message_id),ARRAY_A);
        if($existing) {
            if((int)$existing['actor_user_id']!==$user_id) return new WP_Error('hccs_compose_idempotency_conflict',__('This compose request ID is already in use.','helpcenter-communication-suite'),array('status'=>409));
            return array('thread_id'=>(int)$existing['thread_id'],'message_id'=>(int)$existing['message_id'],'delivery_status'=>(string)$existing['delivery_status'],'duplicate'=>true);
        }
        $inbox=HCCS_Inboxes::get($inbox_id);
        if(!$inbox || empty($inbox['sending_enabled']) || (string)$inbox['status']!=='active') return new WP_Error('hccs_compose_inbox_disabled',__('This company inbox is not enabled for outbound email.','helpcenter-communication-suite'),array('status'=>403));
        $route=HCCS_Teams::route_for_inbox($inbox_id); $now=current_time('mysql',true);
        if($wpdb->query('START TRANSACTION')===false) return new WP_Error('hccs_compose_transaction',__('Could not start the compose transaction.','helpcenter-communication-suite'),array('status'=>500));
        $existing=$wpdb->get_row($wpdb->prepare("SELECT message_id,thread_id,actor_user_id,delivery_status FROM {$messages} WHERE client_message_id=%s FOR UPDATE",$client_message_id),ARRAY_A);
        if($existing) {
            $wpdb->query('ROLLBACK');
            if((int)$existing['actor_user_id']!==$user_id) return new WP_Error('hccs_compose_idempotency_conflict',__('This compose request ID is already in use.','helpcenter-communication-suite'),array('status'=>409));
            return array('thread_id'=>(int)$existing['thread_id'],'message_id'=>(int)$existing['message_id'],'delivery_status'=>(string)$existing['delivery_status'],'duplicate'=>true);
        }
        $team_id=$route && ($route['route_mode']??'')==='team' ? absint($route['team_id']??0) : 0;
        $inserted=$wpdb->insert($threads,array(
            'customer_email'=>$to[0],'customer_name'=>'','subject'=>$subject,'inbox_id'=>$inbox_id,
            'assigned_user_id'=>$user_id,'assigned_team_id'=>$team_id?:null,'assignment_locked'=>1,
            'status'=>'open','priority'=>'normal','last_message_at'=>$now,'created_at'=>$now,'updated_at'=>$now
        ));
        if(!$inserted) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_compose_thread_save',__('The new email conversation could not be created.','helpcenter-communication-suite'),array('status'=>500)); }
        $thread_id=(int)$wpdb->insert_id;
        $message_inserted=$wpdb->insert($messages,array(
            'thread_id'=>$thread_id,'provider_message_id'=>null,'provider_email_id'=>null,'in_reply_to'=>null,'references_header'=>null,
            'sender_email'=>(string)$inbox['email_address'],'recipient_email'=>$to[0],
            'recipient_details_json'=>wp_json_encode(array('to'=>$to,'cc'=>$cc)),'client_message_id'=>$client_message_id,
            'subject'=>$subject,'text_body'=>$body,'html_body'=>null,'direction'=>'outbound','visibility'=>'customer',
            'delivery_status'=>'queued','actor_user_id'=>$user_id,'created_at'=>$now
        ));
        if(!$message_inserted) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_compose_message_save',__('The new email message could not be saved.','helpcenter-communication-suite'),array('status'=>500)); }
        $message_id=(int)$wpdb->insert_id;
        $queued=$wpdb->insert($outbox,array(
            'event_key'=>'email-message-'.$message_id,'event_type'=>'email.send','aggregate_type'=>'message','aggregate_id'=>$message_id,
            'payload'=>wp_json_encode(array('message_id'=>$message_id,'thread_id'=>$thread_id)),
            'status'=>'pending','attempts'=>0,'available_at'=>$now,'locked_at'=>null,'created_at'=>$now
        ));
        if(!$queued) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_compose_outbox_save',__('The email was not queued for delivery.','helpcenter-communication-suite'),array('status'=>500)); }
        if($wpdb->query('COMMIT')===false) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_compose_commit',__('The email could not be committed. Refresh Sent before retrying.','helpcenter-communication-suite'),array('status'=>500)); }
        HCCS_Inboxes::audit('message.compose_queued','message',$message_id,array('thread_id'=>$thread_id,'inbox_id'=>$inbox_id,'to_count'=>count($to),'cc_count'=>count($cc)));
        return array('thread_id'=>$thread_id,'message_id'=>$message_id,'delivery_status'=>'queued','duplicate'=>false);
    }

    public static function queue_reply(int $thread_id, int $user_id, string $body, array $file = array()) {
        global $wpdb;
        $body = trim(sanitize_textarea_field($body));
        $has_file = !empty($file) && isset($file['error']) && (int)$file['error'] !== UPLOAD_ERR_NO_FILE;
        if ($body === '' && !$has_file) {
            return new WP_Error('hccs_empty_reply', __('Enter a reply or attach a file before sending.', 'helpcenter-communication-suite'), array('status' => 400));
        }

        $user = get_user_by('id', $user_id);
        if (!$user || !HCCS_Authorization::can_access_agent_workspace($user)) {
            return new WP_Error('hccs_reply_forbidden', __('Your account cannot access the Communication Suite agent workspace.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $is_supervisor = HCCS_Authorization::is_supervisor($user);
        if (!$is_supervisor && !user_can($user, 'hck_reply_tickets')) {
            return new WP_Error('hccs_reply_forbidden', __('Your HCK account does not have permission to reply to conversations.', 'helpcenter-communication-suite'), array('status' => 403));
        }

        $now = current_time('mysql', true);
        $threads_table = $wpdb->prefix . 'hccs_threads';
        $inboxes_table = $wpdb->prefix . 'hccs_inboxes';
        $message_table = $wpdb->prefix . 'hccs_messages';
        $outbox_table = $wpdb->prefix . 'hccs_outbox';
        $drafts_table = $wpdb->prefix . 'hccs_drafts';

        // Lock the thread before checking assignment. This prevents an agent
        // from replying if the conversation is reassigned during the request.
        $wpdb->query('START TRANSACTION');
        $thread = $wpdb->get_row($wpdb->prepare(
            "SELECT t.*, i.email_address AS inbox_email, i.sending_enabled, i.reply_policy
             FROM {$threads_table} t
             INNER JOIN {$inboxes_table} i ON i.inbox_id=t.inbox_id
             WHERE t.thread_id=%d FOR UPDATE",
            $thread_id
        ), ARRAY_A);

        if (!$thread || (!$is_supervisor && (int) $thread['assigned_user_id'] !== $user_id)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_reply_forbidden', __('This conversation is no longer assigned to your account.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        if ((string) $thread['status'] === 'archived') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_reply_archived', __('Archived conversations are read-only and cannot receive replies.', 'helpcenter-communication-suite'), array('status' => 409));
        }
        if ($thread['status'] === 'closed' || empty($thread['sending_enabled']) || $thread['reply_policy'] !== 'allowed') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_reply_disabled', __('Replies are not permitted for this conversation.', 'helpcenter-communication-suite'), array('status' => 403));
        }

        $subject = (string) $thread['subject'];
        if ($subject !== '' && stripos($subject, 're:') !== 0) $subject = 'Re: ' . $subject;

        // Preserve RFC email threading by replying to the latest inbound
        // Message-ID and carrying forward its References chain.
        $reply_parent = $wpdb->get_row($wpdb->prepare(
            "SELECT provider_message_id, references_header FROM {$message_table}
             WHERE thread_id=%d AND direction='inbound' AND provider_message_id IS NOT NULL
             ORDER BY created_at DESC, message_id DESC LIMIT 1",
            $thread_id
        ), ARRAY_A);
        $in_reply_to = $reply_parent ? trim((string) $reply_parent['provider_message_id']) : null;
        $references = '';
        if ($reply_parent) {
            $prior_refs = trim((string) ($reply_parent['references_header'] ?? ''));
            $references = trim($prior_refs . ' ' . $in_reply_to);
            $references = substr($references, 0, 60000);
        }

        $inserted = $wpdb->insert($message_table, array(
            'thread_id' => $thread_id,
            'provider_message_id' => null,
            'in_reply_to' => $in_reply_to,
            'references_header' => $references !== '' ? $references : null,
            'sender_email' => $thread['inbox_email'],
            'recipient_email' => $thread['customer_email'],
            'subject' => $subject,
            'text_body' => $body,
            'html_body' => null,
            'direction' => 'outbound',
            'visibility' => 'customer',
            'delivery_status' => 'queued',
            'actor_user_id' => $user_id,
            'created_at' => $now,
        ));
        if (!$inserted) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_reply_save_failed', __('The reply could not be saved. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }

        $message_id = (int) $wpdb->insert_id;
        if ($has_file) {
            $attachment = HCCS_Attachments::store_outbound_upload($message_id, $thread_id, $user_id, $file, $is_supervisor);
            if (is_wp_error($attachment)) {
                $wpdb->query('ROLLBACK');
                return $attachment;
            }
        }
        $event_key = 'email-message-' . $message_id;
        $payload = wp_json_encode(array('message_id' => $message_id, 'thread_id' => $thread_id));
        $queued = $wpdb->insert($outbox_table, array(
            'event_key' => $event_key,
            'event_type' => 'email.send',
            'aggregate_type' => 'message',
            'aggregate_id' => $message_id,
            'payload' => $payload,
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'locked_at' => null,
            'created_at' => $now,
        ));
        if (!$queued) {
            if ($has_file) HCCS_Attachments::delete_outbound_uploads_for_message($message_id);
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_outbox_save_failed', __('The reply was not queued. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }

        $updated = $wpdb->update($threads_table, array('last_message_at' => $now, 'updated_at' => $now), array('thread_id' => $thread_id), array('%s','%s'), array('%d'));
        if ($updated === false) {
            if ($has_file) HCCS_Attachments::delete_outbound_uploads_for_message($message_id);
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_thread_update_failed', __('The reply was saved but its conversation could not be updated. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $draft_deleted = $wpdb->delete($drafts_table, array('thread_id' => $thread_id, 'user_id' => $user_id), array('%d', '%d'));
        if ($draft_deleted === false) {
            if ($has_file) HCCS_Attachments::delete_outbound_uploads_for_message($message_id);
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_draft_clear_failed', __('The reply was not queued because its saved draft could not be cleared. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $wpdb->query('COMMIT');
        HCCS_Inboxes::audit('message.reply_queued', 'message', $message_id, array('thread_id' => $thread_id));
        return array('message_id' => $message_id, 'delivery_status' => 'queued');
    }
}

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
    public static function for_admin(string $view = 'unassigned'): array {
        global $wpdb;
        $threads = $wpdb->prefix . 'hccs_threads';
        $inboxes = $wpdb->prefix . 'hccs_inboxes';
        $users = $wpdb->users;

        $view = in_array($view, array('unassigned', 'open', 'closed', 'all'), true) ? $view : 'unassigned';
        if ($view === 'unassigned') {
            $where = "t.assigned_user_id IS NULL AND t.status NOT IN ('closed','archived')";
        } elseif ($view === 'open') {
            $where = "t.status NOT IN ('closed','archived')";
        } elseif ($view === 'closed') {
            $where = "t.status='closed'";
        } else {
            $where = '1=1';
        }

        $sql = "SELECT t.*, i.email_address AS inbox_email,
                       u.display_name AS assigned_agent_name,
                       u.user_email AS assigned_agent_email
                FROM {$threads} t
                INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id
                LEFT JOIN {$users} u ON u.ID=t.assigned_user_id
                WHERE {$where}
                ORDER BY t.last_message_at DESC, t.thread_id DESC
                LIMIT 200";
        return $wpdb->get_results($sql, ARRAY_A) ?: array();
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

    public static function for_agent(int $user_id, string $view = 'assigned'): array {
        global $wpdb;
        $threads=$wpdb->prefix.'hccs_threads';$inboxes=$wpdb->prefix.'hccs_inboxes';$notifications=$wpdb->prefix.'hccs_thread_notifications';
        $user=get_user_by('id',$user_id);$is_supervisor=$user&&HCCS_Authorization::is_supervisor($user);
        $unread="(SELECT COUNT(*) FROM {$notifications} n WHERE n.thread_id=t.thread_id AND n.user_id=%d AND n.is_read=0) AS unread_count";
        if($is_supervisor){
            $status=$view==='closed'?"t.status='closed'":"t.status NOT IN ('closed','archived')";
            $sql=$wpdb->prepare("SELECT t.*,i.email_address AS inbox_email,{$unread} FROM {$threads} t INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id WHERE {$status} ORDER BY t.last_message_at DESC,t.thread_id DESC LIMIT 200",$user_id);
        }elseif($view==='closed'){
            $sql=$wpdb->prepare("SELECT t.*,i.email_address AS inbox_email,{$unread} FROM {$threads} t INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id WHERE t.assigned_user_id=%d AND t.status='closed' ORDER BY t.last_message_at DESC,t.thread_id DESC LIMIT 200",$user_id,$user_id);
        }else{
            $sql=$wpdb->prepare("SELECT t.*,i.email_address AS inbox_email,{$unread} FROM {$threads} t INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id WHERE t.assigned_user_id=%d AND t.status NOT IN ('closed','archived') ORDER BY t.last_message_at DESC,t.thread_id DESC LIMIT 200",$user_id,$user_id);
        }
        return $wpdb->get_results($sql,ARRAY_A)?:array();
    }

    public static function get_for_agent(int $thread_id, int $user_id) {
        global $wpdb;
        $threads = $wpdb->prefix . 'hccs_threads';
        $inboxes = $wpdb->prefix . 'hccs_inboxes';
        $user = get_user_by('id', $user_id);
        $is_supervisor = $user && HCCS_Authorization::is_supervisor($user);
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
                 WHERE t.thread_id=%d AND t.assigned_user_id=%d",
                $thread_id, $user_id
            ), ARRAY_A);
        }
        if (!$thread) {
            return new WP_Error('hccs_thread_forbidden', __('This conversation is not assigned to your account.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $messages = $wpdb->get_results($wpdb->prepare(
            "SELECT message_id, sender_email, recipient_email, subject, text_body, direction, visibility, delivery_status, created_at
             FROM {$wpdb->prefix}hccs_messages
             WHERE thread_id=%d AND visibility='customer'
             ORDER BY created_at ASC, message_id ASC LIMIT 1000",
            $thread_id
        ), ARRAY_A) ?: array();
        foreach ($messages as &$message) {
            $message['attachments'] = $wpdb->get_results($wpdb->prepare(
                "SELECT attachment_id, file_name, mime_type, file_size, scan_status
                 FROM {$wpdb->prefix}hccs_attachments WHERE message_id=%d ORDER BY attachment_id ASC",
                (int) $message['message_id']
            ), ARRAY_A) ?: array();
        }
        unset($message);
        HCCS_Thread_Notifications::mark_thread_read($user_id, $thread_id);
        return array('thread' => $thread, 'messages' => $messages);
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
        $wpdb->query('COMMIT');
        HCCS_Inboxes::audit('message.reply_queued', 'message', $message_id, array('thread_id' => $thread_id));
        return array('message_id' => $message_id, 'delivery_status' => 'queued');
    }
}

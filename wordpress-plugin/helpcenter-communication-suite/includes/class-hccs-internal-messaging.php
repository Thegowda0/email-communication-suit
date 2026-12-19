<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Internal agent-to-agent and group messaging.
 * Completely separate from customer email threads and HCK tickets.
 */
final class HCCS_Internal_Messaging {
    public static function updates_for_user(int $user_id, int $conversation_id, int $after_message_id = 0): array|WP_Error {
        if ($conversation_id > 0 && !self::is_participant($conversation_id, $user_id)) {
            return new WP_Error('hccs_internal_forbidden', __('You are not a participant in this internal conversation.', 'helpcenter-communication-suite'), array('status'=>403));
        }
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $messages = array();
        if ($conversation_id > 0) {
            $messages = $wpdb->get_results($wpdb->prepare(
                "SELECT m.message_id,m.sender_user_id,m.message_body,m.created_at,u.display_name
                 FROM {$p}internal_messages m
                 INNER JOIN {$p}internal_participants part ON part.conversation_id=m.conversation_id AND part.user_id=%d AND part.status='active'
                 LEFT JOIN {$wpdb->users} u ON u.ID=m.sender_user_id
                 WHERE m.conversation_id=%d AND m.message_id>%d
                 ORDER BY m.message_id ASC LIMIT 100",
                $user_id, $conversation_id, max(0,$after_message_id)
            ), ARRAY_A) ?: array();
            if ($messages) {
                $ids = array_map(static function($message) { return (int)$message['message_id']; }, $messages);
                $marks = implode(',', array_fill(0,count($ids),'%d'));
                $attachments = $wpdb->get_results($wpdb->prepare(
                    "SELECT attachment_id,message_id,file_name,mime_type,file_size,scan_status FROM {$p}internal_attachments
                     WHERE conversation_id=%d AND message_id IN ({$marks}) ORDER BY attachment_id ASC",
                    array_merge(array($conversation_id),$ids)
                ), ARRAY_A) ?: array();
                $by_message = array();
                foreach ($attachments as $attachment) $by_message[(int)$attachment['message_id']][] = $attachment;
                foreach ($messages as &$message) $message['attachments'] = $by_message[(int)$message['message_id']] ?? array();
                unset($message);
                $last_id = (int)end($messages)['message_id'];
                $wpdb->update($p.'internal_participants',array('last_read_message_id'=>$last_id),array('conversation_id'=>$conversation_id,'user_id'=>$user_id),array('%d'),array('%d','%d'));
                $wpdb->update($p.'internal_notifications',array('is_read'=>1,'read_at'=>current_time('mysql',true)),array('user_id'=>$user_id,'conversation_id'=>$conversation_id,'is_read'=>0),array('%d','%s'),array('%d','%d'));
            }
        }
        return array(
            'messages'=>$messages,
            'notifications'=>self::notifications_for_user($user_id,12),
            'unread_total'=>(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$p}internal_notifications WHERE user_id=%d AND is_read=0",$user_id
            )),
            'server_time'=>current_time('mysql',true),
        );
    }

    public static function notifications_for_user(int $user_id, int $limit = 12): array {
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $limit = max(1, min(30, $limit));
        return $wpdb->get_results($wpdb->prepare(
            "SELECT n.notification_id,n.conversation_id,n.message_id,n.created_at,
                    c.conversation_type,c.title,CASE WHEN c.conversation_type='group' THEN c.title ELSE (SELECT u2.display_name FROM {$p}internal_participants p2 INNER JOIN {$wpdb->users} u2 ON u2.ID=p2.user_id WHERE p2.conversation_id=c.conversation_id AND p2.user_id<>n.user_id AND p2.status='active' LIMIT 1) END AS conversation_label,m.message_body,m.sender_user_id,u.display_name
             FROM {$p}internal_notifications n
             INNER JOIN {$p}internal_conversations c ON c.conversation_id=n.conversation_id
             INNER JOIN {$p}internal_messages m ON m.message_id=n.message_id
             LEFT JOIN {$wpdb->users} u ON u.ID=n.sender_user_id
             WHERE n.user_id=%d AND n.is_read=0 AND c.status='active'
             ORDER BY n.notification_id DESC LIMIT %d",
            $user_id, $limit
        ), ARRAY_A) ?: array();
    }

    private static function notify_participants(int $conversation_id, int $message_id, int $sender_id, string $created_at): bool {
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $recipients = $wpdb->get_col($wpdb->prepare(
            "SELECT user_id FROM {$p}internal_participants
             WHERE conversation_id=%d AND status='active' AND user_id<>%d",
            $conversation_id, $sender_id
        ));
        foreach ($recipients as $recipient_id) {
            $ok = $wpdb->insert($p . 'internal_notifications', array(
                'user_id'=>(int)$recipient_id,
                'conversation_id'=>$conversation_id,
                'message_id'=>$message_id,
                'sender_user_id'=>$sender_id,
                'is_read'=>0,
                'created_at'=>$created_at,
            ), array('%d','%d','%d','%d','%d','%s'));
            if ($ok === false) return false;
        }
        return true;
    }


    /**
     * Per-user notification preferences are stored in WordPress user meta.
     * Defaults preserve existing behaviour: in-app and desktop alerts enabled.
     */
    public static function notification_preferences(int $user_id): array {
        $saved = get_user_meta($user_id, 'hccs_notification_preferences', true);
        $saved = is_array($saved) ? $saved : array();
        return array(
            'internal_in_app' => array_key_exists('internal_in_app', $saved) ? (bool)$saved['internal_in_app'] : true,
            'desktop' => array_key_exists('desktop', $saved) ? (bool)$saved['desktop'] : true,
        );
    }

    public static function save_notification_preferences(int $user_id, array $preferences): array {
        $current = self::notification_preferences($user_id);
        foreach (array('internal_in_app', 'desktop') as $key) {
            if (array_key_exists($key, $preferences)) $current[$key] = (bool)$preferences[$key];
        }
        update_user_meta($user_id, 'hccs_notification_preferences', $current);
        return $current;
    }

    /**
     * Paginated notification history, including both read and unread entries.
     */
    public static function notification_history(int $user_id, int $page = 1, int $per_page = 20): array {
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $page = max(1, $page);
        $per_page = max(5, min(50, $per_page));
        $offset = ($page - 1) * $per_page;
        $total = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$p}internal_notifications n
             INNER JOIN {$p}internal_conversations c ON c.conversation_id=n.conversation_id
             WHERE n.user_id=%d AND c.status='active'", $user_id
        ));
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT n.notification_id,n.conversation_id,n.message_id,n.is_read,n.created_at,n.read_at,
                    c.conversation_type,c.title,m.message_body,m.sender_user_id,u.display_name,
                    CASE WHEN c.conversation_type='group' THEN c.title ELSE
                      (SELECT u2.display_name FROM {$p}internal_participants p2
                       INNER JOIN {$wpdb->users} u2 ON u2.ID=p2.user_id
                       WHERE p2.conversation_id=c.conversation_id AND p2.user_id<>n.user_id
                         AND p2.status='active' LIMIT 1) END AS conversation_label
             FROM {$p}internal_notifications n
             INNER JOIN {$p}internal_conversations c ON c.conversation_id=n.conversation_id
             INNER JOIN {$p}internal_messages m ON m.message_id=n.message_id
             LEFT JOIN {$wpdb->users} u ON u.ID=n.sender_user_id
             WHERE n.user_id=%d AND c.status='active'
             ORDER BY n.notification_id DESC LIMIT %d OFFSET %d",
            $user_id, $per_page, $offset
        ), ARRAY_A) ?: array();
        return array('items'=>$items,'page'=>$page,'per_page'=>$per_page,'total'=>$total,'pages'=>(int)ceil($total/$per_page));
    }

    public static function mark_notifications_read(int $user_id, array $notification_ids = array(), bool $all = false): int|WP_Error {
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $now = current_time('mysql', true);
        if ($all) {
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$p}internal_notifications SET is_read=1,read_at=%s WHERE user_id=%d AND is_read=0",
                $now, $user_id
            ));
            return $updated === false ? new WP_Error('hccs_notification_update', __('Could not update notifications.', 'helpcenter-communication-suite')) : (int)$updated;
        }
        $ids = array_values(array_unique(array_filter(array_map('absint', $notification_ids))));
        if (!$ids || count($ids) > 100) return new WP_Error('hccs_notification_ids', __('Select between 1 and 100 notifications.', 'helpcenter-communication-suite'));
        $marks = implode(',', array_fill(0, count($ids), '%d'));
        $args = array_merge(array($now, $user_id), $ids);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$p}internal_notifications SET is_read=1,read_at=%s
             WHERE user_id=%d AND is_read=0 AND notification_id IN ({$marks})", $args
        ));
        return $updated === false ? new WP_Error('hccs_notification_update', __('Could not update notifications.', 'helpcenter-communication-suite')) : (int)$updated;
    }

    public static function conversations_for_user(int $user_id): array {
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT c.conversation_id,c.conversation_type,c.title,c.updated_at,
                    (SELECT m.message_body FROM {$p}internal_messages m WHERE m.conversation_id=c.conversation_id ORDER BY m.message_id DESC LIMIT 1) AS last_message,
                    (SELECT m.created_at FROM {$p}internal_messages m WHERE m.conversation_id=c.conversation_id ORDER BY m.message_id DESC LIMIT 1) AS last_message_at,
                    (SELECT COUNT(*) FROM {$p}internal_messages unread
                     WHERE unread.conversation_id=c.conversation_id AND unread.message_id>mine.last_read_message_id AND unread.sender_user_id<>%d) AS unread_count
             FROM {$p}internal_conversations c
             INNER JOIN {$p}internal_participants mine ON mine.conversation_id=c.conversation_id AND mine.user_id=%d AND mine.status='active'
             WHERE c.status='active'
             ORDER BY COALESCE(last_message_at,c.updated_at) DESC,c.conversation_id DESC LIMIT 100",
            $user_id, $user_id
        ), ARRAY_A) ?: array();
    }

    public static function messages_for_user(int $conversation_id, int $user_id): array|WP_Error {
        if (!self::is_participant($conversation_id, $user_id)) {
            return new WP_Error('hccs_internal_forbidden', __('You are not a participant in this internal conversation.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $messages = $wpdb->get_results($wpdb->prepare(
            "SELECT m.message_id,m.sender_user_id,m.message_body,m.created_at,u.display_name
             FROM {$p}internal_messages m
             INNER JOIN {$p}internal_participants part ON part.conversation_id=m.conversation_id AND part.user_id=%d AND part.status='active'
             LEFT JOIN {$wpdb->users} u ON u.ID=m.sender_user_id
             WHERE m.conversation_id=%d
             ORDER BY m.message_id ASC LIMIT 500",
            $user_id, $conversation_id
        ), ARRAY_A) ?: array();
        $wpdb->update($p . 'internal_notifications', array('is_read'=>1,'read_at'=>current_time('mysql', true)), array('user_id'=>$user_id,'conversation_id'=>$conversation_id,'is_read'=>0), array('%d','%s'), array('%d','%d'));
        if ($messages) {
            $ids = array_map(static function($message) { return (int)$message['message_id']; }, $messages);
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $attachments = $wpdb->get_results($wpdb->prepare(
                "SELECT attachment_id,message_id,file_name,mime_type,file_size,scan_status FROM {$p}internal_attachments WHERE conversation_id=%d AND message_id IN ({$placeholders}) ORDER BY attachment_id ASC",
                array_merge(array($conversation_id), $ids)
            ), ARRAY_A) ?: array();
            $by_message = array();
            foreach ($attachments as $attachment) $by_message[(int)$attachment['message_id']][] = $attachment;
            foreach ($messages as &$message) $message['attachments'] = $by_message[(int)$message['message_id']] ?? array();
            unset($message);
            $last_id = (int) end($messages)['message_id'];
            $wpdb->update($p . 'internal_participants', array('last_read_message_id' => $last_id), array('conversation_id' => $conversation_id, 'user_id' => $user_id), array('%d'), array('%d','%d'));
        }
        return $messages;
    }

    public static function send(int $conversation_id, int $user_id, string $body, array $file = array()) {
        $body = trim(sanitize_textarea_field($body));
        $has_upload = isset($file['error']) && (int)$file['error'] !== UPLOAD_ERR_NO_FILE;
        if (($body === '' && !$has_upload) || strlen($body) > 20000) {
            return new WP_Error('hccs_internal_message_invalid', __('Enter a message or attach a file. Messages may contain up to 20,000 characters.', 'helpcenter-communication-suite'));
        }
        if (!self::is_participant($conversation_id, $user_id)) {
            return new WP_Error('hccs_internal_forbidden', __('You are not a participant in this internal conversation.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $now = current_time('mysql', true);
        $wpdb->query('START TRANSACTION');
        $conversation = $wpdb->get_var($wpdb->prepare(
            "SELECT conversation_id FROM {$p}internal_conversations WHERE conversation_id=%d AND status='active' FOR UPDATE",
            $conversation_id
        ));
        if (!$conversation) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_internal_missing', __('This internal conversation is no longer available.', 'helpcenter-communication-suite'));
        }
        $ok = $wpdb->insert($p . 'internal_messages', array(
            'conversation_id' => $conversation_id,
            'sender_user_id' => $user_id,
            'message_body' => $body,
            'created_at' => $now,
        ), array('%d','%d','%s','%s'));
        if (!$ok) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_internal_save', __('Your internal message could not be saved.', 'helpcenter-communication-suite'));
        }
        $message_id = (int) $wpdb->insert_id;
        if (!self::notify_participants($conversation_id, $message_id, $user_id, $now)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_internal_notification_save', __('The message notification could not be recorded.', 'helpcenter-communication-suite'));
        }
        if (!empty($file) && isset($file['error']) && (int)$file['error'] !== UPLOAD_ERR_NO_FILE) {
            $stored = HCCS_Attachments::store_internal_upload($message_id, $conversation_id, $user_id, $file);
            if (is_wp_error($stored)) { $wpdb->query('ROLLBACK'); return $stored; }
        }
        $updated = $wpdb->update($p . 'internal_conversations', array('updated_at' => $now), array('conversation_id' => $conversation_id), array('%s'), array('%d'));
        if ($updated === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_internal_save', __('Your internal message could not be saved.', 'helpcenter-communication-suite'));
        }
        $wpdb->query('COMMIT');
        do_action('hccs_internal_message_sent', $message_id, $conversation_id, $user_id);
        return $message_id;
    }

    public static function create_direct(int $creator_id, int $other_user_id) {
        if ($creator_id < 1 || $other_user_id < 1 || $creator_id === $other_user_id) return new WP_Error('hccs_internal_participants', __('Choose another valid agent.', 'helpcenter-communication-suite'));
        if (!self::eligible_agent($creator_id) || !self::eligible_agent($other_user_id)) return new WP_Error('hccs_internal_agent', __('Both participants must be existing HelpCenter agents or supervisors.', 'helpcenter-communication-suite'));
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $ids = array($creator_id, $other_user_id);
        sort($ids, SORT_NUMERIC);
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT c.conversation_id FROM {$p}internal_conversations c
             INNER JOIN {$p}internal_participants a ON a.conversation_id=c.conversation_id AND a.user_id=%d AND a.status='active'
             INNER JOIN {$p}internal_participants b ON b.conversation_id=c.conversation_id AND b.user_id=%d AND b.status='active'
             WHERE c.conversation_type='direct' AND c.status='active'
               AND (SELECT COUNT(*) FROM {$p}internal_participants x WHERE x.conversation_id=c.conversation_id AND x.status='active')=2
             LIMIT 1",
            $ids[0], $ids[1]
        ));
        if ($existing) return (int) $existing;
        $now = current_time('mysql', true);
        $wpdb->query('START TRANSACTION');
        $ok = $wpdb->insert($p . 'internal_conversations', array('conversation_type'=>'direct','title'=>'','created_by'=>$creator_id,'status'=>'active','created_at'=>$now,'updated_at'=>$now), array('%s','%s','%d','%s','%s','%s'));
        if (!$ok) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_create', __('Could not create the direct conversation.', 'helpcenter-communication-suite')); }
        $id = (int) $wpdb->insert_id;
        foreach ($ids as $user_id) {
            if (!$wpdb->insert($p . 'internal_participants', array('conversation_id'=>$id,'user_id'=>$user_id,'role'=>'member','status'=>'active','joined_at'=>$now), array('%d','%d','%s','%s','%s'))) {
                $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_create', __('Could not add conversation participants.', 'helpcenter-communication-suite'));
            }
        }
        $wpdb->query('COMMIT');
        return $id;
    }

    public static function create_group(int $creator_id, string $title, array $participant_ids) {
        if (!HCCS_Authorization::can_manage_suite()) return new WP_Error('hccs_internal_forbidden', __('Only a Communication Suite supervisor can create group conversations.', 'helpcenter-communication-suite'), array('status'=>403));
        $title = sanitize_text_field($title);
        if ($title === '' || strlen($title) > 120) return new WP_Error('hccs_internal_title', __('Enter a group name of up to 120 characters.', 'helpcenter-communication-suite'));
        $ids = array_values(array_unique(array_filter(array_map('absint', $participant_ids))));
        $ids[] = $creator_id;
        $ids = array_values(array_unique($ids));
        if (count($ids) < 2 || count($ids) > 50) return new WP_Error('hccs_internal_members', __('A group must have between 2 and 50 participants.', 'helpcenter-communication-suite'));
        foreach ($ids as $id) if (!self::eligible_agent($id)) return new WP_Error('hccs_internal_agent', __('Every group participant must be an existing HelpCenter agent or supervisor.', 'helpcenter-communication-suite'));
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $now = current_time('mysql', true);
        $wpdb->query('START TRANSACTION');
        $ok = $wpdb->insert($p . 'internal_conversations', array('conversation_type'=>'group','title'=>$title,'created_by'=>$creator_id,'status'=>'active','created_at'=>$now,'updated_at'=>$now), array('%s','%s','%d','%s','%s','%s'));
        if (!$ok) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_create', __('Could not create the group conversation.', 'helpcenter-communication-suite')); }
        $conversation_id = (int) $wpdb->insert_id;
        foreach ($ids as $id) {
            if (!$wpdb->insert($p . 'internal_participants', array('conversation_id'=>$conversation_id,'user_id'=>$id,'role'=>$id===$creator_id?'owner':'member','status'=>'active','joined_at'=>$now), array('%d','%d','%s','%s','%s'))) {
                $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_create', __('Could not add group participants.', 'helpcenter-communication-suite'));
            }
        }
        $wpdb->query('COMMIT');
        return $conversation_id;
    }


    public static function group_participants(int $conversation_id, int $requester_id): array {
        if (!self::is_participant($conversation_id, $requester_id)) return array();
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT part.user_id,part.role,u.display_name,u.user_email
             FROM {$p}internal_participants part
             INNER JOIN {$p}internal_conversations conv ON conv.conversation_id=part.conversation_id
             LEFT JOIN {$wpdb->users} u ON u.ID=part.user_id
             WHERE part.conversation_id=%d AND part.status='active' AND conv.conversation_type='group'
             ORDER BY CASE WHEN part.role='owner' THEN 0 ELSE 1 END,u.display_name ASC",
            $conversation_id
        ), ARRAY_A) ?: array();
    }

    public static function add_group_participant(int $conversation_id, int $user_id): bool|WP_Error {
        if (!HCCS_Authorization::can_manage_suite()) return new WP_Error('hccs_internal_forbidden', __('Only a supervisor can manage group membership.', 'helpcenter-communication-suite'), array('status'=>403));
        if (!self::eligible_agent($user_id)) return new WP_Error('hccs_internal_agent', __('Choose an existing HelpCenter agent or supervisor.', 'helpcenter-communication-suite'));
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $wpdb->query('START TRANSACTION');
        $conversation = $wpdb->get_row($wpdb->prepare(
            "SELECT conversation_id FROM {$p}internal_conversations WHERE conversation_id=%d AND conversation_type='group' AND status='active' FOR UPDATE",
            $conversation_id
        ));
        if (!$conversation) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_group_missing', __('Group not found.', 'helpcenter-communication-suite')); }
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT participant_id,status FROM {$p}internal_participants WHERE conversation_id=%d AND user_id=%d FOR UPDATE",
            $conversation_id, $user_id
        ), ARRAY_A);
        $active_count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}internal_participants WHERE conversation_id=%d AND status='active'", $conversation_id));
        if (!$existing || $existing['status'] !== 'active') {
            if ($active_count >= 50) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_member_limit', __('A group can contain at most 50 active participants.', 'helpcenter-communication-suite')); }
        }
        if ($existing && $existing['status'] === 'active') { $wpdb->query('COMMIT'); return true; }
        if ($existing) {
            $ok = $wpdb->update($p . 'internal_participants', array('status'=>'active','role'=>'member','last_read_message_id'=>0,'joined_at'=>current_time('mysql', true)), array('participant_id'=>(int)$existing['participant_id']), array('%s','%s','%d','%s'), array('%d'));
        } else {
            $ok = $wpdb->insert($p . 'internal_participants', array('conversation_id'=>$conversation_id,'user_id'=>$user_id,'role'=>'member','status'=>'active','last_read_message_id'=>0,'joined_at'=>current_time('mysql', true)), array('%d','%d','%s','%s','%d','%s'));
        }
        if ($ok === false) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_member_save', __('Could not add this participant.', 'helpcenter-communication-suite')); }
        $wpdb->query('COMMIT');
        do_action('hccs_internal_participant_added', $conversation_id, $user_id);
        return true;
    }

    public static function remove_group_participant(int $conversation_id, int $user_id): bool|WP_Error {
        if (!HCCS_Authorization::can_manage_suite()) return new WP_Error('hccs_internal_forbidden', __('Only a supervisor can manage group membership.', 'helpcenter-communication-suite'), array('status'=>403));
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $wpdb->query('START TRANSACTION');
        $conversation = $wpdb->get_row($wpdb->prepare(
            "SELECT conversation_id FROM {$p}internal_conversations WHERE conversation_id=%d AND conversation_type='group' AND status='active' FOR UPDATE",
            $conversation_id
        ));
        if (!$conversation) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_group_missing', __('Group not found.', 'helpcenter-communication-suite')); }
        $active_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$p}internal_participants WHERE conversation_id=%d AND status='active'",
            $conversation_id
        ));
        $target = $wpdb->get_row($wpdb->prepare(
            "SELECT participant_id,role FROM {$p}internal_participants WHERE conversation_id=%d AND user_id=%d AND status='active' FOR UPDATE",
            $conversation_id, $user_id
        ), ARRAY_A);
        if (!$target) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_member_missing', __('That participant is not active in this group.', 'helpcenter-communication-suite')); }
        if ($target['role'] === 'owner') { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_owner_protected', __('The group creator cannot be removed. Transfer ownership before removing them.', 'helpcenter-communication-suite')); }
        if ($active_count <= 2) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_min_members', __('A group must retain at least two active participants.', 'helpcenter-communication-suite')); }
        $ok = $wpdb->update($p . 'internal_participants', array('status'=>'removed'), array('participant_id'=>(int)$target['participant_id']), array('%s'), array('%d'));
        if ($ok === false) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_member_save', __('Could not remove this participant.', 'helpcenter-communication-suite')); }
        $wpdb->query('COMMIT');
        do_action('hccs_internal_participant_removed', $conversation_id, $user_id);
        return true;
    }

    public static function eligible_agents(): array {
        $users = get_users(array('fields'=>'all','number'=>500,'orderby'=>'display_name','order'=>'ASC'));
        return array_values(array_filter($users, static function($user) { return HCCS_Authorization::can_access_internal_messaging($user); }));
    }

    private static function eligible_agent(int $user_id): bool {
        $user = get_user_by('id', $user_id);
        return $user instanceof WP_User && HCCS_Authorization::can_access_internal_messaging($user);
    }

    private static function is_participant(int $conversation_id, int $user_id): bool {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT participant_id FROM {$wpdb->prefix}hccs_internal_participants WHERE conversation_id=%d AND user_id=%d AND status='active' LIMIT 1",
            $conversation_id, $user_id
        ));
    }
}

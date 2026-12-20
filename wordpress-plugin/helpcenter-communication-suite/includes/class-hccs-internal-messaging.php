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
                "SELECT m.message_id,m.sender_user_id,m.message_body,m.parent_message_id,m.edited_at,m.deleted_at,m.created_at,u.display_name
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
                self::enrich_message_metadata($conversation_id,$user_id,$messages);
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
        $body = (string)$wpdb->get_var($wpdb->prepare("SELECT message_body FROM {$p}internal_messages WHERE message_id=%d", $message_id));
        foreach ($recipients as $recipient_id) {
            if (!self::notification_allowed((int)$recipient_id,$conversation_id,$body)) continue;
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
            'sound' => array_key_exists('sound', $saved) ? (bool)$saved['sound'] : true,
        );
    }

    public static function save_notification_preferences(int $user_id, array $preferences): array {
        $current = self::notification_preferences($user_id);
        foreach (array('internal_in_app', 'desktop', 'sound') as $key) {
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
            "SELECT m.message_id,m.sender_user_id,m.message_body,m.parent_message_id,m.edited_at,m.deleted_at,m.created_at,u.display_name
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
            self::enrich_message_metadata($conversation_id,$user_id,$messages);
            $last_id = (int) end($messages)['message_id'];
            $wpdb->update($p . 'internal_participants', array('last_read_message_id' => $last_id), array('conversation_id' => $conversation_id, 'user_id' => $user_id), array('%d'), array('%d','%d'));
        }
        return $messages;
    }

    public static function send(int $conversation_id, int $user_id, string $body, array $file = array(), int $parent_message_id = 0) {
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
        if ($parent_message_id > 0) {
            $valid_parent = (int)$wpdb->get_var($wpdb->prepare("SELECT message_id FROM {$p}internal_messages WHERE message_id=%d AND conversation_id=%d AND deleted_at IS NULL", $parent_message_id, $conversation_id));
            if (!$valid_parent) return new WP_Error('hccs_internal_reply_target', __('Choose an available message in this conversation to reply to.', 'helpcenter-communication-suite'), array('status'=>400));
        }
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
            'parent_message_id' => $parent_message_id ?: null,
            'created_at' => $now,
        ), array('%d','%d','%s','%d','%s'));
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

    private static function group_actor_role(int $conversation_id, int $user_id): ?string {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare(
            "SELECT part.role
             FROM {$wpdb->prefix}hccs_internal_participants part
             INNER JOIN {$wpdb->prefix}hccs_internal_conversations conv
                ON conv.conversation_id=part.conversation_id
             WHERE part.conversation_id=%d AND part.user_id=%d
               AND part.status='active' AND conv.conversation_type='group'
               AND conv.status='active'
             LIMIT 1",
            $conversation_id, $user_id
        )) ?: null;
    }

    private static function group_actor_can_manage(int $conversation_id, int $actor_id, bool $owner_only = false): bool {
        $actor = get_user_by('id', $actor_id);
        if (HCCS_Authorization::can_manage_suite($actor)) return true;
        $role = self::group_actor_role($conversation_id, $actor_id);
        return $owner_only ? $role === 'owner' : in_array($role, array('owner','moderator'), true);
    }

    /** Add or re-add an agent. Owners, moderators and existing supervisors may manage membership. */
    public static function add_group_participant(int $conversation_id, int $user_id, int $actor_id = 0): bool|WP_Error {
        $actor_id = $actor_id ?: get_current_user_id();
        if (!self::group_actor_can_manage($conversation_id, $actor_id)) {
            return new WP_Error('hccs_internal_forbidden', __('Only this group owner, a moderator or a supervisor can add participants.', 'helpcenter-communication-suite'), array('status'=>403));
        }
        if (!self::eligible_agent($user_id)) return new WP_Error('hccs_internal_agent', __('Choose an existing HelpCenter agent or supervisor.', 'helpcenter-communication-suite'), array('status'=>400));
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        if ($wpdb->query('START TRANSACTION') === false) return new WP_Error('hccs_internal_group_transaction', __('Could not start the group membership update.', 'helpcenter-communication-suite'), array('status'=>500));
        $conversation = $wpdb->get_row($wpdb->prepare(
            "SELECT conversation_id FROM {$p}internal_conversations
             WHERE conversation_id=%d AND conversation_type='group' AND status='active' FOR UPDATE",
            $conversation_id
        ));
        if (!$conversation) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_group_missing', __('Group not found.', 'helpcenter-communication-suite'), array('status'=>404)); }
        $actor_role = self::group_actor_role($conversation_id, $actor_id);
        $actor = get_user_by('id', $actor_id);
        $supervisor = HCCS_Authorization::can_manage_suite($actor);
        if (!$supervisor && !in_array($actor_role, array('owner','moderator'), true)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_internal_forbidden', __('Your group role does not allow adding participants.', 'helpcenter-communication-suite'), array('status'=>403));
        }
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT participant_id,status FROM {$p}internal_participants
             WHERE conversation_id=%d AND user_id=%d FOR UPDATE",
            $conversation_id, $user_id
        ), ARRAY_A);
        $active_count = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$p}internal_participants WHERE conversation_id=%d AND status='active'",
            $conversation_id
        ));
        if ($existing && $existing['status'] === 'active') { $wpdb->query('COMMIT'); return true; }
        if ($active_count >= 50) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_member_limit', __('A group can contain at most 50 active participants.', 'helpcenter-communication-suite'), array('status'=>409)); }
        if ($existing) {
            $ok = $wpdb->update(
                $p.'internal_participants',
                array('status'=>'active','role'=>'member','last_read_message_id'=>0,'joined_at'=>current_time('mysql',true)),
                array('participant_id'=>(int)$existing['participant_id']),
                array('%s','%s','%d','%s'), array('%d')
            );
        } else {
            $ok = $wpdb->insert(
                $p.'internal_participants',
                array('conversation_id'=>$conversation_id,'user_id'=>$user_id,'role'=>'member','status'=>'active','last_read_message_id'=>0,'joined_at'=>current_time('mysql',true)),
                array('%d','%d','%s','%s','%d','%s')
            );
        }
        if ($ok === false) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_member_save', __('Could not add this participant.', 'helpcenter-communication-suite'), array('status'=>500)); }
        $wpdb->query('COMMIT');
        do_action('hccs_internal_participant_added', $conversation_id, $user_id);
        return true;
    }

    /** Remove a member; moderators can remove members, but only owners/supervisors can remove moderators. */
    public static function remove_group_participant(int $conversation_id, int $user_id, int $actor_id = 0): bool|WP_Error {
        $actor_id = $actor_id ?: get_current_user_id();
        if ($actor_id === $user_id) return self::leave_group($conversation_id, $actor_id);
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        if ($wpdb->query('START TRANSACTION') === false) return new WP_Error('hccs_internal_group_transaction', __('Could not start the group membership update.', 'helpcenter-communication-suite'), array('status'=>500));
        $conversation = $wpdb->get_row($wpdb->prepare(
            "SELECT conversation_id FROM {$p}internal_conversations
             WHERE conversation_id=%d AND conversation_type='group' AND status='active' FOR UPDATE",
            $conversation_id
        ));
        if (!$conversation) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_group_missing', __('Group not found.', 'helpcenter-communication-suite'), array('status'=>404)); }
        $actor_role = self::group_actor_role($conversation_id,$actor_id);
        $actor = get_user_by('id', $actor_id);
        $supervisor = HCCS_Authorization::can_manage_suite($actor);
        if (!$supervisor && !in_array($actor_role,array('owner','moderator'),true)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_internal_forbidden', __('Your group role does not allow removing participants.', 'helpcenter-communication-suite'), array('status'=>403));
        }
        $target = $wpdb->get_row($wpdb->prepare(
            "SELECT participant_id,role FROM {$p}internal_participants
             WHERE conversation_id=%d AND user_id=%d AND status='active' FOR UPDATE",
            $conversation_id,$user_id
        ),ARRAY_A);
        if (!$target) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_member_missing', __('That participant is not active in this group.', 'helpcenter-communication-suite'), array('status'=>404)); }
        if ($target['role']==='owner') { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_owner_protected', __('Transfer ownership before removing the current group owner.', 'helpcenter-communication-suite'), array('status'=>409)); }
        if ($target['role']==='moderator' && !$supervisor && $actor_role!=='owner') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_internal_moderator_protected', __('A moderator can only be removed by the owner or a supervisor.', 'helpcenter-communication-suite'), array('status'=>403));
        }
        $ok = $wpdb->update($p.'internal_participants',array('status'=>'removed'),array('participant_id'=>(int)$target['participant_id']),array('%s'),array('%d'));
        if ($ok===false) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_member_save', __('Could not remove this participant.', 'helpcenter-communication-suite'), array('status'=>500)); }
        if ($wpdb->query('COMMIT')===false) { $wpdb->query('ROLLBACK'); return new WP_Error('hccs_internal_group_commit', __('The membership update could not be committed.', 'helpcenter-communication-suite'), array('status'=>500)); }
        do_action('hccs_internal_participant_removed',$conversation_id,$user_id);
        return true;
    }

    /** A participant can leave a group; the owner must transfer ownership first. */
    public static function leave_group(int $conversation_id,int $user_id=0): bool|WP_Error {
        $user_id = $user_id ?: get_current_user_id();
        global $wpdb;
        $p=$wpdb->prefix.'hccs_';
        if ($wpdb->query('START TRANSACTION')===false) return new WP_Error('hccs_internal_group_transaction',__('Could not start the leave-group operation.','helpcenter-communication-suite'),array('status'=>500));
        $conversation=$wpdb->get_row($wpdb->prepare(
            "SELECT conversation_id FROM {$p}internal_conversations
             WHERE conversation_id=%d AND conversation_type='group' AND status='active' FOR UPDATE",
            $conversation_id
        ));
        if(!$conversation){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_group_missing',__('Group not found.','helpcenter-communication-suite'),array('status'=>404));}
        $member=$wpdb->get_row($wpdb->prepare(
            "SELECT participant_id,role FROM {$p}internal_participants
             WHERE conversation_id=%d AND user_id=%d AND status='active' FOR UPDATE",
            $conversation_id,$user_id
        ),ARRAY_A);
        if(!$member){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_member_missing',__('You are not an active member of this group.','helpcenter-communication-suite'),array('status'=>404));}
        if($member['role']==='owner'){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_owner_leave',__('Transfer group ownership before leaving this conversation.','helpcenter-communication-suite'),array('status'=>409));}
        $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}internal_participants WHERE conversation_id=%d AND status='active'",$conversation_id));
        if($count<=1){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_group_last_member',__('The last active participant cannot leave the group.','helpcenter-communication-suite'),array('status'=>409));}
        $ok=$wpdb->update($p.'internal_participants',array('status'=>'removed'),array('participant_id'=>(int)$member['participant_id']),array('%s'),array('%d'));
        if($ok===false){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_member_save',__('Could not leave this group.','helpcenter-communication-suite'),array('status'=>500));}
        if($wpdb->query('COMMIT')===false){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_group_commit',__('Your leave request could not be committed.','helpcenter-communication-suite'),array('status'=>500));}
        do_action('hccs_internal_participant_removed',$conversation_id,$user_id);
        return true;
    }

    /** Transfer ownership atomically; the former owner becomes a moderator. */
    public static function transfer_group_ownership(int $conversation_id,int $new_owner_id,int $actor_id=0): bool|WP_Error {
        $actor_id=$actor_id?:get_current_user_id();
        if(!self::group_actor_can_manage($conversation_id,$actor_id,true))return new WP_Error('hccs_internal_owner_only',__('Only the current group owner or a supervisor can transfer ownership.','helpcenter-communication-suite'),array('status'=>403));
        global $wpdb;$p=$wpdb->prefix.'hccs_';
        if($wpdb->query('START TRANSACTION')===false)return new WP_Error('hccs_internal_group_transaction',__('Could not start the ownership transfer.','helpcenter-communication-suite'),array('status'=>500));
        $group=$wpdb->get_row($wpdb->prepare("SELECT conversation_id FROM {$p}internal_conversations WHERE conversation_id=%d AND conversation_type='group' AND status='active' FOR UPDATE",$conversation_id));
        if(!$group){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_group_missing',__('Group not found.','helpcenter-communication-suite'),array('status'=>404));}
        $target=$wpdb->get_row($wpdb->prepare("SELECT participant_id,role FROM {$p}internal_participants WHERE conversation_id=%d AND user_id=%d AND status='active' FOR UPDATE",$conversation_id,$new_owner_id),ARRAY_A);
        if(!$target){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_owner_target',__('Choose an active participant in this group.','helpcenter-communication-suite'),array('status'=>400));}
        if($target['role']==='owner'){$wpdb->query('COMMIT');return true;}
        $owner_id=(int)$wpdb->get_var($wpdb->prepare("SELECT user_id FROM {$p}internal_participants WHERE conversation_id=%d AND role='owner' AND status='active' LIMIT 1",$conversation_id));
        if(!$owner_id){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_owner_missing',__('This group has no active owner. A supervisor must repair its ownership.','helpcenter-communication-suite'),array('status'=>409));}
        $demoted=$wpdb->update($p.'internal_participants',array('role'=>'moderator'),array('conversation_id'=>$conversation_id,'user_id'=>$owner_id,'status'=>'active'),array('%s'),array('%d','%d','%s'));
        if($demoted===false){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_owner_transfer',__('Could not update the former group owner role.','helpcenter-communication-suite'),array('status'=>500));}
        $updated=$wpdb->update($p.'internal_participants',array('role'=>'owner'),array('participant_id'=>(int)$target['participant_id']),array('%s'),array('%d'));
        if($updated===false){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_owner_transfer',__('Could not transfer group ownership.','helpcenter-communication-suite'),array('status'=>500));}
        if($wpdb->query('COMMIT')===false){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_group_commit',__('Ownership transfer could not be committed.','helpcenter-communication-suite'),array('status'=>500));}
        do_action('hccs_internal_group_owner_transferred',$conversation_id,$owner_id,$new_owner_id);
        return true;
    }

    /** Only the owner or a supervisor can grant or revoke moderator status. */
    public static function set_group_moderator(int $conversation_id,int $target_user_id,bool $moderator,int $actor_id=0): bool|WP_Error {
        $actor_id=$actor_id?:get_current_user_id();
        if(!self::group_actor_can_manage($conversation_id,$actor_id,true))return new WP_Error('hccs_internal_owner_only',__('Only the group owner or a supervisor can change moderator roles.','helpcenter-communication-suite'),array('status'=>403));
        global $wpdb;$p=$wpdb->prefix.'hccs_';
        if($wpdb->query('START TRANSACTION')===false)return new WP_Error('hccs_internal_group_transaction',__('Could not start the moderator update.','helpcenter-communication-suite'),array('status'=>500));
        $group=$wpdb->get_row($wpdb->prepare("SELECT conversation_id FROM {$p}internal_conversations WHERE conversation_id=%d AND conversation_type='group' AND status='active' FOR UPDATE",$conversation_id));
        if(!$group){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_group_missing',__('Group not found.','helpcenter-communication-suite'),array('status'=>404));}
        $target=$wpdb->get_row($wpdb->prepare("SELECT participant_id,role FROM {$p}internal_participants WHERE conversation_id=%d AND user_id=%d AND status='active' FOR UPDATE",$conversation_id,$target_user_id),ARRAY_A);
        if(!$target){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_member_missing',__('That participant is not active in this group.','helpcenter-communication-suite'),array('status'=>404));}
        if($target['role']==='owner'){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_owner_protected',__('The current owner cannot be changed into a moderator.','helpcenter-communication-suite'),array('status'=>409));}
        $new_role=$moderator?'moderator':'member';
        if($target['role']===$new_role){$wpdb->query('COMMIT');return true;}
        $updated=$wpdb->update($p.'internal_participants',array('role'=>$new_role),array('participant_id'=>(int)$target['participant_id']),array('%s'),array('%d'));
        if($updated===false){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_role_save',__('Could not update the participant role.','helpcenter-communication-suite'),array('status'=>500));}
        if($wpdb->query('COMMIT')===false){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_group_commit',__('The moderator update could not be committed.','helpcenter-communication-suite'),array('status'=>500));}
        do_action('hccs_internal_group_role_changed',$conversation_id,$target_user_id,$new_role);
        return true;
    }

    
    public static function toggle_reaction(int $conversation_id,int $message_id,int $user_id,string $emoji): array|WP_Error {
        if(!in_array($emoji,array('👍','❤️','😂','🎉','👀','✅','🙏','😮'),true)) return new WP_Error('hccs_internal_reaction_invalid',__('Choose one of the available reactions.','helpcenter-communication-suite'),array('status'=>400));
        if(!self::is_participant($conversation_id,$user_id)) return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        global $wpdb;$p=$wpdb->prefix.'hccs_';
        $exists=(int)$wpdb->get_var($wpdb->prepare("SELECT message_id FROM {$p}internal_messages WHERE message_id=%d AND conversation_id=%d AND deleted_at IS NULL",$message_id,$conversation_id));
        if(!$exists)return new WP_Error('hccs_internal_message_missing',__('The message is no longer available.','helpcenter-communication-suite'),array('status'=>404));
        $reaction=(int)$wpdb->get_var($wpdb->prepare("SELECT reaction_id FROM {$p}internal_reactions WHERE message_id=%d AND user_id=%d AND emoji=%s",$message_id,$user_id,$emoji));
        if($reaction){if($wpdb->delete($p.'internal_reactions',array('reaction_id'=>$reaction),array('%d'))===false)return new WP_Error('hccs_internal_reaction_save',__('Could not remove the reaction.','helpcenter-communication-suite'),array('status'=>500));}
        elseif(!$wpdb->insert($p.'internal_reactions',array('conversation_id'=>$conversation_id,'message_id'=>$message_id,'user_id'=>$user_id,'emoji'=>$emoji,'created_at'=>current_time('mysql',true)),array('%d','%d','%d','%s','%s')))return new WP_Error('hccs_internal_reaction_save',__('Could not save the reaction.','helpcenter-communication-suite'),array('status'=>500));
        return self::reactions_for_message($message_id,$conversation_id,$user_id);
    }

    public static function reactions_for_message(int $message_id,int $conversation_id,int $user_id): array|WP_Error {
        if(!self::is_participant($conversation_id,$user_id))return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        global $wpdb;$p=$wpdb->prefix.'hccs_';
        $exists=(int)$wpdb->get_var($wpdb->prepare("SELECT message_id FROM {$p}internal_messages WHERE message_id=%d AND conversation_id=%d AND deleted_at IS NULL",$message_id,$conversation_id));
        if(!$exists)return new WP_Error('hccs_internal_message_missing',__('The message is no longer available.','helpcenter-communication-suite'),array('status'=>404));
        return $wpdb->get_results($wpdb->prepare("SELECT emoji,COUNT(*) AS reaction_count,SUM(user_id=%d) AS reacted_by_me FROM {$p}internal_reactions WHERE conversation_id=%d AND message_id=%d GROUP BY emoji ORDER BY MIN(reaction_id) ASC",$user_id,$conversation_id,$message_id),ARRAY_A)?:array();
    }

    public static function edit_message(int $conversation_id,int $message_id,int $user_id,string $body): bool|WP_Error {
        if(!self::is_participant($conversation_id,$user_id))return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        $body=trim(sanitize_textarea_field($body));
        if($body===''||strlen($body)>20000)return new WP_Error('hccs_internal_message_invalid',__('Enter a message of up to 20,000 characters.','helpcenter-communication-suite'),array('status'=>400));
        global $wpdb;$p=$wpdb->prefix.'hccs_';
        $row=$wpdb->get_row($wpdb->prepare("SELECT sender_user_id,created_at,deleted_at FROM {$p}internal_messages WHERE message_id=%d AND conversation_id=%d",$message_id,$conversation_id),ARRAY_A);
        if(!$row||!empty($row['deleted_at']))return new WP_Error('hccs_internal_message_missing',__('The message is no longer available.','helpcenter-communication-suite'),array('status'=>404));
        if((int)$row['sender_user_id']!==$user_id)return new WP_Error('hccs_internal_edit_forbidden',__('Only the original sender can edit this message.','helpcenter-communication-suite'),array('status'=>403));
        $created=strtotime((string)$row['created_at'].' UTC');
        if(!$created||time()-$created>900)return new WP_Error('hccs_internal_edit_expired',__('Messages can only be edited within 15 minutes.','helpcenter-communication-suite'),array('status'=>409));
        return $wpdb->update($p.'internal_messages',array('message_body'=>$body,'edited_at'=>current_time('mysql',true)),array('message_id'=>$message_id,'conversation_id'=>$conversation_id),array('%s','%s'),array('%d','%d'))===false
            ? new WP_Error('hccs_internal_edit_save',__('The message could not be edited.','helpcenter-communication-suite'),array('status'=>500)):true;
    }

    public static function delete_message(int $conversation_id,int $message_id,int $user_id): bool|WP_Error {
        if(!self::is_participant($conversation_id,$user_id))return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        global $wpdb;$p=$wpdb->prefix.'hccs_';
        $row=$wpdb->get_row($wpdb->prepare("SELECT sender_user_id,created_at,deleted_at FROM {$p}internal_messages WHERE message_id=%d AND conversation_id=%d",$message_id,$conversation_id),ARRAY_A);
        if(!$row||!empty($row['deleted_at']))return new WP_Error('hccs_internal_message_missing',__('The message is no longer available.','helpcenter-communication-suite'),array('status'=>404));
        if((int)$row['sender_user_id']!==$user_id)return new WP_Error('hccs_internal_delete_forbidden',__('Only the original sender can delete this message.','helpcenter-communication-suite'),array('status'=>403));
        $created=strtotime((string)$row['created_at'].' UTC');
        if(!$created||time()-$created>900)return new WP_Error('hccs_internal_delete_expired',__('Messages can only be deleted within 15 minutes.','helpcenter-communication-suite'),array('status'=>409));
        if($wpdb->query('START TRANSACTION')===false)return new WP_Error('hccs_internal_delete_transaction',__('Could not start the delete operation.','helpcenter-communication-suite'),array('status'=>500));
        $ok=$wpdb->update($p.'internal_messages',array('message_body'=>__('This message was deleted.','helpcenter-communication-suite'),'deleted_at'=>current_time('mysql',true)),array('message_id'=>$message_id,'conversation_id'=>$conversation_id),array('%s','%s'),array('%d','%d'));
        if($ok===false){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_delete_save',__('The message could not be deleted.','helpcenter-communication-suite'),array('status'=>500));}
        $wpdb->delete($p.'internal_reactions',array('message_id'=>$message_id),array('%d'));
        $wpdb->delete($p.'internal_pins',array('message_id'=>$message_id),array('%d'));
        if($wpdb->query('COMMIT')===false){$wpdb->query('ROLLBACK');return new WP_Error('hccs_internal_delete_commit',__('The delete operation could not be committed.','helpcenter-communication-suite'),array('status'=>500));}
        return true;
    }

    public static function set_pin(int $conversation_id,int $message_id,int $user_id,bool $pinned): array|WP_Error {
        if(!self::is_participant($conversation_id,$user_id))return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        global $wpdb;$p=$wpdb->prefix.'hccs_';
        $exists=(int)$wpdb->get_var($wpdb->prepare("SELECT message_id FROM {$p}internal_messages WHERE message_id=%d AND conversation_id=%d AND deleted_at IS NULL",$message_id,$conversation_id));
        if(!$exists)return new WP_Error('hccs_internal_message_missing',__('The message is no longer available.','helpcenter-communication-suite'),array('status'=>404));
        if($pinned){
            $has=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}internal_pins WHERE conversation_id=%d AND message_id=%d",$conversation_id,$message_id));
            if(!$has){
                $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}internal_pins WHERE conversation_id=%d",$conversation_id));
                if($count>=10)return new WP_Error('hccs_internal_pin_limit',__('A conversation can have up to ten pinned messages.','helpcenter-communication-suite'),array('status'=>409));
                if(!$wpdb->insert($p.'internal_pins',array('conversation_id'=>$conversation_id,'message_id'=>$message_id,'pinned_by_user_id'=>$user_id,'created_at'=>current_time('mysql',true)),array('%d','%d','%d','%s')))return new WP_Error('hccs_internal_pin_save',__('Could not pin this message.','helpcenter-communication-suite'),array('status'=>500));
            }
        }elseif($wpdb->delete($p.'internal_pins',array('conversation_id'=>$conversation_id,'message_id'=>$message_id),array('%d','%d'))===false)return new WP_Error('hccs_internal_pin_save',__('Could not unpin this message.','helpcenter-communication-suite'),array('status'=>500));
        return self::pins_for_user($conversation_id,$user_id);
    }

    public static function pins_for_user(int $conversation_id,int $user_id): array|WP_Error {
        if(!self::is_participant($conversation_id,$user_id))return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        global $wpdb;$p=$wpdb->prefix.'hccs_';
        return $wpdb->get_results($wpdb->prepare("SELECT pin.message_id,pin.pinned_by_user_id,pin.created_at,msg.message_body,msg.sender_user_id,msg.created_at AS message_created_at,u.display_name FROM {$p}internal_pins pin INNER JOIN {$p}internal_messages msg ON msg.message_id=pin.message_id AND msg.deleted_at IS NULL LEFT JOIN {$wpdb->users} u ON u.ID=msg.sender_user_id WHERE pin.conversation_id=%d ORDER BY pin.created_at DESC",$conversation_id),ARRAY_A)?:array();
    }


    /** List private saved conversations for the current participant. */
    public static function saved_conversations_for_user(int $user_id,int $page=1,int $per_page=25): array {
        global $wpdb;
        $p=$wpdb->prefix.'hccs_';
        $page=max(1,$page);$limit=max(5,min(50,$per_page));$offset=($page-1)*$limit;
        $where="saved.user_id=%d AND participant.user_id=%d AND participant.status='active' AND conv.status='active'";
        $params=array($user_id,$user_id);
        $total=(int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$p}internal_saved_conversations saved
             INNER JOIN {$p}internal_conversations conv ON conv.conversation_id=saved.conversation_id
             INNER JOIN {$p}internal_participants participant ON participant.conversation_id=conv.conversation_id
             WHERE {$where}",$params
        ));
        $items=$wpdb->get_results($wpdb->prepare(
            "SELECT conv.conversation_id,conv.conversation_type,conv.title,conv.updated_at,
                    latest.message_body AS last_message,latest.created_at AS last_message_at,
                    sender.display_name AS last_sender
             FROM {$p}internal_saved_conversations saved
             INNER JOIN {$p}internal_conversations conv ON conv.conversation_id=saved.conversation_id
             INNER JOIN {$p}internal_participants participant ON participant.conversation_id=conv.conversation_id
             LEFT JOIN {$p}internal_messages latest ON latest.message_id=(
                SELECT MAX(msg.message_id) FROM {$p}internal_messages msg
                WHERE msg.conversation_id=conv.conversation_id AND msg.deleted_at IS NULL
             )
             LEFT JOIN {$wpdb->users} sender ON sender.ID=latest.sender_user_id
             WHERE {$where}
             ORDER BY COALESCE(latest.created_at,conv.updated_at) DESC
             LIMIT %d OFFSET %d",array_merge($params,array($limit,$offset))
        ),ARRAY_A)?:array();
        return array('items'=>$items,'page'=>$page,'per_page'=>$limit,'total'=>$total,'pages'=>(int)ceil($total/$limit));
    }

    public static function toggle_saved_conversation(int $conversation_id,int $user_id,bool $saved): bool|WP_Error {
        if(!self::is_participant($conversation_id,$user_id))return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        global $wpdb;$table=$wpdb->prefix.'hccs_internal_saved_conversations';
        if($saved){
            $exists=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE user_id=%d AND conversation_id=%d",$user_id,$conversation_id));
            if(!$exists&&!$wpdb->insert($table,array('user_id'=>$user_id,'conversation_id'=>$conversation_id,'created_at'=>current_time('mysql',true)),array('%d','%d','%s')))return new WP_Error('hccs_internal_saved_save',__('Could not save this conversation.','helpcenter-communication-suite'),array('status'=>500));
        }elseif($wpdb->delete($table,array('user_id'=>$user_id,'conversation_id'=>$conversation_id),array('%d','%d'))===false)return new WP_Error('hccs_internal_saved_save',__('Could not remove this saved conversation.','helpcenter-communication-suite'),array('status'=>500));
        return true;
    }

    public static function search_messages(int $user_id,string $query,int $conversation_id=0,array $filters=array(),int $page=1,int $per_page=25): array|WP_Error {
        $query=trim(sanitize_text_field($query));
        if(mb_strlen($query)<2||mb_strlen($query)>100)return new WP_Error('hccs_internal_search_query',__('Enter a search term between 2 and 100 characters.','helpcenter-communication-suite'),array('status'=>400));
        if($conversation_id>0&&!self::is_participant($conversation_id,$user_id))return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        global $wpdb;$p=$wpdb->prefix.'hccs_';$page=max(1,$page);$limit=max(5,min(50,$per_page));$offset=($page-1)*$limit;
        $where=array("part.user_id=%d","part.status='active'","conv.status='active'","msg.deleted_at IS NULL","msg.message_body LIKE %s");
        $args=array($user_id,'%'.$wpdb->esc_like($query).'%');
        if($conversation_id>0){$where[]="msg.conversation_id=%d";$args[]=$conversation_id;}
        $from=absint($filters['from_user_id']??0);if($from){$where[]="msg.sender_user_id=%d";$args[]=$from;}
        foreach(array('date_from','date_to') as $key){$date=sanitize_text_field((string)($filters[$key]??''));if($date!==''&&preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$date)){$where[]=$key==='date_from'?"DATE(msg.created_at)>=%s":"DATE(msg.created_at)<=%s";$args[]=$date;}}
        if(!empty($filters['has_files']))$where[]="EXISTS (SELECT 1 FROM {$p}internal_attachments a WHERE a.message_id=msg.message_id)";
        $clause=implode(' AND ',$where);
        $total=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}internal_messages msg INNER JOIN {$p}internal_conversations conv ON conv.conversation_id=msg.conversation_id INNER JOIN {$p}internal_participants part ON part.conversation_id=conv.conversation_id WHERE {$clause}",$args));
        $items=$wpdb->get_results($wpdb->prepare("SELECT msg.message_id,msg.conversation_id,msg.sender_user_id,msg.message_body,msg.parent_message_id,msg.edited_at,msg.created_at,u.display_name,conv.conversation_type,conv.title FROM {$p}internal_messages msg INNER JOIN {$p}internal_conversations conv ON conv.conversation_id=msg.conversation_id INNER JOIN {$p}internal_participants part ON part.conversation_id=conv.conversation_id LEFT JOIN {$wpdb->users} u ON u.ID=msg.sender_user_id WHERE {$clause} ORDER BY msg.message_id DESC LIMIT %d OFFSET %d",array_merge($args,array($limit,$offset))),ARRAY_A)?:array();
        return array('items'=>$items,'page'=>$page,'per_page'=>$limit,'total'=>$total,'pages'=>(int)ceil($total/$limit));
    }

    public static function presence_heartbeat(int $user_id,string $session_key,string $status='online'): bool|WP_Error {
        if(!in_array($status,array('online','away'),true))return new WP_Error('hccs_internal_presence_invalid',__('Choose online or away status.','helpcenter-communication-suite'),array('status'=>400));
        $session_key=trim($session_key);if(strlen($session_key)<8||strlen($session_key)>128)return new WP_Error('hccs_internal_presence_session',__('Refresh Team workspace to renew presence.','helpcenter-communication-suite'),array('status'=>400));
        global $wpdb;$now=current_time('mysql',true);
        return $wpdb->replace($wpdb->prefix.'hccs_internal_presence',array('user_id'=>$user_id,'session_hash'=>hash('sha256',$session_key),'status'=>$status,'last_seen_at'=>$now,'expires_at'=>gmdate('Y-m-d H:i:s',time()+60)),array('%d','%s','%s','%s','%s'))!==false;
    }

    public static function set_typing(int $conversation_id,int $user_id,string $session_key,bool $typing): bool|WP_Error {
        if(!self::is_participant($conversation_id,$user_id))return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        $session_key=trim($session_key);if(strlen($session_key)<8||strlen($session_key)>128)return new WP_Error('hccs_internal_presence_session',__('Refresh Team workspace to renew typing.','helpcenter-communication-suite'),array('status'=>400));
        global $wpdb;$table=$wpdb->prefix.'hccs_internal_typing';$hash=hash('sha256',$session_key);
        if(!$typing)return $wpdb->delete($table,array('conversation_id'=>$conversation_id,'user_id'=>$user_id,'session_hash'=>$hash),array('%d','%d','%s'))!==false;
        return $wpdb->replace($table,array('conversation_id'=>$conversation_id,'user_id'=>$user_id,'session_hash'=>$hash,'expires_at'=>gmdate('Y-m-d H:i:s',time()+15)),array('%d','%d','%s','%s'))!==false;
    }

    public static function realtime_state(int $conversation_id,int $user_id): array|WP_Error {
        if(!self::is_participant($conversation_id,$user_id))return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        global $wpdb;$p=$wpdb->prefix.'hccs_';$now=current_time('mysql',true);
        $presence=$wpdb->get_results($wpdb->prepare("SELECT DISTINCT pr.user_id,pr.status,pr.last_seen_at,u.display_name FROM {$p}internal_presence pr INNER JOIN {$p}internal_participants part ON part.user_id=pr.user_id AND part.conversation_id=%d AND part.status='active' LEFT JOIN {$wpdb->users} u ON u.ID=pr.user_id WHERE pr.expires_at>%s ORDER BY u.display_name ASC",$conversation_id,$now),ARRAY_A)?:array();
        $typing=$wpdb->get_results($wpdb->prepare("SELECT DISTINCT t.user_id,u.display_name FROM {$p}internal_typing t INNER JOIN {$p}internal_participants part ON part.user_id=t.user_id AND part.conversation_id=t.conversation_id AND part.status='active' LEFT JOIN {$wpdb->users} u ON u.ID=t.user_id WHERE t.conversation_id=%d AND t.user_id<>%d AND t.expires_at>%s ORDER BY u.display_name ASC",$conversation_id,$user_id,$now),ARRAY_A)?:array();
        $pins=self::pins_for_user($conversation_id,$user_id);
        $saved=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}hccs_internal_saved_conversations WHERE user_id=%d AND conversation_id=%d",$user_id,$conversation_id))>0;
        $read_receipts=$wpdb->get_results($wpdb->prepare(
            "SELECT msg.message_id,GROUP_CONCAT(reader.display_name ORDER BY reader.display_name SEPARATOR ', ') AS read_by
             FROM {$p}internal_messages msg
             INNER JOIN {$p}internal_participants part
                ON part.conversation_id=msg.conversation_id AND part.status='active'
                AND part.user_id<>msg.sender_user_id AND part.last_read_message_id>=msg.message_id
             LEFT JOIN {$wpdb->users} reader ON reader.ID=part.user_id
             WHERE msg.conversation_id=%d AND msg.sender_user_id=%d AND msg.deleted_at IS NULL
             GROUP BY msg.message_id",
            $conversation_id,$user_id
        ),ARRAY_A)?:array();
        return array('presence'=>$presence,'typing'=>$typing,'pins'=>is_array($pins)?$pins:array(),'read_receipts'=>$read_receipts,'preferences'=>self::conversation_preferences($conversation_id,$user_id),'saved'=>$saved,'server_time'=>$now);
    }

    public static function conversation_preferences(int $conversation_id,int $user_id): array {
        global $wpdb;
        $row=$wpdb->get_row($wpdb->prepare("SELECT mute_until,mute_forever,notifications_mode,sound_enabled,desktop_enabled FROM {$wpdb->prefix}hccs_internal_conversation_preferences WHERE conversation_id=%d AND user_id=%d",$conversation_id,$user_id),ARRAY_A);
        if(!$row)return array('mute_until'=>null,'mute_forever'=>false,'notifications_mode'=>'all','sound_enabled'=>true,'desktop_enabled'=>true);
        return array('mute_until'=>$row['mute_until'],'mute_forever'=>(bool)$row['mute_forever'],'notifications_mode'=>in_array($row['notifications_mode'],array('all','mentions','off'),true)?$row['notifications_mode']:'all','sound_enabled'=>(bool)$row['sound_enabled'],'desktop_enabled'=>(bool)$row['desktop_enabled']);
    }

    public static function save_conversation_preferences(int $conversation_id,int $user_id,array $values): array|WP_Error {
        if(!self::is_participant($conversation_id,$user_id))return new WP_Error('hccs_internal_forbidden',__('You are not a participant in this internal conversation.','helpcenter-communication-suite'),array('status'=>403));
        $current=self::conversation_preferences($conversation_id,$user_id);
        $mode=sanitize_key((string)($values['notifications_mode']??$current['notifications_mode']));
        if(!in_array($mode,array('all','mentions','off'),true))return new WP_Error('hccs_internal_preference_invalid',__('Choose all, mentions or off notifications.','helpcenter-communication-suite'),array('status'=>400));
        $mute=$values['mute_for']??null;$forever=false;$until=null;
        if($mute==='forever'||(int)$mute===-1)$forever=true;
        elseif($mute!==null&&(int)$mute!==0){$seconds=absint($mute);if(!in_array($seconds,array(3600,28800,86400,604800),true))return new WP_Error('hccs_internal_mute_invalid',__('Choose 1 hour, 8 hours, 24 hours or 7 days.','helpcenter-communication-suite'),array('status'=>400));$until=gmdate('Y-m-d H:i:s',time()+$seconds);}
        $sound=array_key_exists('sound_enabled',$values)?(bool)$values['sound_enabled']:$current['sound_enabled'];
        $desktop=array_key_exists('desktop_enabled',$values)?(bool)$values['desktop_enabled']:$current['desktop_enabled'];
        global $wpdb;$table=$wpdb->prefix.'hccs_internal_conversation_preferences';
        $ok=$wpdb->replace($table,array('user_id'=>$user_id,'conversation_id'=>$conversation_id,'mute_until'=>$until,'mute_forever'=>$forever?1:0,'notifications_mode'=>$mode,'sound_enabled'=>$sound?1:0,'desktop_enabled'=>$desktop?1:0,'updated_at'=>current_time('mysql',true)),array('%d','%d','%s','%d','%s','%d','%d','%s'));
        return $ok===false?new WP_Error('hccs_internal_preference_save',__('Could not save conversation preferences.','helpcenter-communication-suite'),array('status'=>500)):self::conversation_preferences($conversation_id,$user_id);
    }

    private static function notification_allowed(int $user_id,int $conversation_id,string $body): bool {
        $global=self::notification_preferences($user_id);
        if(empty($global['internal_in_app']))return false;
        $prefs=self::conversation_preferences($conversation_id,$user_id);
        if($prefs['mute_forever']||$prefs['notifications_mode']==='off')return false;
        if(!empty($prefs['mute_until'])&&strtotime((string)$prefs['mute_until'].' UTC')>time())return false;
        if($prefs['notifications_mode']==='mentions'){
            $user=get_user_by('id',$user_id);if(!$user)return false;
            foreach(array('@'.$user->user_login,'@'.$user->display_name) as $token)if(mb_stripos($body,$token)!==false)return true;
            return false;
        }
        return true;
    }

    private static function enrich_message_metadata(int $conversation_id,int $user_id,array &$messages): void {
        if(!$messages)return;
        global $wpdb;$p=$wpdb->prefix.'hccs_';$ids=array_map(static function($m){return (int)$m['message_id'];},$messages);
        $marks=implode(',',array_fill(0,count($ids),'%d'));
        $reply_rows=$wpdb->get_results($wpdb->prepare("SELECT parent_message_id,COUNT(*) AS reply_count FROM {$p}internal_messages WHERE conversation_id=%d AND parent_message_id IN ({$marks}) AND deleted_at IS NULL GROUP BY parent_message_id",array_merge(array($conversation_id),$ids)),ARRAY_A)?:array();
        $counts=array();foreach($reply_rows as $row)$counts[(int)$row['parent_message_id']]=(int)$row['reply_count'];
        $reaction_rows=$wpdb->get_results($wpdb->prepare(
            "SELECT message_id,emoji,COUNT(*) AS reaction_count,SUM(user_id=%d) AS reacted_by_me
             FROM {$p}internal_reactions WHERE message_id IN ({$marks}) GROUP BY message_id,emoji ORDER BY MIN(reaction_id) ASC",
            array_merge(array($user_id),$ids)
        ),ARRAY_A)?:array();
        $reactions_by_message=array();
        foreach($reaction_rows as $row)$reactions_by_message[(int)$row['message_id']][]=$row;
        $pin_rows=$wpdb->get_col($wpdb->prepare("SELECT message_id FROM {$p}internal_pins WHERE conversation_id=%d AND message_id IN ({$marks})",array_merge(array($conversation_id),$ids)))?:array();
        $pinned_ids=array_fill_keys(array_map('intval',$pin_rows),true);
        $readers=$wpdb->get_results($wpdb->prepare("SELECT part.last_read_message_id,user.display_name FROM {$p}internal_participants part LEFT JOIN {$wpdb->users} user ON user.ID=part.user_id WHERE part.conversation_id=%d AND part.status='active' AND part.user_id<>%d",$conversation_id,$user_id),ARRAY_A)?:array();
        foreach($messages as &$message){
            $id=(int)$message['message_id'];
            $message['reply_count']=$counts[$id]??0;
            $message['reactions']=$reactions_by_message[$id]??array();
            $message['is_pinned']=isset($pinned_ids[$id]);
            $message['read_by']=array();
            if((int)$message['sender_user_id']===$user_id)foreach($readers as $reader)if((int)$reader['last_read_message_id']>=$id)$message['read_by'][]=$reader['display_name']?:__('A team member','helpcenter-communication-suite');
            if(!empty($message['deleted_at'])){$message['message_body']=__('This message was deleted.','helpcenter-communication-suite');$message['attachments']=array();}
        }unset($message);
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

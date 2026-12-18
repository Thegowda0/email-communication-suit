<?php
if (!defined('ABSPATH')) { exit; }

/**
 * WordPress-native conversation access and reply persistence.
 * Provider transport is deliberately outside this class.
 */
final class HCCS_Threads {
    public static function for_agent(int $user_id, string $view = 'assigned'): array {
        global $wpdb;
        $threads = $wpdb->prefix . 'hccs_threads';
        $inboxes = $wpdb->prefix . 'hccs_inboxes';
        $user = get_user_by('id', $user_id);
        $is_supervisor = $user && HCCS_Authorization::is_supervisor($user);
        if ($is_supervisor) {
            $status_clause = $view === 'closed' ? "t.status='closed'" : "t.status NOT IN ('closed','archived')";
            $sql = "SELECT t.*, i.email_address AS inbox_email FROM {$threads} t
                    INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id
                    WHERE {$status_clause}
                    ORDER BY t.last_message_at DESC, t.thread_id DESC LIMIT 200";
        } elseif ($view === 'closed') {
            $sql = $wpdb->prepare(
                "SELECT t.*, i.email_address AS inbox_email
                 FROM {$threads} t INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id
                 WHERE t.assigned_user_id=%d AND t.status='closed'
                 ORDER BY t.last_message_at DESC, t.thread_id DESC LIMIT 200",
                $user_id
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT t.*, i.email_address AS inbox_email
                 FROM {$threads} t INNER JOIN {$inboxes} i ON i.inbox_id=t.inbox_id
                 WHERE t.assigned_user_id=%d AND t.status NOT IN ('closed','archived')
                 ORDER BY t.last_message_at DESC, t.thread_id DESC LIMIT 200",
                $user_id
            );
        }
        return $wpdb->get_results($sql, ARRAY_A) ?: array();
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
        return array('thread' => $thread, 'messages' => $messages);
    }

    public static function queue_reply(int $thread_id, int $user_id, string $body) {
        global $wpdb;
        $body = trim(sanitize_textarea_field($body));
        if ($body === '') {
            return new WP_Error('hccs_empty_reply', __('Enter a reply before sending.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        if (!HCCS_Authorization::can_reply_to_conversation($thread_id, $user_id)) {
            return new WP_Error('hccs_reply_forbidden', __('Your HCK account does not have permission to reply to this conversation.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $detail = self::get_for_agent($thread_id, $user_id);
        if (is_wp_error($detail)) return $detail;
        $thread = $detail['thread'];
        if ($thread['status'] === 'closed' || empty($thread['sending_enabled']) || $thread['reply_policy'] !== 'allowed') {
            return new WP_Error('hccs_reply_disabled', __('Replies are not permitted for this conversation.', 'helpcenter-communication-suite'), array('status' => 403));
        }

        $now = current_time('mysql', true);
        $message_table = $wpdb->prefix . 'hccs_messages';
        $outbox_table = $wpdb->prefix . 'hccs_outbox';
        $subject = (string) $thread['subject'];
        if ($subject !== '' && stripos($subject, 're:') !== 0) $subject = 'Re: ' . $subject;

        $wpdb->query('START TRANSACTION');
        $inserted = $wpdb->insert($message_table, array(
            'thread_id' => $thread_id,
            'provider_message_id' => null,
            'in_reply_to' => null,
            'references_header' => null,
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
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_outbox_save_failed', __('The reply was not queued. Please retry.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $wpdb->update($wpdb->prefix . 'hccs_threads', array('last_message_at' => $now, 'updated_at' => $now), array('thread_id' => $thread_id), array('%s','%s'), array('%d'));
        $wpdb->query('COMMIT');
        HCCS_Inboxes::audit('message.reply_queued', 'message', $message_id, array('thread_id' => $thread_id));
        return array('message_id' => $message_id, 'delivery_status' => 'queued');
    }
}

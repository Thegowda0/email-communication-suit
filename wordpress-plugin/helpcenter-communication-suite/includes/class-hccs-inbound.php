<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Authenticated inbound email ingestion. WordPress remains the system of record.
 * The transport bridge forwards the original RFC 5322 message as base64.
 */
final class HCCS_Inbound {
    private const MAX_MESSAGE_BYTES = 15728640;
    private const MAX_ATTACHMENTS = 20;
    private static int $parsed_parts = 0;
    private static string $request_id = '';

    public static function register_routes(): void {
        register_rest_route('hccs/v1', '/inbound', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'receive'),
            'permission_callback' => array(__CLASS__, 'authenticate'),
        ));
    }

    public static function authenticate(WP_REST_Request $request): bool {
        self::$request_id = wp_generate_uuid4();
        $hmac_secret = HCCS_Integrations::inbound_secret(false);
        if (strlen($hmac_secret) < 32) {
            self::log_event('authentication', 'rejected', 'secret_not_configured', 'Inbound webhook secret is missing or invalid.');
            return false;
        }
        $timestamp = (string) $request->get_header('x-hccs-timestamp');
        $signature = (string) $request->get_header('x-hccs-signature');
        if (!preg_match('/^[0-9]{10}$/', $timestamp) || abs(time() - (int) $timestamp) > 300) {
            self::log_event('authentication', 'rejected', 'timestamp_invalid_or_expired', 'Webhook timestamp was invalid or outside the five-minute acceptance window.');
            return false;
        }
        $body = $request->get_body();
        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $hmac_secret);
        $valid = $signature !== '' && hash_equals($expected, $signature);
        if (!$valid) self::log_event('authentication', 'rejected', 'signature_mismatch', 'Webhook HMAC signature was missing or did not match.');
        else self::log_event('authentication', 'authenticated', 'hmac_valid', 'Inbound webhook HMAC and timestamp validated.');
        return $valid;
    }

    public static function receive(WP_REST_Request $request) {
        if (self::$request_id === '') self::$request_id = wp_generate_uuid4();
        $payload = json_decode($request->get_body(), true);
        if (!is_array($payload) || empty($payload['raw_mime'])) {
            self::log_event('request', 'rejected', 'invalid_payload', 'Missing raw_mime payload.');
            return new WP_Error('hccs_inbound_payload', __('A base64-encoded raw email message is required.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $raw = base64_decode((string) $payload['raw_mime'], true);
        if ($raw === false || $raw === '' || strlen($raw) > self::MAX_MESSAGE_BYTES) {
            self::log_event('decode', 'rejected', 'invalid_or_oversize_raw_mime', 'Raw MIME was empty, invalid base64, or exceeded the size limit.');
            return new WP_Error('hccs_inbound_size', __('The email is empty, invalidly encoded, or exceeds the 15 MB receiving limit.', 'helpcenter-communication-suite'), array('status' => 413));
        }

        self::$parsed_parts = 0;
        $parsed = self::parse_entity($raw, 0);
        if (is_wp_error($parsed)) {
            self::log_event('mime_parse', 'rejected', $parsed->get_error_code(), $parsed->get_error_message());
            return $parsed;
        }
        $headers = $parsed['headers'];
        $from = self::first_address($headers['from'] ?? '');
        $recipient_candidates = array();
        // The envelope recipient is supplied only by the authenticated transport
        // bridge. It covers aliases/forwarding where the original To header does
        // not contain the address that actually received this SMTP transaction.
        $envelope_recipient = sanitize_email((string) ($payload['envelope_recipient'] ?? ''));
        if ($envelope_recipient !== '' && is_email($envelope_recipient)) {
            $recipient_candidates[] = strtolower($envelope_recipient);
        }
        foreach (array('x-original-to', 'delivered-to', 'envelope-to', 'to', 'cc') as $key) {
            foreach (self::addresses($headers[$key] ?? '') as $address) $recipient_candidates[] = $address;
        }
        $recipient_candidates = array_values(array_unique($recipient_candidates));
        $inbox = self::find_receiving_inbox($recipient_candidates);
        if (!$inbox) {
            self::log_event('inbox_match', 'rejected', 'recipient_not_configured', 'No active receiving inbox matched the parsed recipients.', '', $from ?? '', ($recipient_candidates[0] ?? ''));
            return new WP_Error('hccs_inbound_recipient', __('No active receiving inbox matches this email recipient.', 'helpcenter-communication-suite'), array('status' => 422));
        }
        if (!$from || !is_email($from) || strcasecmp($from, $inbox['email_address']) === 0) {
            self::log_event('sender_validation', 'rejected', 'invalid_sender', 'Sender address was missing, invalid, or matched the receiving inbox.', '', $from, (string) $inbox['email_address'], (int) $inbox['inbox_id']);
            return new WP_Error('hccs_inbound_sender', __('The sender address is missing or invalid.', 'helpcenter-communication-suite'), array('status' => 422));
        }
        if (count($parsed['attachments']) > self::MAX_ATTACHMENTS) {
            self::log_event('attachment_validation', 'rejected', 'too_many_attachments', 'Inbound message exceeded the attachment count limit.', '', $from, (string) $inbox['email_address'], (int) $inbox['inbox_id'], 0, 0, count($parsed['attachments']));
            return new WP_Error('hccs_inbound_attachments', __('This email contains too many attachments.', 'helpcenter-communication-suite'), array('status' => 413));
        }

        $message_id = self::normalize_message_id($headers['message-id'] ?? '');
        if ($message_id === '') $message_id = '<' . hash('sha256', $raw) . '@hccs.local>';
        $sender_authentication = self::cloudflare_authentication_results($raw);
        self::log_cloudflare_authentication($sender_authentication, $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id']);
        if ($message_id !== '') {
            global $wpdb;
            $duplicate = $wpdb->get_var($wpdb->prepare(
                "SELECT message_id FROM {$wpdb->prefix}hccs_messages WHERE provider_message_id=%s LIMIT 1",
                $message_id
            ));
            if ($duplicate) {
                self::log_event('deduplication', 'duplicate', 'provider_message_id_exists', 'A message with this provider Message-ID was already stored.', $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id'], 0, (int) $duplicate);
                return new WP_REST_Response(array('accepted' => true, 'duplicate' => true, 'message_id' => (int) $duplicate), 200);
            }
        }

        $subject = sanitize_text_field(self::decode_header($headers['subject'] ?? ''));
        $text_body = (string) $parsed['text'];
        $html_body = (string) $parsed['html'];
        if ($text_body === '' && $html_body !== '') {
            $text_body = wp_strip_all_tags($html_body);
        }
        if ($text_body === '' && $html_body === '') {
            self::log_event('body_validation', 'rejected', 'empty_body', 'No readable text or HTML body was extracted.', $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id']);
            return new WP_Error('hccs_inbound_empty', __('The email contains no readable message body.', 'helpcenter-communication-suite'), array('status' => 422));
        }

        $references = self::message_id_tokens(($headers['references'] ?? '') . ' ' . ($headers['in-reply-to'] ?? ''));
        $thread_id = self::match_thread((int) $inbox['inbox_id'], $from, $subject, $references);
        $customer_name = self::display_name($headers['from'] ?? '', $from);
        $stored_files = self::store_attachments($parsed['attachments']);
        if (is_wp_error($stored_files)) {
            self::log_event('attachment_storage', 'failed', $stored_files->get_error_code(), $stored_files->get_error_message(), $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id'], 0, 0, count($parsed['attachments']));
            return $stored_files;
        }

        global $wpdb;
        $threads = $wpdb->prefix . 'hccs_threads';
        $messages = $wpdb->prefix . 'hccs_messages';
        $attachments = $wpdb->prefix . 'hccs_attachments';
        $now = current_time('mysql', true);
        $created_thread = false;

        $wpdb->query('START TRANSACTION');
        if ($thread_id) {
            $thread = $wpdb->get_row($wpdb->prepare(
                "SELECT thread_id, status FROM {$threads} WHERE thread_id=%d AND inbox_id=%d FOR UPDATE",
                $thread_id, (int) $inbox['inbox_id']
            ), ARRAY_A);
            $owner = $thread_id ? $wpdb->get_var($wpdb->prepare("SELECT customer_email FROM {$threads} WHERE thread_id=%d", $thread_id)) : '';
            if (!$thread || in_array($thread['status'], array('closed','archived'), true) || strcasecmp((string) $owner, $from) !== 0) {
                $thread_id = 0;
            }
        }
        if (!$thread_id) {
            $insert_thread = $wpdb->insert($threads, array(
                'provider_thread_key' => null,
                'customer_email' => $from,
                'customer_name' => $customer_name,
                'subject' => $subject,
                'inbox_id' => (int) $inbox['inbox_id'],
                'assigned_user_id' => null,
                'assigned_team_id' => null,
                'status' => 'open',
                'priority' => 'normal',
                'last_message_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ), array('%s','%s','%s','%s','%d','%d','%d','%s','%s','%s','%s','%s'));
            if (!$insert_thread) {
                $wpdb->query('ROLLBACK');
                self::delete_stored_files($stored_files);
                self::log_event('thread_persistence', 'failed', 'thread_insert_failed', 'Could not create the conversation row.', $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id']);
                return new WP_Error('hccs_inbound_thread', __('Could not create the email conversation.', 'helpcenter-communication-suite'), array('status' => 500));
            }
            $thread_id = (int) $wpdb->insert_id;
            $created_thread = true;
        }

        $in_reply_to = self::normalize_message_id($headers['in-reply-to'] ?? '');
        $insert_message = $wpdb->insert($messages, array(
            'thread_id' => $thread_id,
            'provider_message_id' => $message_id !== '' ? $message_id : null,
            'in_reply_to' => $in_reply_to !== '' ? $in_reply_to : null,
            'references_header' => sanitize_textarea_field($headers['references'] ?? ''),
            'sender_email' => $from,
            'recipient_email' => $inbox['email_address'],
            'subject' => $subject,
            'text_body' => $text_body,
            'html_body' => $html_body !== '' ? $html_body : null,
            'direction' => 'inbound',
            'visibility' => 'customer',
            'delivery_status' => 'received',
            'actor_user_id' => null,
            'created_at' => $now,
        ), array('%d','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%d','%s'));
        if (!$insert_message) {
            $wpdb->query('ROLLBACK');
            self::delete_stored_files($stored_files);
            if ($message_id !== '') {
                $duplicate = $wpdb->get_var($wpdb->prepare("SELECT message_id FROM {$messages} WHERE provider_message_id=%s", $message_id));
                if ($duplicate) {
                    self::log_event('deduplication', 'duplicate', 'concurrent_duplicate_detected', 'A concurrent inbound request stored this provider Message-ID first.', $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id'], 0, (int) $duplicate);
                    return new WP_REST_Response(array('accepted' => true, 'duplicate' => true, 'message_id' => (int) $duplicate), 200);
                }
            }
            self::log_event('message_persistence', 'failed', 'message_insert_failed', 'Could not persist the inbound message row.', $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id'], (int) $thread_id);
            return new WP_Error('hccs_inbound_message', __('Could not save the incoming email message.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $new_message_id = (int) $wpdb->insert_id;
        $attachment_ids = array();
        foreach ($stored_files as $file) {
            $saved = $wpdb->insert($attachments, array(
                'message_id' => $new_message_id,
                'object_key' => $file['key'],
                'file_name' => $file['name'],
                'mime_type' => $file['mime'],
                'file_size' => $file['size'],
                'scan_status' => 'pending',
                'created_at' => $now,
            ), array('%d','%s','%s','%s','%d','%s','%s'));
            if (!$saved) {
                $wpdb->query('ROLLBACK');
                self::delete_stored_files($stored_files);
                self::log_event('attachment_persistence', 'failed', 'attachment_metadata_insert_failed', 'Could not persist attachment metadata.', $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id'], (int) $thread_id, (int) $new_message_id, count($stored_files));
                return new WP_Error('hccs_inbound_attachment', __('The email attachment metadata could not be saved.', 'helpcenter-communication-suite'), array('status' => 500));
            }
            $attachment_ids[] = (int) $wpdb->insert_id;
        }
        $thread_updated = $wpdb->update($threads, array('last_message_at' => $now, 'updated_at' => $now), array('thread_id' => $thread_id), array('%s','%s'), array('%d'));
        if ($thread_updated === false) {
            $wpdb->query('ROLLBACK');
            self::delete_stored_files($stored_files);
            self::log_event('thread_persistence', 'failed', 'thread_update_failed', 'Could not update thread activity timestamp.', $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id'], (int) $thread_id, (int) $new_message_id);
            return new WP_Error('hccs_inbound_thread_update', __('The conversation could not be updated after receiving the message.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $wpdb->query('COMMIT');

        self::log_event('persistence', 'accepted', 'message_stored', 'Inbound message and attachment metadata committed successfully.', $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id'], (int) $thread_id, (int) $new_message_id, count($stored_files));
        HCCS_Inboxes::audit('message.received', 'message', $new_message_id, array('thread_id' => $thread_id, 'inbox_id' => (int) $inbox['inbox_id'], 'attachment_count' => count($stored_files)));
        // Retry assignment after each inbound message so a previously unassigned
        // thread can be picked up when an agent later becomes available.
        $assignment = HCCS_Teams::assign_thread((int) $thread_id);
        if (is_wp_error($assignment)) {
            self::log_event('assignment', 'failed', $assignment->get_error_code(), $assignment->get_error_message(), $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id'], (int) $thread_id, (int) $new_message_id, count($stored_files));
        } else {
            $assignment_reason = !empty($assignment['assigned']) ? 'assigned' : sanitize_key((string) ($assignment['reason'] ?? 'not_assigned'));
            $assignment_outcome = !empty($assignment['assigned']) ? 'assigned' : ($assignment_reason === 'already_assigned' ? 'skipped' : 'unassigned');
            self::log_event('assignment', $assignment_outcome, $assignment_reason, !empty($assignment['assigned']) ? 'Conversation assigned to an eligible agent.' : ($assignment_outcome === 'skipped' ? 'Conversation already had an assignee.' : 'Conversation was stored but automatic assignment did not occur.'), $message_id, $from, (string) $inbox['email_address'], (int) $inbox['inbox_id'], (int) $thread_id, (int) $new_message_id, count($stored_files));
        }
        if (!$created_thread) HCCS_Thread_Notifications::customer_reply((int) $thread_id);
        foreach ($attachment_ids as $attachment_id) {
            do_action('hccs_attachment_received', $attachment_id);
        }
        do_action('hccs_inbound_message_received', $new_message_id, $thread_id);
        return new WP_REST_Response(array(
            'accepted' => true,
            'duplicate' => false,
            'thread_id' => $thread_id,
            'message_id' => $new_message_id,
            'new_thread' => $created_thread,
            'attachment_count' => count($stored_files),
        ), 201);
    }

    private static function log_event(string $stage, string $outcome, string $reason, string $detail, string $provider_message_id = '', string $sender = '', string $recipient = '', int $inbox_id = 0, int $thread_id = 0, int $message_id = 0, int $attachment_count = 0): void {
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_inbound_events';
        $wpdb->insert($table, array(
            'request_id' => self::$request_id !== '' ? self::$request_id : wp_generate_uuid4(),
            'stage' => sanitize_key($stage),
            'outcome' => sanitize_key($outcome),
            'reason_code' => sanitize_key($reason),
            'detail_message' => substr(sanitize_text_field($detail), 0, 255),
            // RFC 5322 Message-IDs use angle brackets; sanitize_text_field() treats
            // them as HTML and strips them, breaking correlation with the stored message.
            'provider_message_id' => $provider_message_id !== '' ? substr((string) preg_replace('/[\x00-\x20\x7f]/', '', $provider_message_id), 0, 255) : null,
            'sender_email' => is_email($sender) ? strtolower($sender) : '',
            'recipient_email' => is_email($recipient) ? strtolower($recipient) : '',
            'inbox_id' => $inbox_id ?: null,
            'thread_id' => $thread_id ?: null,
            'message_id' => $message_id ?: null,
            'attachment_count' => max(0, $attachment_count),
            'created_at' => current_time('mysql', true),
        ));
    }

    /**
     * Read only the first Authentication-Results field from the original RFC 5322
     * header block. Cloudflare prepends its own result when it is the receiving MX.
     * Later fields are sender-controlled and must never be used as a fallback.
     */
    private static function cloudflare_authentication_results(string $raw): array {
        if (!preg_match("/\\A(.*?)(?:\\r?\\n\\r?\\n)/s", $raw, $header_match)) {
            return array('status' => 'unavailable', 'reason' => 'authentication_results_missing', 'spf' => 'unknown', 'dkim' => 'unknown', 'dmarc' => 'unknown');
        }

        $lines = preg_split("/\\r\\n|\\n|\\r/", $header_match[1]);
        $unfolded = array();
        foreach ((array) $lines as $line) {
            $line = (string) $line;
            if (($line !== '') && ($line[0] === ' ' || $line[0] === "\t") && $unfolded) {
                $last = array_key_last($unfolded);
                $unfolded[$last] .= ' ' . trim($line);
            } else {
                $unfolded[] = $line;
            }
        }

        $first_value = null;
        foreach ($unfolded as $line) {
            $separator = strpos($line, ':');
            if ($separator === false) continue;
            $name = trim(substr($line, 0, $separator));
            if (strcasecmp($name, 'Authentication-Results') !== 0) continue;
            $first_value = trim(substr($line, $separator + 1));
            break;
        }

        if ($first_value === null || $first_value === '') {
            return array('status' => 'unavailable', 'reason' => 'authentication_results_missing', 'spf' => 'unknown', 'dkim' => 'unknown', 'dmarc' => 'unknown');
        }
        $semicolon = strpos($first_value, ';');
        if ($semicolon === false) {
            return array('status' => 'untrusted', 'reason' => 'first_auth_results_malformed', 'spf' => 'unknown', 'dkim' => 'unknown', 'dmarc' => 'unknown');
        }

        $authserv_id = trim(substr($first_value, 0, $semicolon));
        if (!preg_match('/^mx\\.cloudflare\\.net(?:\\s+[0-9]+)?$/i', $authserv_id)) {
            return array('status' => 'untrusted', 'reason' => 'first_auth_results_not_cloudflare', 'spf' => 'unknown', 'dkim' => 'unknown', 'dmarc' => 'unknown');
        }

        $values = array('spf' => array(), 'dkim' => array(), 'dmarc' => array());
        $result_text = substr($first_value, $semicolon + 1);
        if (preg_match_all('/(?:^|;)\\s*(spf|dkim|dmarc)\\s*=\\s*(pass|fail|softfail|neutral|none|temperror|permerror)\\b/i', $result_text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $method = strtolower($match[1]);
                $values[$method][] = strtolower($match[2]);
            }
        }

        $selected = array();
        foreach ($values as $method => $method_values) {
            // When several DKIM signatures or SPF identities are present, retain
            // a passing result if any authenticated identity passed. DMARC remains
            // the alignment verdict for the visible From domain.
            $selected[$method] = 'unknown';
            foreach (array('pass', 'fail', 'softfail', 'temperror', 'permerror', 'neutral', 'none') as $candidate) {
                if (in_array($candidate, $method_values, true)) {
                    $selected[$method] = $candidate;
                    break;
                }
            }
        }

        return array(
            'status' => 'trusted',
            'reason' => 'cloudflare_auth_results_trusted',
            'authserv_id' => 'mx.cloudflare.net',
            'spf' => $selected['spf'],
            'dkim' => $selected['dkim'],
            'dmarc' => $selected['dmarc'],
        );
    }

    private static function log_cloudflare_authentication(array $result, string $message_id, string $sender, string $recipient, int $inbox_id): void {
        if (($result['status'] ?? '') === 'trusted') {
            $dmarc = (string) ($result['dmarc'] ?? 'unknown');
            if ($dmarc === 'pass') {
                $outcome = 'passed';
                $reason = 'cloudflare_dmarc_pass';
            } elseif ($dmarc === 'fail') {
                $outcome = 'failed';
                $reason = 'cloudflare_dmarc_fail';
            } else {
                $outcome = 'incomplete';
                $reason = 'cloudflare_dmarc_unavailable';
            }
            $detail = sprintf(
                'First Authentication-Results trusted from mx.cloudflare.net: SPF %s, DKIM %s, DMARC %s. Cloudflare applies sender policy.',
                (string) ($result['spf'] ?? 'unknown'),
                (string) ($result['dkim'] ?? 'unknown'),
                $dmarc
            );
        } elseif (($result['status'] ?? '') === 'untrusted') {
            $outcome = 'unavailable';
            $reason = (string) ($result['reason'] ?? 'first_auth_results_untrusted');
            $detail = 'The first Authentication-Results field was malformed or not from Cloudflare; later duplicate fields were ignored.';
        } else {
            $outcome = 'unavailable';
            $reason = 'authentication_results_missing';
            $detail = 'No usable first Authentication-Results field was present in the original message headers.';
        }

        self::log_event('sender_authentication', $outcome, $reason, $detail, $message_id, $sender, $recipient, $inbox_id);
    }

    private static function parse_entity(string $raw, int $depth) {
        self::$parsed_parts++;
        if (self::$parsed_parts > 100) return new WP_Error('hccs_mime_parts', __('The email contains too many MIME parts.', 'helpcenter-communication-suite'), array('status' => 413));
        if ($depth > 8) return new WP_Error('hccs_mime_depth', __('The email MIME structure is too deeply nested.', 'helpcenter-communication-suite'), array('status' => 422));
        $parts = preg_split("/\r?\n\r?\n/", $raw, 2);
        if (count($parts) !== 2) return new WP_Error('hccs_mime_headers', __('The email has invalid MIME headers.', 'helpcenter-communication-suite'), array('status' => 422));
        $headers = self::parse_headers($parts[0]);
        $body = $parts[1];
        $content_type = $headers['content-type'] ?? 'text/plain';
        $type = strtolower(trim(strtok($content_type, ';')));
        $boundary = '';
        if (preg_match('/boundary\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $content_type, $m)) $boundary = $m[1] !== '' ? $m[1] : $m[2];
        if (str_starts_with($type, 'multipart/') && $boundary !== '') {
            $result = array('headers' => $headers, 'text' => '', 'html' => '', 'attachments' => array());
            $segments = explode('--' . $boundary, $body);
            foreach ($segments as $segment) {
                $segment = trim($segment, "\r\n-");
                if ($segment === '') continue;
                $child = self::parse_entity($segment, $depth + 1);
                if (is_wp_error($child)) return $child;
                $result['text'] .= $child['text'];
                $result['html'] .= $child['html'];
                $result['attachments'] = array_merge($result['attachments'], $child['attachments']);
            }
            return $result;
        }

        $transfer = strtolower(trim($headers['content-transfer-encoding'] ?? ''));
        if ($transfer === 'base64') $decoded = base64_decode(preg_replace('/\s+/', '', $body), true);
        elseif ($transfer === 'quoted-printable') $decoded = quoted_printable_decode($body);
        else $decoded = $body;
        if ($decoded === false) return new WP_Error('hccs_mime_encoding', __('The email contains an invalid transfer encoding.', 'helpcenter-communication-suite'), array('status' => 422));
        $disposition = strtolower($headers['content-disposition'] ?? '');
        $filename = '';
        if (preg_match('/filename\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $disposition . ';' . ($headers['content-type'] ?? ''), $m)) $filename = self::decode_header($m[1] !== '' ? $m[1] : $m[2]);
        if ($filename !== '' || str_starts_with($disposition, 'attachment')) {
            return array('headers' => $headers, 'text' => '', 'html' => '', 'attachments' => array(array(
                'name' => $filename !== '' ? $filename : 'attachment.bin',
                'mime' => sanitize_mime_type($type),
                'data' => $decoded,
            )));
        }
        if ($type === 'text/html') return array('headers' => $headers, 'text' => '', 'html' => (string) $decoded, 'attachments' => array());
        if ($type === 'text/plain') return array('headers' => $headers, 'text' => (string) $decoded, 'html' => '', 'attachments' => array());
        return array('headers' => $headers, 'text' => '', 'html' => '', 'attachments' => array());
    }

    private static function parse_headers(string $raw): array {
        $raw = preg_replace("/\r?\n[ \t]+/", ' ', $raw);
        $headers = array();
        foreach (preg_split("/\r?\n/", $raw) as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) continue;
            $key = strtolower(trim(substr($line, 0, $pos)));
            if ($key === '' || !preg_match('/^[a-z0-9-]+$/', $key)) continue;
            $value = trim(substr($line, $pos + 1));
            $headers[$key] = isset($headers[$key]) ? $headers[$key] . ', ' . $value : $value;
        }
        return $headers;
    }

    private static function decode_header(string $value): string {
        if (function_exists('iconv_mime_decode')) {
            $decoded = iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if ($decoded !== false) return $decoded;
        }
        return $value;
    }

    private static function addresses(string $value): array {
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value, $matches);
        return array_map('strtolower', array_unique($matches[0] ?? array()));
    }

    private static function first_address(string $value): string {
        $addresses = self::addresses($value);
        return $addresses[0] ?? '';
    }

    private static function find_receiving_inbox(array $recipients): ?array {
        foreach ($recipients as $recipient) {
            $rows = HCCS_Inboxes::all();
            foreach ($rows as $inbox) {
                if (!empty($inbox['receiving_enabled']) && $inbox['status'] === 'active' && strcasecmp($inbox['email_address'], $recipient) === 0) return $inbox;
            }
        }
        return null;
    }

    private static function normalize_message_id(string $value): string {
        if (preg_match('/<[^<>\s]+>/', $value, $m)) return substr($m[0], 0, 255);
        $value = trim($value);
        return $value !== '' ? substr($value, 0, 255) : '';
    }

    private static function message_id_tokens(string $value): array {
        preg_match_all('/<[^<>\s]+>/', $value, $matches);
        return array_values(array_unique(array_slice($matches[0] ?? array(), -20)));
    }

    private static function match_thread(int $inbox_id, string $sender, string $subject, array $references): int {
        global $wpdb;
        $messages = $wpdb->prefix . 'hccs_messages';
        $threads = $wpdb->prefix . 'hccs_threads';
        foreach (array_reverse($references) as $reference) {
            $id = $wpdb->get_var($wpdb->prepare(
                "SELECT m.thread_id FROM {$messages} m INNER JOIN {$threads} t ON t.thread_id=m.thread_id
                 WHERE m.provider_message_id=%s AND t.inbox_id=%d LIMIT 1",
                $reference, $inbox_id
            ));
            if ($id) return (int) $id;
        }
        $normalized = preg_replace('/^(\s*(re|fw|fwd)\s*:\s*)+/i', '', trim($subject));
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT thread_id FROM {$threads}
             WHERE inbox_id=%d AND customer_email=%s AND status NOT IN ('closed','archived')
               AND LOWER(TRIM(subject))=LOWER(TRIM(%s))
             ORDER BY last_message_at DESC, thread_id DESC LIMIT 1",
            $inbox_id, $sender, $normalized
        ));
    }

    private static function display_name(string $from, string $email): string {
        $name = trim(str_replace(array('<' . $email . '>', '"' , "'"), '', $from));
        return sanitize_text_field(self::decode_header($name));
    }

    private static function store_attachments(array $files) {
        if (!$files) return array();
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) return new WP_Error('hccs_attachment_storage', __('Private attachment storage is unavailable.', 'helpcenter-communication-suite'), array('status' => 500));
        $dir = trailingslashit($upload['basedir']) . 'hccs-private';
        if (!wp_mkdir_p($dir) || !is_dir($dir) || !is_writable($dir)) {
            return new WP_Error('hccs_attachment_storage', __('Could not create writable private attachment storage.', 'helpcenter-communication-suite'), array('status' => 500));
        }

        // Keep a directory index and Apache deny rule in place. Stored objects
        // are encrypted regardless; web-server access must never be relied on
        // as the confidentiality boundary.
        $index = $dir . '/index.php';
        $deny = $dir . '/.htaccess';
        if ((!file_exists($index) && file_put_contents($index, "<?php\\n// Silence is golden.\\n", LOCK_EX) === false)
            || (!file_exists($deny) && file_put_contents($deny, "Deny from all\\n", LOCK_EX) === false)) {
            return new WP_Error('hccs_attachment_storage', __('Could not protect private attachment storage.', 'helpcenter-communication-suite'), array('status' => 500));
        }

        $stored = array();
        foreach ($files as $file) {
            if (!is_array($file) || !isset($file['data'], $file['name'], $file['mime'])) {
                self::delete_stored_files($stored);
                return new WP_Error('hccs_attachment_invalid', __('An email attachment was malformed.', 'helpcenter-communication-suite'), array('status' => 422));
            }
            $data = (string) $file['data'];
            if (strlen($data) > 10485760) {
                self::delete_stored_files($stored);
                return new WP_Error('hccs_attachment_size', __('An individual attachment exceeds the 10 MB limit.', 'helpcenter-communication-suite'), array('status' => 413));
            }
            if (!defined('HCCS_ATTACHMENT_ENCRYPTION_KEY') || !is_string(HCCS_ATTACHMENT_ENCRYPTION_KEY) || strlen(HCCS_ATTACHMENT_ENCRYPTION_KEY) < 32) {
                self::delete_stored_files($stored);
                return new WP_Error('hccs_attachment_key_missing', __('Configure a stable HCCS_ATTACHMENT_ENCRYPTION_KEY of at least 32 characters in wp-config.php before receiving attachments.', 'helpcenter-communication-suite'), array('status' => 503));
            }
            if (!function_exists('openssl_encrypt')) {
                self::delete_stored_files($stored);
                return new WP_Error('hccs_attachment_crypto', __('Secure attachment encryption is unavailable on this server.', 'helpcenter-communication-suite'), array('status' => 503));
            }

            try {
                $nonce = random_bytes(12);
                $random_name = bin2hex(random_bytes(16));
            } catch (Throwable $error) {
                self::delete_stored_files($stored);
                return new WP_Error('hccs_attachment_crypto', __('Secure random generation is unavailable for attachment storage.', 'helpcenter-communication-suite'), array('status' => 503));
            }
            $tag = '';
            $key_material = hash('sha256', HCCS_ATTACHMENT_ENCRYPTION_KEY, true);
            $ciphertext = openssl_encrypt($data, 'aes-256-gcm', $key_material, OPENSSL_RAW_DATA, $nonce, $tag);
            if ($ciphertext === false || strlen($tag) !== 16) {
                self::delete_stored_files($stored);
                return new WP_Error('hccs_attachment_crypto', __('Could not encrypt an email attachment.', 'helpcenter-communication-suite'), array('status' => 500));
            }

            $key = $random_name . '.enc';
            $path = trailingslashit($dir) . $key;
            $temp_path = $path . '.tmp';
            $encrypted = "HCCS1" . $nonce . $tag . $ciphertext;
            $handle = @fopen($temp_path, 'xb');
            if (!$handle) {
                self::delete_stored_files($stored);
                return new WP_Error('hccs_attachment_storage', __('Could not create a private temporary attachment file.', 'helpcenter-communication-suite'), array('status' => 500));
            }

            $length = strlen($encrypted);
            $written = 0;
            $write_ok = true;
            while ($written < $length) {
                $count = @fwrite($handle, substr($encrypted, $written));
                if (!is_int($count) || $count < 1) {
                    $write_ok = false;
                    break;
                }
                $written += $count;
            }
            if ($write_ok && function_exists('fflush')) $write_ok = fflush($handle);
            fclose($handle);

            if (!$write_ok || $written !== $length || !@chmod($temp_path, 0600) || !@rename($temp_path, $path)) {
                if (is_file($temp_path)) wp_delete_file($temp_path);
                if (is_file($path)) wp_delete_file($path);
                self::delete_stored_files($stored);
                return new WP_Error('hccs_attachment_storage', __('The encrypted attachment could not be written completely and safely.', 'helpcenter-communication-suite'), array('status' => 500));
            }

            $stored[] = array(
                'key' => 'local:enc1:' . $key,
                'path' => $path,
                'name' => sanitize_file_name((string) $file['name']),
                'mime' => sanitize_mime_type((string) $file['mime']) ?: 'application/octet-stream',
                'size' => strlen($data),
            );
        }
        return $stored;
    }

    private static function delete_stored_files(array $files): void {
        foreach ($files as $file) if (!empty($file['path']) && is_file($file['path'])) wp_delete_file($file['path']);
    }
}

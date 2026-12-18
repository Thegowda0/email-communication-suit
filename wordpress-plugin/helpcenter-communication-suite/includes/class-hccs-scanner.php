<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Fail-closed attachment scanning coordinator.
 *
 * A separately installed security integration registers the
 * hccs_scan_attachment filter and returns exactly "clean", "quarantined",
 * or "pending". The filter receives plaintext bytes only inside PHP and
 * must not expose them to a browser or log them.
 */
final class HCCS_Scanner {
    public static function init(): void {
        add_action('hccs_attachment_received', array(__CLASS__, 'audit_customer_upload'), 1, 3);
        add_action('hccs_internal_attachment_received', array(__CLASS__, 'audit_internal_upload'), 1, 3);
        add_action('hccs_attachment_received', array(__CLASS__, 'schedule'), 10, 3);
        add_action('hccs_internal_attachment_received', array(__CLASS__, 'schedule'), 10, 3);
        add_action('hccs_scan_pending_attachments', array(__CLASS__, 'process_batch'));
        add_action('hccs_scan_stale_recovery', array(__CLASS__, 'process_batch'));
        if (self::clamav_configured()) {
            add_filter('hccs_scan_attachment', array(__CLASS__, 'clamav_scan'), 5, 3);
        }
    }

    public static function clamav_configured(): bool {
        if (!defined('HCCS_CLAMAV_SOCKET') || !is_string(HCCS_CLAMAV_SOCKET)) return false;
        $socket = HCCS_CLAMAV_SOCKET;
        return $socket !== '' && (
            strpos($socket, '/run/clamav/') === 0 ||
            strpos($socket, '/var/run/clamav/') === 0
        ) && function_exists('stream_socket_client');
    }

    /**
     * ClamAV daemon INSTREAM adapter. Files are sent over a local Unix socket;
     * no customer attachment is sent to a remote scanning provider.
     */
    public static function clamav_scan($status, string $bytes, array $metadata) {
        if (!self::clamav_configured()) return 'pending';
        $timeout = defined('HCCS_CLAMAV_TIMEOUT') ? absint(HCCS_CLAMAV_TIMEOUT) : 15;
        $timeout = max(3, min(60, $timeout));
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            'unix://' . HCCS_CLAMAV_SOCKET,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT
        );
        if (!is_resource($socket)) return 'pending';
        stream_set_timeout($socket, $timeout);
        stream_set_blocking($socket, true);
        $command = "zINSTREAM\0";
        if (!self::write_all($socket, $command)) {
            fclose($socket);
            return 'pending';
        }
        $length = strlen($bytes);
        $offset = 0;
        $chunk_size = 1024 * 1024;
        while ($offset < $length) {
            $chunk = substr($bytes, $offset, $chunk_size);
            $frame = pack('N', strlen($chunk)) . $chunk;
            if (!self::write_all($socket, $frame)) {
                fclose($socket);
                return 'pending';
            }
            $offset += strlen($chunk);
        }
        if (!self::write_all($socket, pack('N', 0))) {
            fclose($socket);
            return 'pending';
        }
        $response = fgets($socket, 4096);
        $meta = stream_get_meta_data($socket);
        fclose($socket);
        if (!is_string($response) || !empty($meta['timed_out'])) return 'pending';
        $response = trim($response);
        if (preg_match('/^stream: OK$/i', $response)) return 'clean';
        if (preg_match('/^stream: .* FOUND$/i', $response)) return 'quarantined';
        return 'pending';
    }

    private static function write_all($socket, string $data): bool {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $count = @fwrite($socket, substr($data, $written));
            if (!is_int($count) || $count < 1) return false;
            $written += $count;
        }
        return true;
    }

    public static function audit_customer_upload($attachment_id = 0, $context_id = 0, $message_id = 0): void {
        $attachment_id = absint($attachment_id);
        if ($attachment_id < 1) return;
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT file_name,file_size FROM {$wpdb->prefix}hccs_attachments WHERE attachment_id=%d",
            $attachment_id
        ), ARRAY_A);
        if (!$row) return;
        HCCS_Inboxes::audit('attachment.upload_received', 'attachment', $attachment_id, array(
            'file_name' => sanitize_file_name((string)$row['file_name']),
            'file_size' => (int)$row['file_size'],
            'source' => 'customer_email',
        ));
    }

    public static function audit_internal_upload($attachment_id = 0, $context_id = 0, $message_id = 0): void {
        $attachment_id = absint($attachment_id);
        if ($attachment_id < 1) return;
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT file_name,file_size FROM {$wpdb->prefix}hccs_internal_attachments WHERE attachment_id=%d",
            $attachment_id
        ), ARRAY_A);
        if (!$row) return;
        HCCS_Inboxes::audit('internal_attachment.upload_received', 'internal_attachment', $attachment_id, array(
            'file_name' => sanitize_file_name((string)$row['file_name']),
            'file_size' => (int)$row['file_size'],
            'source' => 'internal_message',
        ));
    }

    public static function schedule($attachment_id = 0, $context_id = 0, $message_id = 0): void {
        if (!wp_next_scheduled('hccs_scan_pending_attachments')) {
            wp_schedule_single_event(time() + 5, 'hccs_scan_pending_attachments');
        }
    }

    public static function request_rescan(int $attachment_id, string $kind): bool {
        if ($attachment_id < 1 || !in_array($kind, array('customer', 'internal'), true)) return false;
        $updated = $kind === 'customer'
            ? HCCS_Attachments::set_scan_status($attachment_id, 'pending')
            : HCCS_Attachments::set_internal_scan_status($attachment_id, 'pending');
        if (!$updated) return false;
        HCCS_Inboxes::audit(
            $kind === 'customer' ? 'attachment.rescan_requested' : 'internal_attachment.rescan_requested',
            $kind === 'customer' ? 'attachment' : 'internal_attachment',
            $attachment_id,
            array('requested_by' => get_current_user_id() ?: 0)
        );
        self::schedule($attachment_id);
        return true;
    }

    public static function process_batch(): void {
        // Without a configured scanner, keep every file pending and fail closed.
        if (!has_filter('hccs_scan_attachment')) return;
        global $wpdb;
        $limit = 10;
        $stale = gmdate('Y-m-d H:i:s', time() - 600);
        $customer = $wpdb->get_results($wpdb->prepare(
            "SELECT attachment_id,'customer' AS attachment_kind,file_name,mime_type,file_size
             FROM {$wpdb->prefix}hccs_attachments
             WHERE (scan_status='pending' AND scan_attempts < 10)
                OR (scan_status='scanning' AND scan_started_at IS NOT NULL AND scan_started_at < %s)
             ORDER BY attachment_id ASC LIMIT %d", $stale, $limit
        ), ARRAY_A);
        $remaining = max(0, $limit - count($customer));
        $internal = $remaining ? $wpdb->get_results($wpdb->prepare(
            "SELECT attachment_id,'internal' AS attachment_kind,file_name,mime_type,file_size
             FROM {$wpdb->prefix}hccs_internal_attachments
             WHERE (scan_status='pending' AND scan_attempts < 10)
                OR (scan_status='scanning' AND scan_started_at IS NOT NULL AND scan_started_at < %s)
             ORDER BY attachment_id ASC LIMIT %d", $stale, $remaining
        ), ARRAY_A) : array();
        $items = array_merge($customer ?: array(), $internal ?: array());
        if ($items && !wp_next_scheduled('hccs_scan_stale_recovery')) {
            // Independent watchdog survives a worker process dying mid-scan.
            wp_schedule_single_event(time() + 660, 'hccs_scan_stale_recovery');
        }
        foreach ($items as $item) self::scan_one($item);

        // Recoverable scanner failures are retried at a controlled interval.
        // Ten attempts are automatic; a supervisor can explicitly request a
        // rescan afterwards. Quarantined/clean records are never selected.
        $pending_customer = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_attachments WHERE scan_status='pending' AND scan_attempts < 10"
        );
        $pending_internal = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_internal_attachments WHERE scan_status='pending' AND scan_attempts < 10"
        );
        if (($pending_customer + $pending_internal) > 0 && !wp_next_scheduled('hccs_scan_pending_attachments')) {
            wp_schedule_single_event(time() + 60, 'hccs_scan_pending_attachments');
        }
        if (count($items) === $limit && !wp_next_scheduled('hccs_scan_pending_attachments')) {
            wp_schedule_single_event(time() + 10, 'hccs_scan_pending_attachments');
        }
    }

    private static function scan_one(array $item): void {
        $id = (int) $item['attachment_id'];
        $kind = (string) $item['attachment_kind'];
        if (!HCCS_Attachments::claim_for_scan($id, $kind)) return;

        $data = $kind === 'customer'
            ? HCCS_Attachments::read_for_scanner($id)
            : HCCS_Attachments::read_internal_for_scanner($id);
        if (is_wp_error($data)) {
            HCCS_Attachments::finish_scan($id, $kind, 'pending', $data->get_error_code());
            HCCS_Inboxes::audit(
                $kind === 'customer' ? 'attachment.scan_unavailable' : 'internal_attachment.scan_unavailable',
                $kind === 'customer' ? 'attachment' : 'internal_attachment',
                $id,
                array('reason' => $data->get_error_code())
            );
            return;
        }

        HCCS_Inboxes::audit(
            $kind === 'customer' ? 'attachment.scan_started' : 'internal_attachment.scan_started',
            $kind === 'customer' ? 'attachment' : 'internal_attachment',
            $id,
            array('scanner' => self::clamav_configured() ? 'clamav_local' : 'configured_filter')
        );
        $metadata = array(
            'attachment_id' => $id,
            'kind' => $kind,
            'file_name' => sanitize_file_name((string) $item['file_name']),
            'mime_type' => sanitize_mime_type((string) $item['mime_type']),
            'file_size' => (int) $item['file_size'],
        );
        try {
            $result = apply_filters('hccs_scan_attachment', 'pending', (string) $data['data'], $metadata);
        } catch (Throwable $error) {
            HCCS_Attachments::finish_scan($id, $kind, 'pending', 'scanner_exception');
            HCCS_Inboxes::audit(
                $kind === 'customer' ? 'attachment.scan_unavailable' : 'internal_attachment.scan_unavailable',
                $kind === 'customer' ? 'attachment' : 'internal_attachment',
                $id,
                array('reason' => 'scanner_exception')
            );
            return;
        }

        if (!in_array($result, array('clean', 'quarantined', 'pending'), true)) {
            $result = 'pending';
            $error_code = 'invalid_scanner_result';
        } else {
            $error_code = $result === 'pending' ? 'scanner_pending' : '';
        }
        if (!HCCS_Attachments::finish_scan($id, $kind, $result, $error_code)) {
            HCCS_Inboxes::audit(
                $kind === 'customer' ? 'attachment.scan_unavailable' : 'internal_attachment.scan_unavailable',
                $kind === 'customer' ? 'attachment' : 'internal_attachment',
                $id,
                array('reason' => 'scan_state_update_failed')
            );
            return;
        }
        if ($result === 'pending') {
            HCCS_Inboxes::audit(
                $kind === 'customer' ? 'attachment.scan_unavailable' : 'internal_attachment.scan_unavailable',
                $kind === 'customer' ? 'attachment' : 'internal_attachment',
                $id,
                array('reason' => $error_code)
            );
            return;
        }
        if ($kind === 'customer') {
            HCCS_Inboxes::audit('attachment.scan_' . $result, 'attachment', $id, array('file_name' => $metadata['file_name']));
        } else {
            HCCS_Inboxes::audit('internal_attachment.scan_' . $result, 'internal_attachment', $id, array('file_name' => $metadata['file_name']));
        }
    }
}

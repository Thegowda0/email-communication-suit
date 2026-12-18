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
        add_action('hccs_attachment_received', array(__CLASS__, 'schedule'), 10, 3);
        add_action('hccs_internal_attachment_received', array(__CLASS__, 'schedule'), 10, 3);
        add_action('hccs_scan_pending_attachments', array(__CLASS__, 'process_batch'));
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
        self::schedule($attachment_id);
        return true;
    }

    public static function process_batch(): void {
        if (!has_filter('hccs_scan_attachment')) return;
        global $wpdb;
        $limit = 10;
        $customer = $wpdb->get_results($wpdb->prepare(
            "SELECT attachment_id,'customer' AS attachment_kind,file_name,mime_type,file_size
             FROM {$wpdb->prefix}hccs_attachments WHERE scan_status='pending'
             ORDER BY attachment_id ASC LIMIT %d", $limit
        ), ARRAY_A);
        $remaining = max(0, $limit - count($customer));
        $internal = $remaining ? $wpdb->get_results($wpdb->prepare(
            "SELECT attachment_id,'internal' AS attachment_kind,file_name,mime_type,file_size
             FROM {$wpdb->prefix}hccs_internal_attachments WHERE scan_status='pending'
             ORDER BY attachment_id ASC LIMIT %d", $remaining
        ), ARRAY_A) : array();
        $items = array_merge($customer ?: array(), $internal ?: array());
        foreach ($items as $item) self::scan_one($item);
        if (count($items) === $limit && !wp_next_scheduled('hccs_scan_pending_attachments')) {
            wp_schedule_single_event(time() + 10, 'hccs_scan_pending_attachments');
        }
    }

    private static function scan_one(array $item): void {
        $id = (int)$item['attachment_id'];
        $kind = (string)$item['attachment_kind'];
        $data = $kind === 'customer'
            ? HCCS_Attachments::read_for_scanner($id)
            : HCCS_Attachments::read_internal_for_scanner($id);
        if (is_wp_error($data)) return;
        $metadata = array(
            'attachment_id' => $id,
            'kind' => $kind,
            'file_name' => sanitize_file_name((string)$item['file_name']),
            'mime_type' => sanitize_mime_type((string)$item['mime_type']),
            'file_size' => (int)$item['file_size'],
        );
        $result = apply_filters('hccs_scan_attachment', 'pending', (string)$data['data'], $metadata);
        if (!in_array($result, array('clean', 'quarantined', 'pending'), true)) $result = 'pending';
        if ($kind === 'customer') HCCS_Attachments::set_scan_status($id, $result);
        else HCCS_Attachments::set_internal_scan_status($id, $result);
        if ($result === 'pending') return;
        if ($kind === 'customer') {
            HCCS_Inboxes::audit('attachment.scan_' . $result, 'attachment', $id, array('file_name' => $metadata['file_name']));
        } else {
            HCCS_Inboxes::audit('internal_attachment.scan_' . $result, 'internal_attachment', $id, array('file_name' => $metadata['file_name']));
        }
    }
}

<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Read-only operational diagnostics for the WordPress-owned Communication Suite.
 * This page reports local configuration and persisted activity; it does not
 * perform live provider requests or claim that external transports are working.
 */
final class HCCS_Health_Admin {
    public static function init(): void {
        add_action('admin_menu', array(__CLASS__, 'menu'));
    }

    public static function menu(): void {
        add_submenu_page(
            'hccs-home',
            __('System Health', 'helpcenter-communication-suite'),
            __('System Health', 'helpcenter-communication-suite'),
            'manage_options',
            'hccs-health',
            array(__CLASS__, 'render')
        );
    }

    private static function table_exists(string $table): bool {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    private static function count_where(string $table, string $where): ?int {
        global $wpdb;
        if (!self::table_exists($table)) return null;
        $value = $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE {$where}");
        return $value === null ? null : (int) $value;
    }

    private static function latest(string $table, string $column): string {
        global $wpdb;
        if (!self::table_exists($table)) return '';
        $value = $wpdb->get_var("SELECT MAX({$column}) FROM {$table}");
        return is_string($value) ? $value : '';
    }

    private static function item(string $label, string $state, string $detail): void {
        $colors = array(
            'good' => '#008a20',
            'warning' => '#996800',
            'bad' => '#b32d2e',
            'info' => '#646970',
        );
        $color = $colors[$state] ?? $colors['info'];
        echo '<tr><td><strong>' . esc_html($label) . '</strong></td><td><span style="font-weight:600;color:' . esc_attr($color) . '">' . esc_html(strtoupper($state)) . '</span></td><td>' . esc_html($detail) . '</td></tr>';
    }

    public static function render(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        }
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $outbox = $p . 'outbox';
        $threads = $p . 'threads';
        $messages = $p . 'messages';
        $attachments = $p . 'attachments';
        $delivery_events = $p . 'delivery_events';
        $next_outbox = wp_next_scheduled('hccs_process_outbox');
        $next_scan = wp_next_scheduled('hccs_scan_pending_attachments');
        $cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        $outbox_pending = self::count_where($outbox, "status='pending'");
        $outbox_failed = self::count_where($outbox, "status='failed'");
        $outbox_stale = self::count_where($outbox, "status='processing' AND locked_at IS NOT NULL AND locked_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE");
        $scan_pending = self::count_where($attachments, "scan_status='pending'");
        $scan_quarantined = self::count_where($attachments, "scan_status='quarantined'");
        $inbound_count = self::count_where($messages, "direction='inbound'");
        $inbound_last = self::latest($messages, 'created_at');
        $webhook_last = self::latest($delivery_events, 'received_at');
        $receiving_inboxes = self::count_where($p . 'inboxes', "status='active' AND receiving_enabled=1");
        $sending_inboxes = self::count_where($p . 'inboxes', "status='active' AND sending_enabled=1");
        $scanner_available = has_filter('hccs_scan_attachment') !== false;
        $clamav_configured = class_exists('HCCS_Scanner') && HCCS_Scanner::clamav_configured();

        echo '<div class="wrap"><h1>' . esc_html__('Communication Suite — System Health', 'helpcenter-communication-suite') . '</h1>';
        echo '<p>' . esc_html__('Read-only diagnostics for WordPress scheduling, queues, inbound configuration, delivery events and attachment scanning.', 'helpcenter-communication-suite') . '</p>';
        echo '<div class="notice notice-info"><p>' . esc_html__('Configuration checks and database activity are shown below. No live SMTP2GO, Cloudflare, webhook, or ClamAV connectivity test is performed by this page.', 'helpcenter-communication-suite') . '</p></div>';
        echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>' . esc_html__('Component', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('State', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Diagnostic', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';

        if ($cron_disabled) {
            self::item(__('WordPress cron', 'helpcenter-communication-suite'), 'bad', __('DISABLE_WP_CRON is enabled. Configure a real server cron to invoke wp-cron.php.', 'helpcenter-communication-suite'));
        } else {
            self::item(__('WordPress cron', 'helpcenter-communication-suite'), 'good', __('WordPress cron is not explicitly disabled. This does not prove scheduled events are executing.', 'helpcenter-communication-suite'));
        }
        self::item(__('Outbound worker schedule', 'helpcenter-communication-suite'), $next_outbox ? 'good' : 'bad', $next_outbox ? sprintf(__('Next scheduled run: %s UTC.', 'helpcenter-communication-suite'), gmdate('Y-m-d H:i:s', $next_outbox)) : __('No hccs_process_outbox event is scheduled.', 'helpcenter-communication-suite'));
        self::item(__('SMTP2GO API credential', 'helpcenter-communication-suite'), defined('HCCS_SMTP2GO_API_KEY') && is_string(HCCS_SMTP2GO_API_KEY) && HCCS_SMTP2GO_API_KEY !== '' ? 'good' : 'bad', defined('HCCS_SMTP2GO_API_KEY') && is_string(HCCS_SMTP2GO_API_KEY) && HCCS_SMTP2GO_API_KEY !== '' ? __('Credential constant is configured; provider connectivity and sender verification are not tested.', 'helpcenter-communication-suite') : __('HCCS_SMTP2GO_API_KEY is not configured in wp-config.php.', 'helpcenter-communication-suite'));
        self::item(__('Outbound queue', 'outbox_failed' === '' ? 'info' : (($outbox_failed ?? 0) > 0 || ($outbox_stale ?? 0) > 0 ? 'warning' : 'good'), sprintf(__('Pending: %1$s · Failed: %2$s · Processing locks older than 10 minutes: %3$s.', 'helpcenter-communication-suite'), $outbox_pending === null ? 'table unavailable' : number_format_i18n($outbox_pending), $outbox_failed === null ? 'table unavailable' : number_format_i18n($outbox_failed), $outbox_stale === null ? 'table unavailable' : number_format_i18n($outbox_stale)));
        self::item(__('Inbound webhook authentication', 'helpcenter-communication-suite'), defined('HCCS_INBOUND_WEBHOOK_SECRET') && is_string(HCCS_INBOUND_WEBHOOK_SECRET) && strlen(HCCS_INBOUND_WEBHOOK_SECRET) >= 32 ? 'good' : 'bad', defined('HCCS_INBOUND_WEBHOOK_SECRET') && is_string(HCCS_INBOUND_WEBHOOK_SECRET) && strlen(HCCS_INBOUND_WEBHOOK_SECRET) >= 32 ? __('Shared HMAC secret is configured. Cloudflare bridge delivery is not verified.', 'helpcenter-communication-suite') : __('HCCS_INBOUND_WEBHOOK_SECRET is missing or shorter than 32 characters.', 'helpcenter-communication-suite'));
        self::item(__('Active receiving inboxes', 'receiving_inboxes' === '' ? 'info' : (($receiving_inboxes ?? 0) > 0 ? 'good' : 'warning'), $receiving_inboxes === null ? __('Inbox table unavailable.', 'helpcenter-communication-suite') : sprintf(__('%s inbox(es) are enabled to receive.', 'helpcenter-communication-suite'), number_format_i18n($receiving_inboxes)));
        self::item(__('Inbound activity', 'info', sprintf(__('Stored inbound messages: %1$s · Latest message record: %2$s.', 'helpcenter-communication-suite'), $inbound_count === null ? 'table unavailable' : number_format_i18n($inbound_count), $inbound_last !== '' ? $inbound_last . ' UTC' : __('none recorded', 'helpcenter-communication-suite')));
        self::item(__('SMTP2GO webhook authentication', 'good' === '' ? 'info' : (defined('HCCS_SMTP2GO_WEBHOOK_TOKEN') && is_string(HCCS_SMTP2GO_WEBHOOK_TOKEN) && strlen(HCCS_SMTP2GO_WEBHOOK_TOKEN) >= 32 ? 'good' : 'warning'), defined('HCCS_SMTP2GO_WEBHOOK_TOKEN') && is_string(HCCS_SMTP2GO_WEBHOOK_TOKEN) && strlen(HCCS_SMTP2GO_WEBHOOK_TOKEN) >= 32 ? sprintf(__('Webhook token configured. Latest persisted event: %s.', 'helpcenter-communication-suite'), $webhook_last !== '' ? $webhook_last . ' UTC' : __('none received', 'helpcenter-communication-suite')) : __('HCCS_SMTP2GO_WEBHOOK_TOKEN is missing or too short.', 'helpcenter-communication-suite'));
        self::item(__('Attachment scanner', $scanner_available ? ($clamav_configured ? 'good' : 'warning') : 'bad', $scanner_available ? ($clamav_configured ? __('A scan filter is registered and local ClamAV socket configuration is present. Daemon connectivity is not tested.', 'helpcenter-communication-suite') : __('A scan filter is registered, but the built-in ClamAV socket is not configured. Verify which scanner integration supplies the filter.', 'helpcenter-communication-suite')) : __('No hccs_scan_attachment filter is registered. Attachments remain pending and sending stays fail-closed.', 'helpcenter-communication-suite'));
        self::item(__('Attachment scan backlog', ($scan_pending ?? 0) > 0 || ($scan_quarantined ?? 0) > 0 ? 'warning' : 'good', sprintf(__('Pending: %1$s · Quarantined: %2$s · Next scan batch: %3$s.', 'helpcenter-communication-suite'), $scan_pending === null ? 'table unavailable' : number_format_i18n($scan_pending), $scan_quarantined === null ? 'table unavailable' : number_format_i18n($scan_quarantined), $next_scan ? gmdate('Y-m-d H:i:s', $next_scan) . ' UTC' : __('not scheduled', 'helpcenter-communication-suite')));
        self::item(__('Outbound delivery webhook activity', 'info', $webhook_last !== '' ? sprintf(__('Latest event received: %s UTC.', 'helpcenter-communication-suite'), $webhook_last) : __('No provider delivery events have been recorded yet.', 'helpcenter-communication-suite'));

        echo '</tbody></table>';
        echo '<h2>' . esc_html__('Interpretation', 'helpcenter-communication-suite') . '</h2><ul>';
        echo '<li>' . esc_html__('A scheduled WP-Cron timestamp only means an event is registered; it does not prove the server cron runner is executing.', 'helpcenter-communication-suite') . '</li>';
        echo '<li>' . esc_html__('Inbound message counts and webhook timestamps prove persisted activity only. They do not validate SPF, DKIM, DMARC, MX routing, or the external transport bridge.', 'helpcenter-communication-suite') . '</li>';
        echo '<li>' . esc_html__('SMTP2GO credential presence does not prove API acceptance or final mailbox delivery. Use the Delivery Queue and provider webhook history for message-level diagnosis.', 'helpcenter-communication-suite') . '</li>';
        echo '</ul></div>';
    }
}

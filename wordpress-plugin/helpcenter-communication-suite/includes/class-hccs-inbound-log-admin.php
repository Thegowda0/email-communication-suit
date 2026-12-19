<?php
if (!defined('ABSPATH')) { exit; }

/** Read-only, privacy-conscious inbound transport and processing log. */
final class HCCS_Inbound_Log_Admin {
    public static function init(): void {
        // Operational management is exposed through the standalone /control/ portal only.
    }

    public static function menu(): void {
        add_submenu_page(
            'hccs-home',
            __('Inbound Processing Log', 'helpcenter-communication-suite'),
            __('Inbound Processing Log', 'helpcenter-communication-suite'),
            'manage_options',
            'hccs-inbound-log',
            array(__CLASS__, 'render')
        );
    }

    public static function render(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        }
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_inbound_events';
        $exists = (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;

        echo '<div class="wrap"><h1>' . esc_html__('Inbound Processing Log', 'helpcenter-communication-suite') . '</h1>';
        echo '<p>' . esc_html__('Recent inbound email processing outcomes. Raw MIME, message bodies, attachment bytes and webhook secrets are never displayed here.', 'helpcenter-communication-suite') . '</p>';
        if (!$exists) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('The inbound event table is not available. Run the plugin database upgrade before using this page.', 'helpcenter-communication-suite') . '</p></div></div>';
            return;
        }

        $outcome = sanitize_key(wp_unslash($_GET['outcome'] ?? ''));
        $allowed = array('authenticated','accepted','assigned','unassigned','skipped','rejected','failed','duplicate');
        if (!in_array($outcome, $allowed, true)) $outcome = '';
        $where = $outcome !== '' ? $wpdb->prepare('WHERE outcome=%s', $outcome) : '';
        $rows = $wpdb->get_results("SELECT inbound_event_id,request_id,stage,outcome,reason_code,detail_message,provider_message_id,sender_email,recipient_email,inbox_id,thread_id,message_id,attachment_count,created_at FROM {$table} {$where} ORDER BY inbound_event_id DESC LIMIT 100", ARRAY_A);
        $counts = array();
        foreach ($allowed as $state) {
            $counts[$state] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE outcome=%s AND created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR", $state));
        }

        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin:14px 0">';
        foreach ($counts as $state => $count) {
            echo '<div class="card" style="padding:12px 16px;min-width:130px"><strong>' . esc_html(ucfirst($state)) . '</strong><div style="font-size:24px">' . esc_html(number_format_i18n($count)) . '</div><small>' . esc_html__('Last 24 hours', 'helpcenter-communication-suite') . '</small></div>';
        }
        echo '</div><p>';
        echo '<a class="button ' . ($outcome === '' ? 'button-primary' : '') . '" href="' . esc_url(admin_url('admin.php?page=hccs-inbound-log')) . '">' . esc_html__('All outcomes', 'helpcenter-communication-suite') . '</a> ';
        foreach ($allowed as $state) {
            echo '<a class="button ' . ($outcome === $state ? 'button-primary' : '') . '" href="' . esc_url(add_query_arg(array('page'=>'hccs-inbound-log','outcome'=>$state), admin_url('admin.php'))) . '">' . esc_html(ucfirst($state)) . '</a> ';
        }
        echo '</p>';

        echo '<table class="widefat striped"><thead><tr>';
        foreach (array('Time (UTC)','Outcome','Stage','Reason','Sender','Recipient inbox','Thread / message','Attachments','Details') as $heading) {
            echo '<th>' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="9">' . esc_html__('No inbound events match this filter.', 'helpcenter-communication-suite') . '</td></tr>';
        }
        foreach ($rows as $row) {
            $status_color = in_array($row['outcome'], array('accepted','authenticated','assigned'), true) ? '#008a20' : (in_array($row['outcome'], array('rejected','failed'), true) ? '#b32d2e' : '#996800');
            $thread_message = sprintf('T%s / M%s', $row['thread_id'] ?: '—', $row['message_id'] ?: '—');
            echo '<tr>';
            echo '<td>' . esc_html($row['created_at']) . '</td>';
            echo '<td><strong style="color:' . esc_attr($status_color) . '">' . esc_html(strtoupper($row['outcome'])) . '</strong></td>';
            echo '<td>' . esc_html($row['stage']) . '</td>';
            echo '<td>' . esc_html($row['reason_code']) . '</td>';
            echo '<td>' . esc_html($row['sender_email'] ?: '—') . '</td>';
            echo '<td>' . esc_html($row['recipient_email'] ?: '—') . '</td>';
            echo '<td>' . esc_html($thread_message) . '</td>';
            echo '<td>' . esc_html((string) $row['attachment_count']) . '</td>';
            echo '<td><details><summary>' . esc_html__('View', 'helpcenter-communication-suite') . '</summary><p>' . esc_html($row['detail_message']) . '</p><small>' . esc_html(sprintf('Event #%1$s · Request %2$s · Inbox %3$s · Provider Message-ID %4$s', $row['inbound_event_id'], $row['request_id'], $row['inbox_id'] ?: '—', $row['provider_message_id'] ?: '—')) . '</small></details></td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
        echo '<p>' . esc_html__('Showing up to the latest 100 matching events. Authentication outcomes, duplicate detection, MIME parsing, persistence, attachment storage and automatic assignment are logged. Events are retained until an administrator applies an approved retention policy.', 'helpcenter-communication-suite') . '</p></div>';
    }
}

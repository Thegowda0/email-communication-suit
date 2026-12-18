<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Retention policy configuration and non-destructive expiry preview.
 * Automatic or bulk deletion is intentionally not performed by this screen.
 */
final class HCCS_Retention_Admin {
    private const ALLOWED_DAYS = array(0, 30, 90, 180, 365);

    public static function init(): void {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_post_hccs_save_retention', array(__CLASS__, 'save'));
    }

    public static function menu(): void {
        add_submenu_page(
            'hccs-home',
            __('Retention Policies', 'helpcenter-communication-suite'),
            __('Retention Policies', 'helpcenter-communication-suite'),
            'manage_options',
            'hccs-retention',
            array(__CLASS__, 'render')
        );
    }

    public static function save(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        }
        check_admin_referer('hccs_save_retention');
        $input = wp_unslash($_POST['retention'] ?? array());
        $input = is_array($input) ? $input : array();
        $settings = array();
        foreach (array('audit_days', 'quarantine_days') as $key) {
            $value = isset($input[$key]) ? absint($input[$key]) : 0;
            $settings[$key] = in_array($value, self::ALLOWED_DAYS, true) ? $value : 0;
        }
        update_option('hccs_retention_policy', $settings, false);
        HCCS_Inboxes::audit('retention.policy_updated', 'retention_policy', 0, $settings);
        wp_safe_redirect(add_query_arg(array('page'=>'hccs-retention','saved'=>'1'), admin_url('admin.php')));
        exit;
    }

    private static function cutoff(int $days): ?string {
        if ($days < 1) return null;
        return gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));
    }

    private static function count_expired(string $table, string $where, array $args, string $cutoff): int {
        global $wpdb;
        $sql = "SELECT COUNT(*) FROM {$table} WHERE {$where} AND created_at < %s";
        $args[] = $cutoff;
        return (int) $wpdb->get_var($wpdb->prepare($sql, $args));
    }

    public static function render(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        }
        global $wpdb;
        $saved = get_option('hccs_retention_policy', array());
        $audit_days = isset($saved['audit_days']) ? absint($saved['audit_days']) : 0;
        $quarantine_days = isset($saved['quarantine_days']) ? absint($saved['quarantine_days']) : 0;
        if (!in_array($audit_days, self::ALLOWED_DAYS, true)) $audit_days = 0;
        if (!in_array($quarantine_days, self::ALLOWED_DAYS, true)) $quarantine_days = 0;

        $audit_count = 0;
        $customer_count = 0;
        $internal_count = 0;
        $audit_cutoff = self::cutoff($audit_days);
        $quarantine_cutoff = self::cutoff($quarantine_days);
        if ($audit_cutoff) {
            $audit_count = self::count_expired($wpdb->prefix . 'hccs_audit', '1=1', array(), $audit_cutoff);
        }
        if ($quarantine_cutoff) {
            $customer_count = self::count_expired($wpdb->prefix . 'hccs_attachments', "scan_status='quarantined'", array(), $quarantine_cutoff);
            $internal_count = self::count_expired($wpdb->prefix . 'hccs_internal_attachments', "scan_status='quarantined'", array(), $quarantine_cutoff);
        }

        echo '<div class="wrap"><h1>' . esc_html__('Retention Policies', 'helpcenter-communication-suite') . '</h1>';
        echo '<p>' . esc_html__('Configure proposed retention windows and preview which records would qualify. Saving these values does not delete or schedule deletion of any data.', 'helpcenter-communication-suite') . '</p>';
        if (!empty($_GET['saved'])) {
            echo '<div class="notice notice-success"><p>' . esc_html__('Retention policy settings saved. No records were deleted.', 'helpcenter-communication-suite') . '</p></div>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="hccs_save_retention">';
        wp_nonce_field('hccs_save_retention');
        echo '<table class="form-table"><tr><th><label for="hccs-audit-days">' . esc_html__('Audit history retention', 'helpcenter-communication-suite') . '</label></th><td><select id="hccs-audit-days" name="retention[audit_days]">';
        self::options($audit_days);
        echo '</select><p class="description">' . esc_html__('How long audit event records should be retained before they may be considered for cleanup.', 'helpcenter-communication-suite') . '</p></td></tr>';
        echo '<tr><th><label for="hccs-quarantine-days">' . esc_html__('Quarantined attachment retention', 'helpcenter-communication-suite') . '</label></th><td><select id="hccs-quarantine-days" name="retention[quarantine_days]">';
        self::options($quarantine_days);
        echo '</select><p class="description">' . esc_html__('How long quarantined encrypted attachments should be retained before they may be considered for secure deletion.', 'helpcenter-communication-suite') . '</p></td></tr></table>';
        submit_button(__('Save retention policy', 'helpcenter-communication-suite'));
        echo '</form><hr><h2>' . esc_html__('Expiry preview', 'helpcenter-communication-suite') . '</h2>';
        echo '<p>' . esc_html__('Preview is calculated using UTC timestamps. It is informational only and does not perform deletion.', 'helpcenter-communication-suite') . '</p>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Data category', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Configured window', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Cutoff (UTC)', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Eligible records now', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        self::preview_row(__('Audit events', 'helpcenter-communication-suite'), $audit_days, $audit_cutoff, $audit_count);
        self::preview_row(__('Customer email quarantined attachments', 'helpcenter-communication-suite'), $quarantine_days, $quarantine_cutoff, $customer_count);
        self::preview_row(__('Internal chat quarantined attachments', 'helpcenter-communication-suite'), $quarantine_days, $quarantine_cutoff, $internal_count);
        echo '</tbody></table>';
        echo '<div class="notice notice-warning inline" style="margin-top:18px"><p><strong>' . esc_html__('Deletion is not enabled.', 'helpcenter-communication-suite') . '</strong> ' . esc_html__('Before enabling cleanup, confirm legal, contractual and backup retention requirements. Quarantined attachment deletion must use the existing encrypted-file deletion routine, not direct database deletion. Audit retention cleanup must preserve an appropriate record of the cleanup operation.', 'helpcenter-communication-suite') . '</p></div></div>';
    }

    private static function options(int $selected): void {
        $labels = array(0 => __('Disabled — retain indefinitely', 'helpcenter-communication-suite'), 30 => '30 days', 90 => '90 days', 180 => '180 days', 365 => '365 days');
        foreach ($labels as $days => $label) {
            echo '<option value="' . esc_attr((string)$days) . '"' . selected($selected, $days, false) . '>' . esc_html($label) . '</option>';
        }
    }

    private static function preview_row(string $label, int $days, ?string $cutoff, int $count): void {
        echo '<tr><td>' . esc_html($label) . '</td><td>' . esc_html($days ? $days . ' days' : __('Disabled', 'helpcenter-communication-suite')) . '</td><td><code>' . esc_html($cutoff ?: '—') . '</code></td><td><strong>' . esc_html(number_format_i18n($count)) . '</strong></td></tr>';
    }
}

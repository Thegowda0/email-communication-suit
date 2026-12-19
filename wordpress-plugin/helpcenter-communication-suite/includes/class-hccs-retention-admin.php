<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Retention policy configuration, expiry previews and explicitly requested
 * cleanup for inbound processing events. Other data classes remain preview-only.
 */
final class HCCS_Retention_Admin {
    private const ALLOWED_DAYS = array(0, 30, 90, 180, 365);
    private const INBOUND_DELETE_BATCH = 1000;

    public static function init(): void {
        // Operational management is exposed through the standalone /control/ portal only.
        add_action('admin_post_hccs_save_retention', array(__CLASS__, 'save'));
        add_action('admin_post_hccs_cleanup_inbound_events', array(__CLASS__, 'cleanup_inbound_events'));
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

    private static function normalize_settings($input): array {
        $input = is_array($input) ? $input : array();
        $settings = array();
        foreach (array('audit_days', 'quarantine_days', 'inbound_event_days') as $key) {
            $value = isset($input[$key]) ? absint($input[$key]) : 0;
            $settings[$key] = in_array($value, self::ALLOWED_DAYS, true) ? $value : 0;
        }
        return $settings;
    }

    public static function save(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        }
        check_admin_referer('hccs_save_retention');
        $settings = self::normalize_settings(wp_unslash($_POST['retention'] ?? array()));
        update_option('hccs_retention_policy', $settings, false);
        HCCS_Inboxes::audit('retention.policy_updated', 'retention_policy', 0, $settings);
        wp_safe_redirect(add_query_arg(array('page'=>'hccs-retention','saved'=>'1'), admin_url('admin.php')));
        exit;
    }

    /**
     * Manually remove only old inbound diagnostic rows. This deliberately does
     * not touch audit history or attachment metadata/files.
     */
    public static function cleanup_inbound_events(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        }
        check_admin_referer('hccs_cleanup_inbound_events');
        $policy = self::normalize_settings(get_option('hccs_retention_policy', array()));
        $days = (int) $policy['inbound_event_days'];
        if ($days < 1) {
            wp_safe_redirect(add_query_arg(array('page'=>'hccs-retention','cleanup_error'=>'policy_disabled'), admin_url('admin.php')));
            exit;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'hccs_inbound_events';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($exists !== $table) {
            wp_safe_redirect(add_query_arg(array('page'=>'hccs-retention','cleanup_error'=>'table_unavailable'), admin_url('admin.php')));
            exit;
        }

        $cutoff = self::cutoff($days);
        $before_audit_id = (int) $wpdb->get_var("SELECT COALESCE(MAX(audit_id),0) FROM {$wpdb->prefix}hccs_audit");
        $wpdb->query('START TRANSACTION');
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE created_at < %s ORDER BY inbound_event_id ASC LIMIT %d",
            $cutoff,
            self::INBOUND_DELETE_BATCH
        ));

        if ($deleted === false) {
            $wpdb->query('ROLLBACK');
            wp_safe_redirect(add_query_arg(array('page'=>'hccs-retention','cleanup_error'=>'delete_failed'), admin_url('admin.php')));
            exit;
        }

        $details = array(
            'retention_days' => $days,
            'cutoff_utc' => $cutoff,
            'deleted_count' => (int) $deleted,
            'batch_limit' => self::INBOUND_DELETE_BATCH,
            'actor_user_id' => get_current_user_id(),
            'requested_at_utc' => gmdate('Y-m-d H:i:s'),
        );
        HCCS_Inboxes::audit('retention.inbound_events_cleaned', 'inbound_events', 0, $details);

        // The cleanup and its audit evidence must commit together. HCCS_Inboxes
        // writes to the same WordPress database connection.
        $audit_row = $wpdb->get_row($wpdb->prepare(
            "SELECT audit_id, event_type FROM {$wpdb->prefix}hccs_audit
             WHERE audit_id > %d AND event_type = %s AND object_type = %s AND object_id = 0 AND details_json = %s
             ORDER BY audit_id DESC LIMIT 1",
            $before_audit_id,
            'retention.inbound_events_cleaned',
            'inbound_events',
            wp_json_encode($details)
        ), ARRAY_A);
        if (!$audit_row || $audit_row['event_type'] !== 'retention.inbound_events_cleaned') {
            $wpdb->query('ROLLBACK');
            wp_safe_redirect(add_query_arg(array('page'=>'hccs-retention','cleanup_error'=>'audit_failed'), admin_url('admin.php')));
            exit;
        }

        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            wp_safe_redirect(add_query_arg(array('page'=>'hccs-retention','cleanup_error'=>'commit_failed'), admin_url('admin.php')));
            exit;
        }

        wp_safe_redirect(add_query_arg(array(
            'page' => 'hccs-retention',
            'cleaned' => (int) $deleted,
            'remaining_batch' => ((int) $deleted === self::INBOUND_DELETE_BATCH) ? '1' : '0',
        ), admin_url('admin.php')));
        exit;
    }

    /**
     * Shared bounded cleanup primitive for the isolated /control/ portal.
     * Callers must enforce supervisor authorization and request nonces.
     */
    public static function cleanup_events_for_portal(int $actor_user_id) {
        global $wpdb;
        $policy = self::normalize_settings(get_option('hccs_retention_policy', array()));
        $days = (int) $policy['inbound_event_days'];
        if ($days < 1) {
            return new WP_Error('hccs_retention_disabled', __('Enable an inbound event retention period before cleanup.', 'helpcenter-communication-suite'));
        }
        $table = $wpdb->prefix . 'hccs_inbound_events';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($exists !== $table) {
            return new WP_Error('hccs_inbound_table_missing', __('The inbound event table is unavailable; no cleanup was performed.', 'helpcenter-communication-suite'));
        }
        $cutoff = self::cutoff($days);
        if ($wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('hccs_retention_transaction_failed', __('The cleanup transaction could not be started.', 'helpcenter-communication-suite'));
        }
        $before_audit_id = (int) $wpdb->get_var("SELECT COALESCE(MAX(audit_id),0) FROM {$wpdb->prefix}hccs_audit");
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE created_at < %s ORDER BY inbound_event_id ASC LIMIT %d",
            $cutoff,
            self::INBOUND_DELETE_BATCH
        ));
        if ($deleted === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_retention_delete_failed', __('The database could not delete eligible records; the operation was rolled back.', 'helpcenter-communication-suite'));
        }
        $details = array(
            'retention_days' => $days,
            'cutoff_utc' => $cutoff,
            'deleted_count' => (int) $deleted,
            'batch_limit' => self::INBOUND_DELETE_BATCH,
            'actor_user_id' => $actor_user_id,
            'requested_at_utc' => gmdate('Y-m-d H:i:s'),
        );
        HCCS_Inboxes::audit('retention.inbound_events_cleaned', 'inbound_events', 0, $details);
        $audit_row = $wpdb->get_row($wpdb->prepare(
            "SELECT audit_id, event_type FROM {$wpdb->prefix}hccs_audit
             WHERE audit_id > %d AND event_type = %s AND object_type = %s AND object_id = 0 AND details_json = %s
             ORDER BY audit_id DESC LIMIT 1",
            $before_audit_id,
            'retention.inbound_events_cleaned',
            'inbound_events',
            wp_json_encode($details)
        ), ARRAY_A);
        if (!$audit_row || $audit_row['event_type'] !== 'retention.inbound_events_cleaned') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_retention_audit_failed', __('The cleanup audit record could not be verified; the operation was rolled back.', 'helpcenter-communication-suite'));
        }
        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_retention_commit_failed', __('The cleanup transaction could not be committed.', 'helpcenter-communication-suite'));
        }
        return array(
            'deleted' => (int) $deleted,
            'batch_limit' => self::INBOUND_DELETE_BATCH,
            'remaining_batch' => (int) $deleted === self::INBOUND_DELETE_BATCH,
            'cutoff_utc' => $cutoff,
        );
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
        $saved = self::normalize_settings(get_option('hccs_retention_policy', array()));
        $audit_days = $saved['audit_days'];
        $quarantine_days = $saved['quarantine_days'];
        $inbound_days = $saved['inbound_event_days'];

        $audit_count = 0;
        $customer_count = 0;
        $internal_count = 0;
        $inbound_count = 0;
        $audit_cutoff = self::cutoff($audit_days);
        $quarantine_cutoff = self::cutoff($quarantine_days);
        $inbound_cutoff = self::cutoff($inbound_days);
        if ($audit_cutoff) {
            $audit_count = self::count_expired($wpdb->prefix . 'hccs_audit', '1=1', array(), $audit_cutoff);
        }
        if ($quarantine_cutoff) {
            $customer_count = self::count_expired($wpdb->prefix . 'hccs_attachments', "scan_status='quarantined'", array(), $quarantine_cutoff);
            $internal_count = self::count_expired($wpdb->prefix . 'hccs_internal_attachments', "scan_status='quarantined'", array(), $quarantine_cutoff);
        }
        if ($inbound_cutoff) {
            $inbound_table = $wpdb->prefix . 'hccs_inbound_events';
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($inbound_table)));
            if ($exists === $inbound_table) {
                $inbound_count = self::count_expired($inbound_table, '1=1', array(), $inbound_cutoff);
            }
        }

        echo '<div class="wrap"><h1>' . esc_html__('Retention Policies', 'helpcenter-communication-suite') . '</h1>';
        echo '<p>' . esc_html__('Configure retention windows and preview eligible records. Only inbound processing events have an explicit manual cleanup action in this version; other categories remain preview-only.', 'helpcenter-communication-suite') . '</p>';
        if (!empty($_GET['saved'])) {
            echo '<div class="notice notice-success"><p>' . esc_html__('Retention policy settings saved.', 'helpcenter-communication-suite') . '</p></div>';
        }
        if (isset($_GET['cleaned'])) {
            echo '<div class="notice notice-success"><p>' . esc_html(sprintf(__('%d old inbound event records were deleted and the cleanup was recorded in Audit History.', 'helpcenter-communication-suite'), absint($_GET['cleaned']))) . '</p></div>';
            if (!empty($_GET['remaining_batch'])) {
                echo '<div class="notice notice-info"><p>' . esc_html__('The batch limit was reached. Review the refreshed preview and run cleanup again if eligible records remain.', 'helpcenter-communication-suite') . '</p></div>';
            }
        }
        if (!empty($_GET['cleanup_error'])) {
            $errors = array(
                'policy_disabled' => __('Enable an inbound event retention period before cleanup.', 'helpcenter-communication-suite'),
                'table_unavailable' => __('The inbound event table is unavailable; no cleanup was performed.', 'helpcenter-communication-suite'),
                'delete_failed' => __('The database could not delete the eligible records; the operation was rolled back.', 'helpcenter-communication-suite'),
                'audit_failed' => __('The cleanup audit record could not be verified; the operation was rolled back.', 'helpcenter-communication-suite'),
                'commit_failed' => __('The cleanup transaction could not be committed.', 'helpcenter-communication-suite'),
            );
            $code = sanitize_key(wp_unslash($_GET['cleanup_error']));
            echo '<div class="notice notice-error"><p>' . esc_html($errors[$code] ?? __('Cleanup failed.', 'helpcenter-communication-suite')) . '</p></div>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="hccs_save_retention">';
        wp_nonce_field('hccs_save_retention');
        echo '<table class="form-table"><tr><th><label for="hccs-audit-days">' . esc_html__('Audit history retention', 'helpcenter-communication-suite') . '</label></th><td><select id="hccs-audit-days" name="retention[audit_days]">';
        self::options($audit_days);
        echo '</select><p class="description">' . esc_html__('Preview only. Audit-chain deletion is not enabled.', 'helpcenter-communication-suite') . '</p></td></tr>';
        echo '<tr><th><label for="hccs-quarantine-days">' . esc_html__('Quarantined attachment retention', 'helpcenter-communication-suite') . '</label></th><td><select id="hccs-quarantine-days" name="retention[quarantine_days]">';
        self::options($quarantine_days);
        echo '</select><p class="description">' . esc_html__('Preview only. Attachment deletion must use the encrypted-file disposal workflow.', 'helpcenter-communication-suite') . '</p></td></tr>';
        echo '<tr><th><label for="hccs-inbound-days">' . esc_html__('Inbound processing log retention', 'helpcenter-communication-suite') . '</label></th><td><select id="hccs-inbound-days" name="retention[inbound_event_days]">';
        self::options($inbound_days);
        echo '</select><p class="description">' . esc_html__('Eligible inbound diagnostic events can be removed manually in bounded batches. The default is to retain indefinitely.', 'helpcenter-communication-suite') . '</p></td></tr></table>';
        submit_button(__('Save retention policy', 'helpcenter-communication-suite'));
        echo '</form><hr><h2>' . esc_html__('Expiry preview', 'helpcenter-communication-suite') . '</h2>';
        echo '<p>' . esc_html__('Preview is calculated using UTC timestamps. It does not delete records.', 'helpcenter-communication-suite') . '</p>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Data category', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Configured window', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Cutoff (UTC)', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Eligible records now', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        self::preview_row(__('Audit events', 'helpcenter-communication-suite'), $audit_days, $audit_cutoff, $audit_count);
        self::preview_row(__('Customer email quarantined attachments', 'helpcenter-communication-suite'), $quarantine_days, $quarantine_cutoff, $customer_count);
        self::preview_row(__('Internal chat quarantined attachments', 'helpcenter-communication-suite'), $quarantine_days, $quarantine_cutoff, $internal_count);
        self::preview_row(__('Inbound processing events', 'helpcenter-communication-suite'), $inbound_days, $inbound_cutoff, $inbound_count);
        echo '</tbody></table>';

        if ($inbound_days > 0 && $inbound_cutoff && $inbound_count > 0) {
            echo '<hr><h2>' . esc_html__('Manual inbound log cleanup', 'helpcenter-communication-suite') . '</h2>';
            echo '<p>' . esc_html(sprintf(__('This will delete up to %1$d inbound event rows older than %2$s UTC. It will not delete email messages, attachments, threads or audit history.', 'helpcenter-communication-suite'), self::INBOUND_DELETE_BATCH, $inbound_cutoff)) . '</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(' . esc_attr(wp_json_encode(__('Permanently delete this batch of expired inbound diagnostic events?', 'helpcenter-communication-suite'))) . ');"><input type="hidden" name="action" value="hccs_cleanup_inbound_events">';
            wp_nonce_field('hccs_cleanup_inbound_events');
            submit_button(__('Delete expired inbound events (up to 1,000)', 'helpcenter-communication-suite'), 'delete');
            echo '</form>';
        } else {
            echo '<p>' . esc_html__('Manual inbound cleanup is unavailable until a retention period is enabled and eligible records exist.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '<div class="notice notice-warning inline" style="margin-top:18px"><p><strong>' . esc_html__('Review retention obligations first.', 'helpcenter-communication-suite') . '</strong> ' . esc_html__('Cleanup is manual, administrator-only, nonce-protected and limited to 1,000 inbound diagnostic rows per operation. Every successful cleanup is recorded in the separate Audit History table. Database backups and hosting snapshots may retain copies beyond this operation.', 'helpcenter-communication-suite') . '</p></div></div>';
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

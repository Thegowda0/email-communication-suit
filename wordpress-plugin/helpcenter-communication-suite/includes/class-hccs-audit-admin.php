<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Read-only operational audit viewer for Communication Suite security events.
 */
final class HCCS_Audit_Admin {
    public static function init(): void {
        // Operational management is exposed through the standalone /control/ portal only.
        add_action('admin_post_hccs_export_audit', array(__CLASS__, 'export_csv'));
        add_action('admin_post_hccs_verify_audit', array(__CLASS__, 'verify_chain_action'));
    }

    public static function menu(): void {
        add_submenu_page(
            'hccs-home',
            __('Audit History', 'helpcenter-communication-suite'),
            __('Audit History', 'helpcenter-communication-suite'),
            'manage_options',
            'hccs-audit',
            array(__CLASS__, 'render')
        );
    }

    public static function verify_chain_action(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        }
        check_admin_referer('hccs_verify_audit');
        $result = self::verify_chain();
        set_transient('hccs_audit_verify_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=hccs-audit&integrity_checked=1'));
        exit;
    }

    /**
     * Verify HMAC-SHA256 links in audit_id order. Pre-existing rows without
     * hashes are reported as legacy and are not represented as verified.
     */
    public static function verify_chain(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_audit';
        $rows = $wpdb->get_results(
            "SELECT audit_id,actor_user_id,event_type,object_type,object_id,details_json,created_at,previous_hash,event_hash
             FROM {$table} ORDER BY audit_id ASC",
            ARRAY_A
        );
        if (!is_array($rows)) {
            return array('status'=>'error','checked'=>0,'legacy'=>0,'issues'=>1,'message'=>'Could not read audit records.');
        }
        $secret = function_exists('wp_salt') ? wp_salt('auth') : '';
        if ($secret === '') {
            return array('status'=>'error','checked'=>0,'legacy'=>0,'issues'=>1,'message'=>'WordPress authentication salt is unavailable.');
        }
        $zero = str_repeat('0', 64);
        $previous = $zero;
        $started = false;
        $checked = 0;
        $legacy = 0;
        $issues = 0;
        $last_id = 0;
        $last_hash = '';
        foreach ($rows as $row) {
            $hash = (string)($row['event_hash'] ?? '');
            $prev = (string)($row['previous_hash'] ?? '');
            if ($hash === '' || $prev === '') {
                if ($started) $issues++;
                else $legacy++;
                continue;
            }
            $started = true;
            $payload = array(
                'audit_id' => (int)$row['audit_id'],
                'actor_user_id' => $row['actor_user_id'] === null ? null : (int)$row['actor_user_id'],
                'event_type' => (string)$row['event_type'],
                'object_type' => (string)$row['object_type'],
                'object_id' => (int)$row['object_id'],
                'details_json' => $row['details_json'],
                'created_at' => (string)$row['created_at'],
                'previous_hash' => $prev,
            );
            $canonical = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $expected = is_string($canonical) ? hash_hmac('sha256', $canonical, $secret) : '';
            if (!hash_equals($previous, $prev) || $expected === '' || !hash_equals($expected, $hash)) {
                $issues++;
            }
            $previous = $hash;
            $last_id = (int)$row['audit_id'];
            $last_hash = $hash;
            $checked++;
        }
        $head = get_option('hccs_audit_chain_head', array());
        if (is_array($head) && !empty($head['audit_id'])) {
            if ((int)$head['audit_id'] !== $last_id || !hash_equals((string)($head['event_hash'] ?? ''), $last_hash)) {
                $issues++;
            }
        } elseif ($checked > 0) {
            $issues++;
        }
        return array(
            'status' => $issues === 0 ? 'ok' : 'issues',
            'checked' => $checked,
            'legacy' => $legacy,
            'issues' => $issues,
            'last_audit_id' => $last_id,
            'verified_at_utc' => gmdate('Y-m-d H:i:s'),
        );
    }

    /**
     * Export a bounded, filtered audit snapshot. Spreadsheet formula prefixes
     * are neutralized so untrusted detail strings cannot execute as formulas.
     */
    public static function export_csv(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        }
        check_admin_referer('hccs_export_audit');
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_audit';
        $event = sanitize_text_field(wp_unslash($_GET['event'] ?? ''));
        $object = sanitize_key(wp_unslash($_GET['object'] ?? ''));
        $actor = absint($_GET['actor'] ?? 0);
        $where = array('1=1');
        $args = array();
        if ($event !== '') {
            $where[] = 'event_type LIKE %s';
            $args[] = '%' . $wpdb->esc_like($event) . '%';
        }
        if ($object !== '') {
            $where[] = 'object_type=%s';
            $args[] = $object;
        }
        if ($actor > 0) {
            $where[] = 'actor_user_id=%d';
            $args[] = $actor;
        }
        $sql = "SELECT audit_id,created_at,event_type,object_type,object_id,actor_user_id,details_json
                FROM {$table} WHERE " . implode(' AND ', $where) . "
                ORDER BY audit_id DESC LIMIT 10000";
        $rows = $args
            ? $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A)
            : $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows)) {
            wp_die(esc_html__('Could not export audit history.', 'helpcenter-communication-suite'));
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="communication-suite-audit-' . gmdate('Y-m-d-His') . '.csv"');
        $output = fopen('php://output', 'w');
        if (!$output) {
            wp_die(esc_html__('Could not open the export stream.', 'helpcenter-communication-suite'));
        }
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, array('Audit ID','Created At UTC','Event','Object Type','Object ID','Actor User ID','Details JSON'));
        foreach ($rows as $row) {
            $values = array_values($row);
            foreach ($values as &$value) {
                $value = (string) $value;
                if (preg_match('/^[\\s]*[=+@\\-]/u', $value)) {
                    $value = "'" . $value;
                }
            }
            unset($value);
            fputcsv($output, $values);
        }
        fclose($output);
        exit;
    }

    public static function render(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        }

        global $wpdb;
        $table = $wpdb->prefix . 'hccs_audit';
        $page = max(1, absint($_GET['paged'] ?? 1));
        $per_page = 30;
        $offset = ($page - 1) * $per_page;
        $event = sanitize_text_field(wp_unslash($_GET['event'] ?? ''));
        $object = sanitize_key(wp_unslash($_GET['object'] ?? ''));
        $actor = absint($_GET['actor'] ?? 0);

        $where = array('1=1');
        $args = array();
        if ($event !== '') {
            $where[] = 'event_type LIKE %s';
            $args[] = '%' . $wpdb->esc_like($event) . '%';
        }
        if ($object !== '') {
            $where[] = 'object_type=%s';
            $args[] = $object;
        }
        if ($actor > 0) {
            $where[] = 'actor_user_id=%d';
            $args[] = $actor;
        }
        $where_sql = implode(' AND ', $where);
        $count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($count_sql, $args)) : $wpdb->get_var($count_sql));
        $rows_sql = "SELECT audit_id,actor_user_id,event_type,object_type,object_id,details_json,created_at
                     FROM {$table} WHERE {$where_sql} ORDER BY audit_id DESC LIMIT %d OFFSET %d";
        $rows_args = array_merge($args, array($per_page, $offset));
        $rows = $wpdb->get_results($wpdb->prepare($rows_sql, $rows_args), ARRAY_A) ?: array();

        echo '<div class="wrap"><h1>' . esc_html__('Communication Suite Audit History', 'helpcenter-communication-suite') . '</h1>';
        if (!empty($_GET['integrity_checked'])) {
            $result = get_transient('hccs_audit_verify_' . get_current_user_id());
            delete_transient('hccs_audit_verify_' . get_current_user_id());
            if (is_array($result)) {
                $is_ok = ($result['status'] ?? '') === 'ok';
                echo '<div class="notice ' . ($is_ok ? 'notice-success' : 'notice-error') . '"><p><strong>' . esc_html($is_ok ? __('Audit chain verification passed.', 'helpcenter-communication-suite') : __('Audit chain verification found issues.', 'helpcenter-communication-suite')) . '</strong> ';
                echo esc_html(sprintf(__('Verified links: %1$s. Legacy unchained records: %2$s. Integrity issues: %3$s.', 'helpcenter-communication-suite'), number_format_i18n((int)($result['checked'] ?? 0)), number_format_i18n((int)($result['legacy'] ?? 0)), number_format_i18n((int)($result['issues'] ?? 0))));
                if (!empty($result['verified_at_utc'])) echo ' ' . esc_html(sprintf(__('Checked at %s UTC.', 'helpcenter-communication-suite'), $result['verified_at_utc']));
                echo '</p></div>';
            }
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:12px 0">';
        echo '<input type="hidden" name="action" value="hccs_verify_audit">';
        wp_nonce_field('hccs_verify_audit');
        echo '<button class="button button-secondary">' . esc_html__('Verify audit integrity', 'helpcenter-communication-suite') . '</button></form>';
        echo '<p>' . esc_html__('Read-only record of security and operational events currently emitted by the plugin. This is not a complete access log; downloads and every lifecycle action are not yet audited.', 'helpcenter-communication-suite') . '</p>';
        echo '<form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin:16px 0">';
        echo '<input type="hidden" name="page" value="hccs-audit">';
        echo '<label>' . esc_html__('Event contains', 'helpcenter-communication-suite') . '<br><input type="search" name="event" value="' . esc_attr($event) . '" placeholder="attachment.scan"></label>';
        echo '<label>' . esc_html__('Object type', 'helpcenter-communication-suite') . '<br><select name="object"><option value="">' . esc_html__('All objects', 'helpcenter-communication-suite') . '</option>';
        foreach (array('attachment' => 'Customer attachment', 'internal_attachment' => 'Internal attachment', 'message' => 'Message', 'thread' => 'Thread') as $key => $label) {
            echo '<option value="' . esc_attr($key) . '"' . selected($object, $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label>';
        echo '<label>' . esc_html__('Actor user ID', 'helpcenter-communication-suite') . '<br><input type="number" min="1" name="actor" value="' . ($actor ? esc_attr((string)$actor) : '') . '" style="width:110px"></label>';
        echo '<button class="button button-primary">' . esc_html__('Filter', 'helpcenter-communication-suite') . '</button>';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=hccs-audit')) . '">' . esc_html__('Reset', 'helpcenter-communication-suite') . '</a>';
        echo '</form>';
        echo '<form method="get" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:8px 0 18px">';
        echo '<input type="hidden" name="action" value="hccs_export_audit">';
        echo '<input type="hidden" name="event" value="' . esc_attr($event) . '"><input type="hidden" name="object" value="' . esc_attr($object) . '"><input type="hidden" name="actor" value="' . esc_attr((string)$actor) . '">';
        wp_nonce_field('hccs_export_audit');
        echo '<button class="button">' . esc_html__('Export filtered audit CSV (up to 10,000 rows)', 'helpcenter-communication-suite') . '</button></form>';

        echo '<p>' . esc_html(sprintf(_n('%s matching event', '%s matching events', $total, 'helpcenter-communication-suite'), number_format_i18n($total))) . '</p>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Time (UTC)', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Event', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Object', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Actor', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Details', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="5">' . esc_html__('No matching audit events.', 'helpcenter-communication-suite') . '</td></tr>';
        }
        foreach ($rows as $row) {
            $details = json_decode((string)$row['details_json'], true);
            $details_text = is_array($details) ? wp_json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : (string)$row['details_json'];
            $actor_id = (int)$row['actor_user_id'];
            $user = $actor_id ? get_user_by('id', $actor_id) : false;
            $actor_label = $user ? $user->display_name . ' (#' . $actor_id . ')' : ($actor_id ? 'User #' . $actor_id : __('System', 'helpcenter-communication-suite'));
            echo '<tr><td><code>' . esc_html((string)$row['created_at']) . '</code></td>';
            echo '<td><strong>' . esc_html((string)$row['event_type']) . '</strong><br><small>Audit #' . esc_html((string)$row['audit_id']) . '</small></td>';
            echo '<td>' . esc_html((string)$row['object_type']) . ' #' . esc_html((string)$row['object_id']) . '</td>';
            echo '<td>' . esc_html($actor_label) . '</td>';
            echo '<td><code style="white-space:pre-wrap;word-break:break-word">' . esc_html((string)$details_text) . '</code></td></tr>';
        }
        echo '</tbody></table>';
        $pages = max(1, (int)ceil($total / $per_page));
        if ($pages > 1) {
            $base = add_query_arg(array('page'=>'hccs-audit','event'=>$event,'object'=>$object,'actor'=>$actor,'paged'=>'%#%'), admin_url('admin.php'));
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links(array('base'=>$base,'format'=>'','current'=>$page,'total'=>$pages))) . '</div></div>';
        }
        echo '</div>';
    }
}

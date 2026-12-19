<?php
if (!defined('ABSPATH')) { exit; }

/** Read-only staging preflight; it never contacts providers or sends email. */
final class HCCS_Readiness_CLI {
    public static function init(): void {
        if (defined('WP_CLI') && WP_CLI) WP_CLI::add_command('hccs readiness', array(__CLASS__, 'run'));
    }
    private static function table_exists(string $table): bool {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }
    private static function count(string $table, string $where): ?int {
        global $wpdb;
        if (!self::table_exists($table)) return null;
        $value = $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE {$where}");
        return $value === null ? null : (int) $value;
    }
    private static function add(array &$checks, string $name, string $state, string $detail): void {
        $checks[] = array('check' => $name, 'state' => strtoupper($state), 'detail' => $detail);
    }
    public static function run(array $args, array $assoc_args): void {
        global $wpdb;
        $checks = array();
        $prefix = $wpdb->prefix . 'hccs_';
        foreach (array('inboxes','threads','messages','outbox','sender_verifications','delivery_events') as $suffix) {
            $exists = self::table_exists($prefix . $suffix);
            self::add($checks, 'Table ' . $suffix, $exists ? 'pass' : 'fail', $exists ? 'Required table exists.' : 'Missing; run the plugin database upgrade.');
        }
        $api = defined('HCCS_SMTP2GO_API_KEY') && is_string(HCCS_SMTP2GO_API_KEY) && trim(HCCS_SMTP2GO_API_KEY) !== '';
        self::add($checks, 'SMTP2GO API credential', $api ? 'pass' : 'fail', $api ? 'Credential is present; value hidden and connectivity not tested.' : 'Define HCCS_SMTP2GO_API_KEY in wp-config.php.');
        $inbound = defined('HCCS_INBOUND_WEBHOOK_SECRET') && is_string(HCCS_INBOUND_WEBHOOK_SECRET) && strlen(trim(HCCS_INBOUND_WEBHOOK_SECRET)) >= 32;
        self::add($checks, 'Inbound HMAC secret', $inbound ? 'pass' : 'fail', $inbound ? 'Secret length is acceptable.' : 'Define HCCS_INBOUND_WEBHOOK_SECRET with at least 32 characters.');
        $token = defined('HCCS_SMTP2GO_WEBHOOK_TOKEN') && is_string(HCCS_SMTP2GO_WEBHOOK_TOKEN) && strlen(trim(HCCS_SMTP2GO_WEBHOOK_TOKEN)) >= 32;
        self::add($checks, 'SMTP2GO webhook token', $token ? 'pass' : 'fail', $token ? 'Token length is acceptable.' : 'Define HCCS_SMTP2GO_WEBHOOK_TOKEN with at least 32 characters.');
        foreach (array('Outbound worker'=>'hccs_process_outbox','Delivery-event reconciliation'=>'hccs_reconcile_delivery_events') as $label=>$hook) {
            $scheduled = (bool) wp_next_scheduled($hook);
            self::add($checks, $label . ' schedule', $scheduled ? 'pass' : 'fail', $scheduled ? 'Scheduled event exists.' : 'No scheduled event for ' . $hook . '.');
        }
        $receiving = self::count($prefix . 'inboxes', "status='active' AND receiving_enabled=1");
        self::add($checks, 'Active receiving inbox', ($receiving ?? 0) > 0 ? 'pass' : 'fail', $receiving === null ? 'Inbox table unavailable.' : sprintf('%d active receiving inbox(es).', $receiving));
        $sending_inboxes = null;
        if (self::table_exists($prefix . 'inboxes')) {
            $sending_inboxes = $wpdb->get_col(
                "SELECT email_address FROM {$prefix}inboxes
                 WHERE status='active' AND sending_enabled=1 ORDER BY inbox_id ASC"
            );
        }
        if (!is_array($sending_inboxes)) {
            self::add($checks, 'Sending inbox sender verification', 'fail', 'Could not inspect active sending-enabled inboxes.');
        } elseif (!$sending_inboxes) {
            self::add($checks, 'Sending inbox sender verification', 'fail', 'No active inbox is enabled to send outbound email.');
        } else {
            $unverified = 0;
            foreach ($sending_inboxes as $sender_email) {
                if (!HCCS_Sender_Verification::is_verified_sender((string) $sender_email)) {
                    $unverified++;
                }
            }
            $state = $unverified === 0 ? 'pass' : 'fail';
            self::add(
                $checks,
                'Sending inbox sender verification',
                $state,
                sprintf(
                    '%1$d active sending inbox(es); %2$d sender address(es) are not verified for their exact address or domain.',
                    count($sending_inboxes),
                    $unverified
                )
            );
        }
        $cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        self::add($checks, 'WP-Cron execution', 'warning', $cron_disabled ? 'DISABLE_WP_CRON is enabled; verify a server cron invokes wp-cron.php.' : 'WP-Cron is enabled, but scheduled events do not prove execution. Check hosting logs.');
        $failed = count(array_filter($checks, static function ($c) { return $c['state'] === 'FAIL'; }));
        $warnings = count(array_filter($checks, static function ($c) { return $c['state'] === 'WARNING'; }));
        if (($assoc_args['format'] ?? 'table') === 'json') {
            WP_CLI::line(wp_json_encode(array('ready'=>$failed===0,'failed'=>$failed,'warnings'=>$warnings,'checks'=>$checks), JSON_PRETTY_PRINT));
        } else {
            WP_CLI\Utils\format_items('table', $checks, array('check','state','detail'));
            WP_CLI::line(sprintf('Readiness: %s · %d blocker(s) · %d warning(s).', $failed===0 ? 'READY FOR CONTROLLED STAGING' : 'NOT READY', $failed, $warnings));
        }
        if ($failed > 0) WP_CLI::error('Resolve failed prerequisites before live staging delivery.');
        if ($warnings > 0) WP_CLI::warning('Checks passed, but cron execution needs operational verification.');
    }
}

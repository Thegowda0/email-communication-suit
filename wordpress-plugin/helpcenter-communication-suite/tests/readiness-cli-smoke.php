<?php
/**
 * Dependency-free behavioral coverage for the staging readiness WP-CLI command.
 */
namespace WP_CLI\Utils {
    function format_items($format, $items, $fields): void {
        $GLOBALS['hccs_readiness_table_output'] = array($format, $items, $fields);
    }
}
namespace {
    function wp_json_encode($value, int $options = 0) { return json_encode($value, $options); }

    define('ABSPATH', __DIR__ . '/');
    define('WP_CLI', true);
    define('HCCS_SMTP2GO_API_KEY', 'test-api-key-not-used');
    define('HCCS_INBOUND_WEBHOOK_SECRET', str_repeat('i', 40));
    define('HCCS_SMTP2GO_WEBHOOK_TOKEN', str_repeat('w', 40));

    final class WP_CLI {
        public static array $commands = array();
        public static array $lines = array();
        public static array $errors = array();
        public static array $warnings = array();
        public static function add_command(string $name, $callback): void { self::$commands[$name] = $callback; }
        public static function line(string $line): void { self::$lines[] = $line; }
        public static function error(string $message): void { self::$errors[] = $message; throw new \RuntimeException($message); }
        public static function warning(string $message): void { self::$warnings[] = $message; }
    }

    final class HCCS_Readiness_Test_WPDB {
        public string $prefix = 'wp_';
        public array $tables = array(
            'wp_hccs_inboxes', 'wp_hccs_threads', 'wp_hccs_messages',
            'wp_hccs_outbox', 'wp_hccs_sender_verifications', 'wp_hccs_delivery_events'
        );
        public int $receiving_count = 1;
        public array $sending_inboxes = array('support@verified.example.test');
        public int $writes = 0;
        public function esc_like(string $value): string { return $value; }
        public function prepare(string $query, ...$args): string {
            foreach ($args as $arg) {
                $replacement = is_int($arg) ? (string) $arg : "'" . addslashes((string) $arg) . "'";
                $query = preg_replace('/%[sd]/', $replacement, $query, 1);
            }
            return $query;
        }
        public function get_col(string $query) {
            if (strpos($query, 'SELECT email_address FROM wp_hccs_inboxes') === 0) {
                return in_array('wp_hccs_inboxes', $this->tables, true) ? $this->sending_inboxes : null;
            }
            throw new \RuntimeException('Unexpected column query in readiness test: ' . $query);
        }
        public function get_var(string $query) {
            if (preg_match("/SHOW TABLES LIKE '([^']+)'/", $query, $match)) {
                return in_array($match[1], $this->tables, true) ? $match[1] : null;
            }
            if (stripos($query, 'SELECT COUNT(*)') === 0 && preg_match('/FROM\\s+([a-zA-Z0-9_]+)/i', $query, $match)) {
                if ($match[1] === 'wp_hccs_inboxes') return $this->receiving_count;
                return 0;
            }
            throw new \RuntimeException('Unexpected query in read-only readiness test: ' . $query);
        }
        public function query(string $query): int { $this->writes++; return 1; }
    }

    final class HCCS_Sender_Verification {
        public static array $verified_senders = array('support@verified.example.test');
        public static function is_verified_sender(string $email): bool {
            return in_array(strtolower(trim($email)), self::$verified_senders, true);
        }
    }

    final class HCCS_Integrations {
        public static string $selected = 'smtp2go';
        public static function mail_transport_status(): array {
            return array(
                'selected' => self::$selected,
                'reason' => 'Test mail transport selected.',
                'smtp2go_webhook_configured' => true,
            );
        }
        public static function inbound_secret(bool $create = true): string {
            return defined('HCCS_INBOUND_WEBHOOK_SECRET') ? HCCS_INBOUND_WEBHOOK_SECRET : '';
        }
        public static function smtp2go_webhook_token(bool $create = true): string {
            return defined('HCCS_SMTP2GO_WEBHOOK_TOKEN') ? HCCS_SMTP2GO_WEBHOOK_TOKEN : '';
        }
    }

    function wp_next_scheduled(string $hook) {
        return !empty($GLOBALS['hccs_readiness_scheduled'][$hook]) ? time() + 60 : false;
    }
    function hccs_readiness_assert(bool $condition, string $message): void {
        if (!$condition) { fwrite(STDERR, 'FAIL: ' . $message . "\\n"); exit(1); }
    }

    $GLOBALS['wpdb'] = new HCCS_Readiness_Test_WPDB();
    $GLOBALS['hccs_readiness_scheduled'] = array(
        'hccs_process_outbox' => true,
        'hccs_reconcile_delivery_events' => true,
    );
    require_once dirname(__DIR__) . '/includes/class-hccs-readiness-cli.php';
    HCCS_Readiness_CLI::init();
    hccs_readiness_assert(isset(WP_CLI::$commands['hccs readiness']), 'the readiness command is registered when WP-CLI is available');

    HCCS_Readiness_CLI::run(array(), array('format' => 'json'));
    $pass = json_decode(end(WP_CLI::$lines), true);
    hccs_readiness_assert(is_array($pass) && $pass['ready'] === true, 'complete local prerequisites return ready=true');
    hccs_readiness_assert($pass['failed'] === 0 && $pass['warnings'] === 1, 'only cron execution remains a warning');
    hccs_readiness_assert($GLOBALS['wpdb']->writes === 0, 'the command performs no database writes');
    hccs_readiness_assert(count(WP_CLI::$warnings) === 1, 'the cron caveat is surfaced as a warning');

    HCCS_Integrations::$selected = 'wordpress';
    HCCS_Sender_Verification::$verified_senders = array();
    HCCS_Readiness_CLI::run(array(), array('format' => 'json'));
    $wordpress_mail = json_decode(end(WP_CLI::$lines), true);
    $wordpress_sender_check = array_values(array_filter($wordpress_mail['checks'], static function ($check) { return $check['check'] === 'Sending inbox sender verification'; }));
    hccs_readiness_assert($wordpress_mail['ready'] === true, 'the existing WordPress SMTP plugin transport is accepted without SMTP2GO sender verification');
    hccs_readiness_assert(count($wordpress_sender_check) === 1 && $wordpress_sender_check[0]['state'] === 'PASS', 'WordPress mailer transport delegates sender verification to its active provider');
    HCCS_Integrations::$selected = 'smtp2go';
    HCCS_Sender_Verification::$verified_senders = array('support@verified.example.test');

    HCCS_Readiness_CLI::run(array(), array('format' => 'table'));
    hccs_readiness_assert(isset($GLOBALS['hccs_readiness_table_output']), 'table output uses WP-CLI formatter');
    hccs_readiness_assert(str_contains(end(WP_CLI::$lines), 'READY FOR CONTROLLED STAGING'), 'table output includes the readiness summary');

    $GLOBALS['wpdb']->tables = array_values(array_diff($GLOBALS['wpdb']->tables, array('wp_hccs_inboxes')));
    $GLOBALS['wpdb']->receiving_count = 0;
    HCCS_Sender_Verification::$verified_senders = array();
    try {
        HCCS_Readiness_CLI::run(array(), array('format' => 'json'));
        hccs_readiness_assert(false, 'blocking prerequisites cause a non-zero WP-CLI error');
    } catch (\RuntimeException $error) {
        $fail = json_decode(end(WP_CLI::$lines), true);
        hccs_readiness_assert(is_array($fail) && $fail['ready'] === false, 'missing inbox table and unverified sender are reported as not ready');
        hccs_readiness_assert($fail['failed'] >= 3, 'all blocking conditions are counted');
        hccs_readiness_assert(count(WP_CLI::$errors) === 1, 'blocking conditions call WP_CLI::error');
    }
    hccs_readiness_assert($GLOBALS['wpdb']->writes === 0, 'failure reporting also remains read-only');

    $GLOBALS['wpdb']->tables[] = 'wp_hccs_inboxes';
    $GLOBALS['wpdb']->sending_inboxes = array('support@unverified.example.test');
    WP_CLI::$errors = array();
    try {
        HCCS_Readiness_CLI::run(array(), array('format' => 'json'));
        hccs_readiness_assert(false, 'an active inbox with an unverified sending domain must block readiness');
    } catch (\RuntimeException $error) {
        $sender_fail = json_decode(end(WP_CLI::$lines), true);
        $sender_check = array_values(array_filter($sender_fail['checks'], static function ($check) { return $check['check'] === 'Sending inbox sender verification'; }));
        hccs_readiness_assert(count($sender_check) === 1 && $sender_check[0]['state'] === 'FAIL', 'an unrelated verified record cannot mask an unverified sending inbox');
    }
    hccs_readiness_assert($GLOBALS['wpdb']->writes === 0, 'sender verification preflight remains read-only');

    echo "Readiness CLI smoke tests passed (16 assertions).\\n";
}

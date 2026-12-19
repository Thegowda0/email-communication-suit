<?php
/**
 * Dependency-free smoke tests for the retention policy boundary.
 *
 * These tests exercise policy normalization/cutoff calculations and guard
 * critical cleanup protections in source. Database transaction behavior still
 * requires a WordPress/MySQL integration test environment.
 */
define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);

function absint($value): int {
    return abs((int) $value);
}

$GLOBALS['hccs_test_hooks'] = array();
function add_action($hook, $callback): void {
    $GLOBALS['hccs_test_hooks'][$hook] = $callback;
}

require_once dirname(__DIR__) . '/includes/class-hccs-retention-admin.php';

function hccs_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$reflection = new ReflectionClass('HCCS_Retention_Admin');
$normalize = $reflection->getMethod('normalize_settings');
$normalize->setAccessible(true);

$defaults = $normalize->invoke(null, null);
hccs_assert($defaults === array(
    'audit_days' => 0,
    'quarantine_days' => 0,
    'inbound_event_days' => 0,
), 'missing policy values default to retain indefinitely');

$valid = $normalize->invoke(null, array(
    'audit_days' => '30',
    'quarantine_days' => '180',
    'inbound_event_days' => '365',
));
hccs_assert($valid === array(
    'audit_days' => 30,
    'quarantine_days' => 180,
    'inbound_event_days' => 365,
), 'supported retention windows are preserved');

$invalid = $normalize->invoke(null, array(
    'audit_days' => '45',
    'quarantine_days' => '9999',
    'inbound_event_days' => 'not-a-number',
));
hccs_assert($invalid === array(
    'audit_days' => 0,
    'quarantine_days' => 0,
    'inbound_event_days' => 0,
), 'unsupported retention windows fail closed to disabled');

$cutoff = $reflection->getMethod('cutoff');
$cutoff->setAccessible(true);
hccs_assert($cutoff->invoke(null, 0) === null, 'disabled retention has no cutoff');
$expected = gmdate('Y-m-d H:i:s', time() - (30 * DAY_IN_SECONDS));
hccs_assert($cutoff->invoke(null, 30) === $expected, 'cutoff uses UTC and the configured day window');

HCCS_Retention_Admin::init();
hccs_assert(isset($GLOBALS['hccs_test_hooks']['admin_post_hccs_save_retention']), 'policy save action is registered');
hccs_assert(isset($GLOBALS['hccs_test_hooks']['admin_post_hccs_cleanup_inbound_events']), 'manual cleanup action is registered');

$source = file_get_contents(dirname(__DIR__) . '/includes/class-hccs-retention-admin.php');
hccs_assert(is_string($source), 'retention admin source is readable');
hccs_assert(str_contains($source, "current_user_can('manage_options')"), 'cleanup requires administrator capability');
hccs_assert(str_contains($source, "check_admin_referer('hccs_cleanup_inbound_events')"), 'cleanup requires a nonce');
hccs_assert(str_contains($source, 'DELETE FROM {$table} WHERE created_at < %s ORDER BY inbound_event_id ASC LIMIT %d'), 'cleanup is cutoff-bound and batch-limited');
hccs_assert(str_contains($source, "HCCS_Inboxes::audit('retention.inbound_events_cleaned'"), 'cleanup writes a separate audit event');
hccs_assert(str_contains($source, "ROLLBACK"), 'cleanup contains rollback handling');
hccs_assert(str_contains($source, "COMMIT"), 'cleanup explicitly commits its transaction');

echo "Retention policy smoke tests passed (14 assertions).\n";

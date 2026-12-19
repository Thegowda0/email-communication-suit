<?php
/**
 * WordPress PHPUnit bootstrap for HelpCenter Communication Suite integration tests.
 */
$_tests_dir = getenv('WP_TESTS_DIR');
if (!$_tests_dir) {
    $_tests_dir = '/tmp/wordpress-tests-lib';
}
if (!file_exists($_tests_dir . '/includes/functions.php')) {
    fwrite(STDERR, "WordPress test library not found. Set WP_TESTS_DIR.\n");
    exit(1);
}
require_once $_tests_dir . '/includes/functions.php';

$polyfills_path = getenv('WP_TESTS_PHPUNIT_POLYFILLS_PATH');
if ($polyfills_path && !defined('WP_TESTS_PHPUNIT_POLYFILLS_PATH')) {
    define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', $polyfills_path);
}

tests_add_filter('muplugins_loaded', static function (): void {
    if (!defined('HCCS_INBOUND_WEBHOOK_SECRET')) {
        define('HCCS_INBOUND_WEBHOOK_SECRET', 'test-only-secret-0123456789-abcdef-012345');
    }
    if (!defined('HCCS_ATTACHMENT_ENCRYPTION_KEY')) {
        define('HCCS_ATTACHMENT_ENCRYPTION_KEY', 'test-only-attachment-key-0123456789-abcdef');
    }
    require dirname(__DIR__) . '/helpcenter-communication-suite.php';
});

require $_tests_dir . '/includes/bootstrap.php';

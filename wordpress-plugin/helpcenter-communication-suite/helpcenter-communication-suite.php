<?php
/**
 * Plugin Name: HelpCenter Communication Suite
 * Description: Independent shared email inboxes, routing and internal agent communications.
 * Version: 0.2.14
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * Text Domain: helpcenter-communication-suite
 */
if (!defined('ABSPATH')) { exit; }

define('HCCS_VERSION', '0.2.14');
define('HCCS_FILE', __FILE__);
define('HCCS_DIR', plugin_dir_path(__FILE__));

require_once HCCS_DIR . 'includes/class-hccs-installer.php';
require_once HCCS_DIR . 'includes/class-hccs-sessions.php';
require_once HCCS_DIR . 'includes/class-hccs-session-auth.php';
require_once HCCS_DIR . 'includes/class-hccs-authorization.php';
require_once HCCS_DIR . 'includes/class-hccs-inboxes.php';
require_once HCCS_DIR . 'includes/class-hccs-integrations.php';
require_once HCCS_DIR . 'includes/class-hccs-teams.php';
require_once HCCS_DIR . 'includes/class-hccs-threads.php';
require_once HCCS_DIR . 'includes/class-hccs-inbound.php';
require_once HCCS_DIR . 'includes/class-hccs-outbound.php';
require_once HCCS_DIR . 'includes/class-hccs-delivery-webhook.php';
require_once HCCS_DIR . 'includes/class-hccs-sender-verification.php';
require_once HCCS_DIR . 'includes/class-hccs-attachments.php';
require_once HCCS_DIR . 'includes/class-hccs-scanner.php';
require_once HCCS_DIR . 'includes/class-hccs-internal-messaging.php';
require_once HCCS_DIR . 'includes/class-hccs-thread-notifications.php';
require_once HCCS_DIR . 'includes/class-hccs-rest.php';
require_once HCCS_DIR . 'includes/class-hccs-admin.php';
require_once HCCS_DIR . 'includes/class-hccs-audit-admin.php';
require_once HCCS_DIR . 'includes/class-hccs-retention-admin.php';
require_once HCCS_DIR . 'includes/class-hccs-health-admin.php';
require_once HCCS_DIR . 'includes/class-hccs-readiness-cli.php';
require_once HCCS_DIR . 'includes/class-hccs-inbound-log-admin.php';
require_once HCCS_DIR . 'includes/class-hccs-updater.php';
require_once HCCS_DIR . 'includes/class-hccs-portal.php';

register_activation_hook(__FILE__, static function (): void {
    HCCS_Installer::activate();
    HCCS_Portal::register_routes();
    flush_rewrite_rules();
});
register_deactivation_hook(__FILE__, array('HCCS_Installer', 'deactivate'));

add_filter('cron_schedules', static function (array $schedules): array {
    $schedules['hccs_five_minutes'] = array(
        'interval' => 300,
        'display' => __('Every five minutes (Communication Suite)', 'helpcenter-communication-suite'),
    );
    return $schedules;
});

add_action('plugins_loaded', static function (): void {
    HCCS_Installer::maybe_upgrade();
    HCCS_Sessions::init();
    HCCS_Session_Auth::init();
    HCCS_REST::init();
    HCCS_Admin::init();
    add_action('hccs_reconcile_delivery_events', static function (): void {
        HCCS_Delivery_Webhook::reconcile_unmatched(100);
    });
    if (!wp_next_scheduled('hccs_reconcile_delivery_events')) {
        wp_schedule_event(time() + 300, 'hccs_five_minutes', 'hccs_reconcile_delivery_events');
    }
    HCCS_Outbound::init();
    HCCS_Scanner::init();
    add_action('rest_api_init', array('HCCS_Inbound', 'register_routes'));
    add_action('rest_api_init', array('HCCS_Delivery_Webhook', 'register_routes'));
    add_action('rest_api_init', array('HCCS_Attachments', 'register_routes'));
    HCCS_Portal::init();
    HCCS_Audit_Admin::init();
    HCCS_Retention_Admin::init();
    HCCS_Health_Admin::init();
    HCCS_Readiness_CLI::init();
    HCCS_Inbound_Log_Admin::init();
    HCCS_Updater::init();
    if (!wp_next_scheduled('hccs_retry_unassigned_threads')) {
        wp_schedule_event(time() + 300, 'hccs_five_minutes', 'hccs_retry_unassigned_threads');
    }
    add_action('hccs_retry_unassigned_threads', static function (): void {
        HCCS_Teams::retry_unassigned_threads(50);
    });
    if (!wp_next_scheduled('hccs_dispatch_due_follow_ups')) {
        wp_schedule_event(time() + 300, 'hccs_five_minutes', 'hccs_dispatch_due_follow_ups');
    }
    add_action('hccs_dispatch_due_follow_ups', static function (): void {
        HCCS_Threads::dispatch_due_follow_ups(100);
    });
});

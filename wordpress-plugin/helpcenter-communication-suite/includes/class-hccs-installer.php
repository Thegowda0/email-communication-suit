<?php
if (!defined('ABSPATH')) { exit; }

final class HCCS_Installer {
    public const DB_VERSION = '2';

    public static function activate(): void {
        self::install_schema();
        self::grant_caps();
        update_option('hccs_db_version', self::DB_VERSION, false);
        if (false === get_option('hccs_settings')) {
            add_option('hccs_settings', array(
                'service_api_url' => '',
                'inbound_provider' => 'cloudflare',
                'outbound_provider' => 'smtp2go',
                'provisioning_state' => 'not_configured',
            ), '', false);
        }
    }

    public static function deactivate(): void {
        // Deliberately preserve all data and scheduled work on deactivation.
    }

    public static function maybe_upgrade(): void {
        if (get_option('hccs_db_version') !== self::DB_VERSION) {
            self::install_schema();
            update_option('hccs_db_version', self::DB_VERSION, false);
        }
        self::grant_caps();
    }

    private static function grant_caps(): void {
        // Site administrators can administer the suite, but the suite has its own
        // capability namespace and dedicated front-end management entry point.
        $site_admin = get_role('administrator');
        if ($site_admin) {
            $site_admin->add_cap('hccs_manage_suite');
            $site_admin->add_cap('hccs_view_all');
        }

        $suite_admin_caps = array(
            'read' => true,
            'hccs_manage_suite' => true,
            'hccs_view_all' => true,
            'hccs_manage_inboxes' => true,
            'hccs_manage_teams' => true,
        );
        $suite_admin = get_role('hccs_suite_admin');
        if (!$suite_admin) {
            add_role('hccs_suite_admin', __('Communication Suite Administrator', 'helpcenter-communication-suite'), $suite_admin_caps);
        } else {
            foreach ($suite_admin_caps as $cap => $grant) { if ($grant) $suite_admin->add_cap($cap); }
        }

        $agent_caps = array('read' => true, 'hccs_use_agent_workspace' => true);
        $agent = get_role('hccs_email_agent');
        if (!$agent) {
            add_role('hccs_email_agent', __('Email Agent', 'helpcenter-communication-suite'), $agent_caps);
        } else {
            foreach ($agent_caps as $cap => $grant) { if ($grant) $agent->add_cap($cap); }
            $agent->remove_cap('hccs_manage_suite');
            $agent->remove_cap('hccs_manage_inboxes');
            $agent->remove_cap('hccs_manage_teams');
            $agent->remove_cap('manage_options');
        }

        $manager_caps = array('read' => true, 'hccs_use_agent_workspace' => true, 'hccs_view_team_inbox' => true);
        $manager = get_role('hccs_email_manager');
        if (!$manager) {
            add_role('hccs_email_manager', __('Email Team Manager', 'helpcenter-communication-suite'), $manager_caps);
        } else {
            foreach ($manager_caps as $cap => $grant) { if ($grant) $manager->add_cap($cap); }
            $manager->remove_cap('hccs_manage_suite');
            $manager->remove_cap('hccs_manage_inboxes');
            $manager->remove_cap('hccs_manage_teams');
            $manager->remove_cap('manage_options');
        }
    }

    private static function install_schema(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $p = $wpdb->prefix . 'hccs_';
        $sql = array();

        $sql[] = "CREATE TABLE {$p}inboxes (
            inbox_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            email_address varchar(254) NOT NULL,
            display_name varchar(120) NOT NULL DEFAULT '',
            receiving_enabled tinyint(1) NOT NULL DEFAULT 1,
            sending_enabled tinyint(1) NOT NULL DEFAULT 1,
            reply_policy varchar(20) NOT NULL DEFAULT 'allowed',
            routing_mode varchar(24) NOT NULL DEFAULT 'team',
            status varchar(20) NOT NULL DEFAULT 'active',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (inbox_id),
            UNIQUE KEY email_address (email_address),
            KEY status (status)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}teams (
            team_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            team_name varchar(100) NOT NULL,
            team_slug varchar(100) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (team_id),
            UNIQUE KEY team_slug (team_slug)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}team_members (
            team_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            is_manager tinyint(1) NOT NULL DEFAULT 0,
            is_eligible tinyint(1) NOT NULL DEFAULT 1,
            max_open_threads int(10) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (team_id,user_id),
            KEY user_id (user_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}routes (
            route_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            inbox_id bigint(20) unsigned NOT NULL,
            route_mode varchar(24) NOT NULL DEFAULT 'team',
            team_id bigint(20) unsigned NULL,
            pool_key varchar(100) NULL,
            assignment_strategy varchar(24) NOT NULL DEFAULT 'round_robin',
            status varchar(20) NOT NULL DEFAULT 'active',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (route_id),
            KEY inbox_status (inbox_id,status),
            KEY pool_key (pool_key)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}threads (
            thread_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            provider_thread_key varchar(191) NULL,
            customer_email varchar(254) NOT NULL,
            customer_name varchar(191) NOT NULL DEFAULT '',
            subject varchar(998) NOT NULL DEFAULT '',
            inbox_id bigint(20) unsigned NOT NULL,
            assigned_user_id bigint(20) unsigned NULL,
            assigned_team_id bigint(20) unsigned NULL,
            status varchar(24) NOT NULL DEFAULT 'open',
            priority varchar(16) NOT NULL DEFAULT 'normal',
            last_message_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (thread_id),
            UNIQUE KEY provider_thread_key (provider_thread_key),
            KEY assigned_status (assigned_user_id,status),
            KEY inbox_status (inbox_id,status),
            KEY customer_email (customer_email)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}messages (
            message_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            thread_id bigint(20) unsigned NOT NULL,
            provider_message_id varchar(255) NULL,
            in_reply_to varchar(255) NULL,
            references_header text NULL,
            sender_email varchar(254) NOT NULL,
            recipient_email varchar(254) NOT NULL,
            subject varchar(998) NOT NULL DEFAULT '',
            text_body longtext NULL,
            html_body longtext NULL,
            direction varchar(12) NOT NULL,
            visibility varchar(12) NOT NULL DEFAULT 'customer',
            delivery_status varchar(24) NOT NULL DEFAULT 'received',
            actor_user_id bigint(20) unsigned NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (message_id),
            UNIQUE KEY provider_message_id (provider_message_id),
            KEY thread_created (thread_id,created_at),
            KEY actor_user_id (actor_user_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}attachments (
            attachment_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            message_id bigint(20) unsigned NOT NULL,
            object_key varchar(512) NOT NULL,
            file_name varchar(255) NOT NULL,
            mime_type varchar(190) NOT NULL DEFAULT 'application/octet-stream',
            file_size bigint(20) unsigned NOT NULL DEFAULT 0,
            scan_status varchar(20) NOT NULL DEFAULT 'pending',
            created_at datetime NOT NULL,
            PRIMARY KEY  (attachment_id),
            KEY message_id (message_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}outbox (
            outbox_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_key varchar(191) NOT NULL,
            event_type varchar(80) NOT NULL,
            aggregate_type varchar(40) NOT NULL,
            aggregate_id bigint(20) unsigned NOT NULL,
            payload longtext NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            attempts int(10) unsigned NOT NULL DEFAULT 0,
            available_at datetime NOT NULL,
            locked_at datetime NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (outbox_id),
            UNIQUE KEY event_key (event_key),
            KEY status_available (status,available_at)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}audit (
            audit_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            actor_user_id bigint(20) unsigned NULL,
            event_type varchar(80) NOT NULL,
            object_type varchar(40) NOT NULL,
            object_id bigint(20) unsigned NOT NULL,
            details_json longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (audit_id),
            KEY object_lookup (object_type,object_id),
            KEY actor_created (actor_user_id,created_at)
        ) {$charset};";

        foreach ($sql as $statement) { dbDelta($statement); }
    }
}

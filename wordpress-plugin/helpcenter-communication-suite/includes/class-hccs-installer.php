<?php
if (!defined('ABSPATH')) { exit; }

final class HCCS_Installer {
    public const DB_VERSION = '23';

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
        // Do not create Communication Suite roles or capabilities.
        // Agent identity and supervisor permissions are inherited from the
        // existing HelpCenter/HCK roles via HCCS_Authorization.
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
        ) {$charset} ENGINE=InnoDB;";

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
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}team_members (
            team_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            is_manager tinyint(1) NOT NULL DEFAULT 0,
            is_eligible tinyint(1) NOT NULL DEFAULT 1,
            max_open_threads int(10) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (team_id,user_id),
            KEY user_id (user_id)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}pools (
            pool_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            pool_key varchar(90) NOT NULL,
            pool_name varchar(100) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (pool_id),
            UNIQUE KEY pool_key (pool_key),
            KEY status (status)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}pool_members (
            pool_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            is_eligible tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            PRIMARY KEY  (pool_id,user_id),
            KEY user_id (user_id)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}agent_presence (
            user_id bigint(20) unsigned NOT NULL,
            availability_status varchar(20) NOT NULL DEFAULT 'unavailable',
            max_open_threads int(10) unsigned NOT NULL DEFAULT 10,
            last_assigned_at datetime NULL,
            last_seen_at datetime NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (user_id),
            KEY availability_status (availability_status)
        ) {$charset} ENGINE=InnoDB;";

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
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}threads (
            thread_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            provider_thread_key varchar(191) NULL,
            customer_email varchar(254) NOT NULL,
            customer_name varchar(191) NOT NULL DEFAULT '',
            subject varchar(998) NOT NULL DEFAULT '',
            inbox_id bigint(20) unsigned NOT NULL,
            assigned_user_id bigint(20) unsigned NULL,
            assigned_team_id bigint(20) unsigned NULL,
            assignment_locked tinyint(1) NOT NULL DEFAULT 0,
            status varchar(24) NOT NULL DEFAULT 'open',
            priority varchar(16) NOT NULL DEFAULT 'normal',
            last_message_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (thread_id),
            UNIQUE KEY provider_thread_key (provider_thread_key),
            KEY assigned_status (assigned_user_id,status),
            KEY assignment_retry (assignment_locked,status,assigned_user_id),
            KEY inbox_status (inbox_id,status),
            KEY customer_email (customer_email)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}messages (
            message_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            thread_id bigint(20) unsigned NOT NULL,
            provider_message_id varchar(255) NULL,
            provider_email_id varchar(191) NULL,
            provider_delivery_status varchar(24) NOT NULL DEFAULT 'unknown',
            in_reply_to varchar(255) NULL,
            references_header text NULL,
            sender_email varchar(254) NOT NULL,
            recipient_email varchar(254) NOT NULL,
            recipient_details_json longtext NULL,
            client_message_id varchar(64) NULL,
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
            KEY actor_user_id (actor_user_id),
            UNIQUE KEY client_message_id (client_message_id)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}attachments (
            attachment_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            message_id bigint(20) unsigned NOT NULL,
            object_key varchar(512) NOT NULL,
            file_name varchar(255) NOT NULL,
            mime_type varchar(190) NOT NULL DEFAULT 'application/octet-stream',
            file_size bigint(20) unsigned NOT NULL DEFAULT 0,
            scan_status varchar(20) NOT NULL DEFAULT 'pending',
            scan_started_at datetime NULL,
            scan_attempts int(10) unsigned NOT NULL DEFAULT 0,
            scan_last_error varchar(100) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (attachment_id),
            KEY message_id (message_id),
            KEY scan_status_started (scan_status,scan_started_at)
        ) {$charset} ENGINE=InnoDB;";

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
            lock_token char(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (outbox_id),
            UNIQUE KEY event_key (event_key),
            KEY status_available (status,available_at)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}inbound_events (
            inbound_event_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            request_id varchar(64) NOT NULL,
            stage varchar(40) NOT NULL,
            outcome varchar(24) NOT NULL,
            reason_code varchar(80) NOT NULL DEFAULT '',
            detail_message varchar(255) NOT NULL DEFAULT '',
            provider_message_id varchar(255) NULL,
            sender_email varchar(254) NOT NULL DEFAULT '',
            recipient_email varchar(254) NOT NULL DEFAULT '',
            inbox_id bigint(20) unsigned NULL,
            thread_id bigint(20) unsigned NULL,
            message_id bigint(20) unsigned NULL,
            attachment_count int(10) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (inbound_event_id),
            KEY request_id (request_id),
            KEY outcome_created (outcome,created_at),
            KEY sender_created (sender_email,created_at),
            KEY message_id (message_id)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}sender_verifications (
            sender_verification_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            sender_type varchar(12) NOT NULL,
            sender_value varchar(254) NOT NULL,
            provider_status varchar(32) NOT NULL DEFAULT 'unknown',
            provider_data longtext NULL,
            last_checked_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (sender_verification_id),
            UNIQUE KEY sender_identity (sender_type,sender_value),
            KEY provider_status (provider_status)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}delivery_events (
            delivery_event_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            provider_event_id varchar(191) NOT NULL,
            message_id bigint(20) unsigned NULL,
            provider_email_id varchar(191) NULL,
            provider_message_id varchar(255) NULL,
            event_type varchar(24) NOT NULL,
            event_time datetime NULL,
            recipient_email varchar(254) NOT NULL DEFAULT '',
            detail_message text NULL,
            payload_json longtext NOT NULL,
            received_at datetime NOT NULL,
            PRIMARY KEY  (delivery_event_id),
            UNIQUE KEY provider_event_id (provider_event_id),
            KEY message_events (message_id,delivery_event_id),
            KEY provider_email_id (provider_email_id)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}sessions (
            session_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            session_token_hash char(64) NOT NULL,
            session_scope varchar(16) NOT NULL,
            expires_at datetime NOT NULL,
            last_seen_at datetime NULL,
            revoked_at datetime NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (session_id),
            UNIQUE KEY session_token_hash (session_token_hash),
            KEY user_scope_active (user_id,session_scope,revoked_at,expires_at),
            KEY expires_at (expires_at)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}audit (
            audit_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            actor_user_id bigint(20) unsigned NULL,
            event_type varchar(80) NOT NULL,
            object_type varchar(40) NOT NULL,
            object_id bigint(20) unsigned NOT NULL,
            details_json longtext NULL,
            created_at datetime NOT NULL,
            previous_hash char(64) NULL,
            event_hash char(64) NULL,
            PRIMARY KEY  (audit_id),
            KEY object_lookup (object_type,object_id),
            KEY actor_created (actor_user_id,created_at)
        ) {$charset} ENGINE=InnoDB;";


        $sql[] = "CREATE TABLE {$p}internal_conversations (
            conversation_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            conversation_type varchar(16) NOT NULL DEFAULT 'direct',
            title varchar(120) NOT NULL DEFAULT '',
            created_by bigint(20) unsigned NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (conversation_id),
            KEY status_updated (status,updated_at),
            KEY created_by (created_by)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}internal_participants (
            participant_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            conversation_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            role varchar(16) NOT NULL DEFAULT 'member',
            status varchar(16) NOT NULL DEFAULT 'active',
            last_read_message_id bigint(20) unsigned NOT NULL DEFAULT 0,
            joined_at datetime NOT NULL,
            PRIMARY KEY  (participant_id),
            UNIQUE KEY conversation_user (conversation_id,user_id),
            KEY user_status (user_id,status)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}internal_messages (
            message_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            conversation_id bigint(20) unsigned NOT NULL,
            sender_user_id bigint(20) unsigned NOT NULL,
            message_body text NOT NULL,
            parent_message_id bigint(20) unsigned NULL,
            edited_at datetime NULL,
            deleted_at datetime NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (message_id),
            KEY conversation_message (conversation_id,message_id),
            KEY sender_created (sender_user_id,created_at),
            KEY parent_message_id (parent_message_id)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}internal_reactions (
            reaction_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            conversation_id bigint(20) unsigned NOT NULL,
            message_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            emoji varchar(32) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY (reaction_id),
            UNIQUE KEY message_user_emoji (message_id,user_id,emoji),
            KEY conversation_message (conversation_id,message_id)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}internal_pins (
            pin_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            conversation_id bigint(20) unsigned NOT NULL,
            message_id bigint(20) unsigned NOT NULL,
            pinned_by_user_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY (pin_id),
            UNIQUE KEY conversation_message (conversation_id,message_id),
            KEY conversation_created (conversation_id,created_at)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}internal_saved_conversations (
            user_id bigint(20) unsigned NOT NULL,
            conversation_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY (user_id,conversation_id),
            KEY user_created (user_id,created_at)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}internal_presence (
            user_id bigint(20) unsigned NOT NULL,
            session_hash char(64) NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'online',
            last_seen_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            PRIMARY KEY (user_id,session_hash),
            KEY expires_at (expires_at)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}internal_typing (
            conversation_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            session_hash char(64) NOT NULL,
            expires_at datetime NOT NULL,
            PRIMARY KEY (conversation_id,user_id,session_hash),
            KEY expires_at (expires_at)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}internal_conversation_preferences (
            user_id bigint(20) unsigned NOT NULL,
            conversation_id bigint(20) unsigned NOT NULL,
            mute_until datetime NULL,
            mute_forever tinyint(1) NOT NULL DEFAULT 0,
            notifications_mode varchar(16) NOT NULL DEFAULT 'all',
            sound_enabled tinyint(1) NOT NULL DEFAULT 1,
            desktop_enabled tinyint(1) NOT NULL DEFAULT 1,
            updated_at datetime NOT NULL,
            PRIMARY KEY (user_id,conversation_id),
            KEY conversation_id (conversation_id)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}internal_attachments (
            attachment_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            message_id bigint(20) unsigned NOT NULL,
            conversation_id bigint(20) unsigned NOT NULL,
            object_key varchar(512) NOT NULL,
            file_name varchar(255) NOT NULL,
            mime_type varchar(190) NOT NULL DEFAULT 'application/octet-stream',
            file_size bigint(20) unsigned NOT NULL DEFAULT 0,
            scan_status varchar(20) NOT NULL DEFAULT 'pending',
            scan_started_at datetime NULL,
            scan_attempts int(10) unsigned NOT NULL DEFAULT 0,
            scan_last_error varchar(100) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (attachment_id),
            KEY message_id (message_id),
            KEY conversation_id (conversation_id),
            KEY scan_status_started (scan_status,scan_started_at)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}thread_notifications (
            notification_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            thread_id bigint(20) unsigned NOT NULL,
            actor_user_id bigint(20) unsigned NULL,
            event_type varchar(32) NOT NULL,
            is_read tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            read_at datetime NULL,
            PRIMARY KEY  (notification_id),
            KEY user_unread_created (user_id,is_read,created_at),
            KEY user_thread_unread (user_id,thread_id,is_read),
            KEY thread_created (thread_id,created_at)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}internal_notifications (
            notification_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            conversation_id bigint(20) unsigned NOT NULL,
            message_id bigint(20) unsigned NOT NULL,
            sender_user_id bigint(20) unsigned NOT NULL,
            is_read tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            read_at datetime NULL,
            PRIMARY KEY  (notification_id),
            UNIQUE KEY user_message (user_id,message_id),
            KEY user_unread_created (user_id,is_read,created_at),
            KEY conversation_message (conversation_id,message_id)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}drafts (
            draft_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            thread_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            body longtext NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (draft_id),
            UNIQUE KEY thread_user (thread_id,user_id),
            KEY user_updated (user_id,updated_at)
        ) {$charset} ENGINE=InnoDB;";

        $sql[] = "CREATE TABLE {$p}follow_ups (
            follow_up_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            thread_id bigint(20) unsigned NOT NULL,
            created_by_user_id bigint(20) unsigned NOT NULL,
            due_at datetime NOT NULL,
            note varchar(500) NOT NULL DEFAULT '',
            status varchar(16) NOT NULL DEFAULT 'pending',
            reminder_sent_at datetime NULL,
            notified_user_id bigint(20) unsigned NULL,
            completed_by_user_id bigint(20) unsigned NULL,
            completed_at datetime NULL,
            cancelled_by_user_id bigint(20) unsigned NULL,
            cancelled_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (follow_up_id),
            KEY due_pending (status,due_at,reminder_sent_at),
            KEY thread_status_due (thread_id,status,due_at),
            KEY creator_created (created_by_user_id,created_at)
        ) {$charset} ENGINE=InnoDB;";

        foreach ($sql as $statement) { dbDelta($statement); }
    }
}

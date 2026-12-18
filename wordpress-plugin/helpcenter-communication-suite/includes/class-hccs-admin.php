<?php
if (!defined('ABSPATH')) { exit; }

final class HCCS_Admin {
    public static function init(): void {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_post_hccs_create_inbox', array(__CLASS__, 'create_inbox'));
        add_action('admin_post_hccs_sender_action', array(__CLASS__, 'sender_action'));
        add_action('admin_init', array(__CLASS__, 'register_settings'));
    }

    public static function register_settings(): void {
        register_setting('hccs_settings_group', 'hccs_settings', array(
            'type' => 'array',
            'sanitize_callback' => static function ($input): array {
                $input = is_array($input) ? $input : array();
                return array('service_api_url' => esc_url_raw($input['service_api_url'] ?? ''));
            },
            'default' => array(),
        ));
    }

    public static function menu(): void {
        add_menu_page(__('Communication Suite', 'helpcenter-communication-suite'), __('Communication Suite', 'helpcenter-communication-suite'), 'hccs_manage', 'hccs-home', array(__CLASS__, 'dashboard'), 'dashicons-email-alt2', 57);
        add_submenu_page('hccs-home', __('Overview', 'helpcenter-communication-suite'), __('Overview', 'helpcenter-communication-suite'), 'hccs_manage', 'hccs-home', array(__CLASS__, 'dashboard'));
        add_submenu_page('hccs-home', __('Email Accounts', 'helpcenter-communication-suite'), __('Email Accounts', 'helpcenter-communication-suite'), 'hccs_manage_inboxes', 'hccs-inboxes', array(__CLASS__, 'inboxes'));
        add_submenu_page('hccs-home', __('Sender Verification', 'helpcenter-communication-suite'), __('Sender Verification', 'helpcenter-communication-suite'), 'hccs_manage_inboxes', 'hccs-senders', array(__CLASS__, 'sender_verification'));
        add_submenu_page('hccs-home', __('Integration', 'helpcenter-communication-suite'), __('Integration', 'helpcenter-communication-suite'), 'manage_options', 'hccs-integration', array(__CLASS__, 'integration'));
    }

    private static function header(string $title, string $description): void {
        echo '<div class="wrap"><h1>' . esc_html($title) . '</h1><p>' . esc_html($description) . '</p>';
    }

    public static function dashboard(): void {
        if (!current_user_can('hccs_manage')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $inboxes = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}inboxes");
        $threads = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}threads");
        $teams = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}teams");
        self::header(__('Communication Suite', 'helpcenter-communication-suite'), __('A separate workspace for customer email, assignment and internal team communication.', 'helpcenter-communication-suite'));
        echo '<div style="display:flex;gap:14px;flex-wrap:wrap">';
        foreach (array(__('Email inboxes', 'helpcenter-communication-suite') => $inboxes, __('Email threads', 'helpcenter-communication-suite') => $threads, __('Teams', 'helpcenter-communication-suite') => $teams) as $label => $count) {
            echo '<div class="card" style="min-width:180px;padding:16px"><h2 style="margin:0 0 10px">' . esc_html($label) . '</h2><strong style="font-size:28px">' . esc_html((string) $count) . '</strong></div>';
        }
        echo '</div><div class="notice notice-info" style="margin-top:18px"><p>' . esc_html__('Foundation phase: inbox registration and protected REST endpoints are available. Cloudflare provisioning and inbound/outbound email are not yet connected.', 'helpcenter-communication-suite') . '</p></div></div>';
    }

    public static function create_inbox(): void {
        if (!current_user_can('hccs_manage_inboxes')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        check_admin_referer('hccs_create_inbox');
        $result = HCCS_Inboxes::create(wp_unslash($_POST));
        $status = is_wp_error($result) ? 'error' : 'created';
        $code = is_wp_error($result) ? $result->get_error_code() : '';
        wp_safe_redirect(add_query_arg(array('page' => 'hccs-inboxes', 'hccs_status' => $status, 'hccs_error' => $code), admin_url('admin.php')));
        exit;
    }

    public static function inboxes(): void {
        if (!current_user_can('hccs_manage_inboxes')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        $rows = HCCS_Inboxes::all();
        self::header(__('Email Accounts', 'helpcenter-communication-suite'), __('Register company addresses and control whether each address receives messages, sends replies, or both.', 'helpcenter-communication-suite'));
        $status = sanitize_key(wp_unslash($_GET['hccs_status'] ?? ''));
        if ($status === 'created') { echo '<div class="notice notice-success"><p>' . esc_html__('Inbox added.', 'helpcenter-communication-suite') . '</p></div>'; }
        if ($status === 'error') { echo '<div class="notice notice-error"><p>' . esc_html__('Could not add inbox. Check the address and ensure it is not already registered.', 'helpcenter-communication-suite') . '</p></div>'; }
        echo '<h2>' . esc_html__('Add an email address', 'helpcenter-communication-suite') . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="hccs_create_inbox">';
        wp_nonce_field('hccs_create_inbox');
        echo '<table class="form-table"><tr><th><label for="hccs-address">' . esc_html__('Email address', 'helpcenter-communication-suite') . '</label></th><td><input class="regular-text" required type="email" id="hccs-address" name="email_address" placeholder="contact@example.com"></td></tr>';
        echo '<tr><th><label for="hccs-name">' . esc_html__('Display name', 'helpcenter-communication-suite') . '</label></th><td><input class="regular-text" type="text" id="hccs-name" name="display_name"></td></tr>';
        echo '<tr><th>' . esc_html__('Permissions', 'helpcenter-communication-suite') . '</th><td><label><input type="checkbox" name="receiving_enabled" value="1" checked> ' . esc_html__('Receive incoming emails', 'helpcenter-communication-suite') . '</label><br><label><input type="checkbox" name="sending_enabled" value="1" checked> ' . esc_html__('Send customer replies', 'helpcenter-communication-suite') . '</label></td></tr>';
        echo '<tr><th><label for="hccs-routing">' . esc_html__('Routing mode', 'helpcenter-communication-suite') . '</label></th><td><select id="hccs-routing" name="routing_mode"><option value="team">' . esc_html__('Team-specific', 'helpcenter-communication-suite') . '</option><option value="shared_pool">' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual">' . esc_html__('Manual admin assignment', 'helpcenter-communication-suite') . '</option></select></td></tr></table>';
        echo '<p class="description">' . esc_html__('Addresses beginning with noreply or no-reply are forced to sender-only: receiving is disabled even if selected above.', 'helpcenter-communication-suite') . '</p>';
        submit_button(__('Add inbox', 'helpcenter-communication-suite'));
        echo '</form><hr><h2>' . esc_html__('Registered addresses', 'helpcenter-communication-suite') . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__('Address', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Receive', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Send', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Status', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) { echo '<tr><td colspan="5">' . esc_html__('No inboxes configured.', 'helpcenter-communication-suite') . '</td></tr>'; }
        foreach ($rows as $row) {
            echo '<tr><td><strong>' . esc_html($row['email_address']) . '</strong><br><small>' . esc_html($row['display_name']) . '</small></td><td>' . esc_html($row['receiving_enabled'] ? 'Enabled' : 'Disabled') . '</td><td>' . esc_html($row['sending_enabled'] ? 'Enabled' : 'Disabled') . '</td><td>' . esc_html($row['routing_mode']) . '</td><td>' . esc_html($row['status']) . '</td></tr>';
        }
        echo '</tbody></table><p class="description">' . esc_html__('Adding an address does not change DNS, MX records or provider configuration.', 'helpcenter-communication-suite') . '</p></div>';
    }


    private static function sender_api_request(string $method, string $path, array $body = array()) {
        $settings = get_option('hccs_settings', array());
        $base = untrailingslashit((string) ($settings['service_api_url'] ?? ''));
        if (!$base || !defined('HCCS_SERVICE_API_TOKEN') || !HCCS_SERVICE_API_TOKEN) {
            return new WP_Error('hccs_service_not_configured', __('Set the Cloudflare service URL and define HCCS_SERVICE_API_TOKEN in wp-config.php. The token is never saved in WordPress options.', 'helpcenter-communication-suite'));
        }
        $url = $base . $path;
        if ($method === 'GET' && $body) { $url = add_query_arg($body, $url); }
        $args = array(
            'method' => $method,
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . HCCS_SERVICE_API_TOKEN,
                'Accept' => 'application/json',
            ),
        );
        if ($method !== 'GET') {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) { return $response; }
        $status = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            $message = is_array($decoded) && !empty($decoded['error']) ? sanitize_text_field((string) $decoded['error']) : __('Cloudflare sender verification request failed.', 'helpcenter-communication-suite');
            return new WP_Error('hccs_sender_api_error', $message, array('status' => $status));
        }
        return $decoded;
    }

    public static function sender_action(): void {
        if (!current_user_can('hccs_manage_inboxes')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        check_admin_referer('hccs_sender_action');
        $action = sanitize_key(wp_unslash($_POST['sender_action'] ?? ''));
        $value = sanitize_text_field(wp_unslash($_POST['sender_value'] ?? ''));
        $result = null;
        $label = '';
        $domain_pattern = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i';
        if ($action === 'add_domain' && preg_match($domain_pattern, $value)) {
            $label = __('Register sender domain', 'helpcenter-communication-suite');
            $result = self::sender_api_request('POST', '/v1/admin/senders/domain', array('domain' => strtolower($value)));
        } elseif ($action === 'check_domain' && preg_match($domain_pattern, $value)) {
            $label = __('Check sender domain', 'helpcenter-communication-suite');
            $result = self::sender_api_request('GET', '/v1/admin/senders/domain', array('domain' => strtolower($value)));
        } elseif ($action === 'add_email' && is_email($value)) {
            $label = __('Request single sender verification', 'helpcenter-communication-suite');
            $result = self::sender_api_request('POST', '/v1/admin/senders/email', array('email_address' => strtolower($value)));
        } elseif ($action === 'check_email' && is_email($value)) {
            $label = __('Check single sender verification', 'helpcenter-communication-suite');
            $result = self::sender_api_request('GET', '/v1/admin/senders/email', array('email_address' => strtolower($value)));
        } else {
            $result = new WP_Error('hccs_invalid_sender_action', __('Enter a valid domain or email address for the selected action.', 'helpcenter-communication-suite'));
        }
        $flash = array('label' => $label, 'success' => !is_wp_error($result), 'data' => is_wp_error($result) ? $result->get_error_message() : $result);
        set_transient('hccs_sender_result_' . get_current_user_id(), $flash, 180);
        wp_safe_redirect(admin_url('admin.php?page=hccs-senders&hccs_result=1'));
        exit;
    }

    public static function sender_verification(): void {
        if (!current_user_can('hccs_manage_inboxes')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        self::header(__('Sender Verification', 'helpcenter-communication-suite'), __('Verify the company email domains or individual sender addresses in SMTP2GO before enabling outbound replies.', 'helpcenter-communication-suite'));
        $settings = get_option('hccs_settings', array());
        $configured = !empty($settings['service_api_url']) && defined('HCCS_SERVICE_API_TOKEN') && HCCS_SERVICE_API_TOKEN;
        if (!$configured) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('Configure the Cloudflare service URL under Integration and define HCCS_SERVICE_API_TOKEN in wp-config.php. The token is read only at runtime and is not stored in the database.', 'helpcenter-communication-suite') . '</p></div>';
        }
        if (!empty($_GET['hccs_result'])) {
            $flash = get_transient('hccs_sender_result_' . get_current_user_id());
            delete_transient('hccs_sender_result_' . get_current_user_id());
            if (is_array($flash)) {
                echo '<div class="notice ' . (!empty($flash['success']) ? 'notice-success' : 'notice-error') . ' inline"><p><strong>' . esc_html($flash['label']) . ':</strong></p><pre style="white-space:pre-wrap;max-width:100%;overflow:auto">' . esc_html(is_string($flash['data']) ? $flash['data'] : wp_json_encode($flash['data'], JSON_PRETTY_PRINT)) . '</pre></div>';
            }
        }
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:18px;max-width:1100px">';
        echo '<div class="card" style="padding:18px"><h2>' . esc_html__('Verify a sender domain', 'helpcenter-communication-suite') . '</h2><p>' . esc_html__('Recommended. Domain verification can authorize all company inboxes at that domain and supports SPF/DKIM alignment.', 'helpcenter-communication-suite') . '</p>';
        self::sender_form('add_domain', __('Register domain with SMTP2GO', 'helpcenter-communication-suite'), 'example.com', __('Domain', 'helpcenter-communication-suite'));
        self::sender_form('check_domain', __('Refresh domain status', 'helpcenter-communication-suite'), 'example.com', __('Domain', 'helpcenter-communication-suite'));
        echo '</div><div class="card" style="padding:18px"><h2>' . esc_html__('Verify one sender address', 'helpcenter-communication-suite') . '</h2><p>' . esc_html__('Fallback when domain DNS cannot be changed. SMTP2GO sends a verification email to this mailbox; its owner must complete the confirmation.', 'helpcenter-communication-suite') . '</p>';
        self::sender_form('add_email', __('Send verification email', 'helpcenter-communication-suite'), 'support@example.com', __('Email address', 'helpcenter-communication-suite'));
        self::sender_form('check_email', __('Refresh address status', 'helpcenter-communication-suite'), 'support@example.com', __('Email address', 'helpcenter-communication-suite'));
        echo '</div></div>';
        echo '<div class="notice notice-info inline" style="margin-top:18px"><p>' . esc_html__('No DNS or MX records are changed here. Review the DNS records returned by SMTP2GO and add them manually with your DNS provider. Sending stays disabled until the provider reports an explicit verified status.', 'helpcenter-communication-suite') . '</p></div></div>';
    }

    private static function sender_form(string $action, string $button, string $placeholder, string $label): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:14px 0"><input type="hidden" name="action" value="hccs_sender_action"><input type="hidden" name="sender_action" value="' . esc_attr($action) . '">';
        wp_nonce_field('hccs_sender_action');
        echo '<label style="display:block;margin-bottom:6px">' . esc_html($label) . '</label><input class="regular-text" style="width:100%;max-width:360px" required type="text" name="sender_value" placeholder="' . esc_attr($placeholder) . '"><p><button class="button button-primary" type="submit">' . esc_html($button) . '</button></p></form>';
    }

    public static function integration(): void {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        $settings = get_option('hccs_settings', array());
        self::header(__('Service Integration', 'helpcenter-communication-suite'), __('Connect the isolated Cloudflare email service after its resources and credentials have been provisioned.', 'helpcenter-communication-suite'));
        echo '<form method="post" action="options.php">';
        settings_fields('hccs_settings_group');
        echo '<table class="form-table"><tr><th><label for="hccs-service-api-url">' . esc_html__('Communication API URL', 'helpcenter-communication-suite') . '</label></th><td><input class="regular-text" type="url" id="hccs-service-api-url" name="hccs_settings[service_api_url]" value="' . esc_attr($settings['service_api_url'] ?? '') . '" placeholder="https://hccs-communication-api.example.workers.dev"><p class="description">' . esc_html__('URL of the dedicated Cloudflare Worker service. Do not use the existing HelpCenter ticket API URL.', 'helpcenter-communication-suite') . '</p></td></tr></table>';
        submit_button(__('Save service URL', 'helpcenter-communication-suite'));
        echo '</form><div class="notice notice-warning inline"><p>' . esc_html__('Provider credentials are intentionally not stored in WordPress options. Set them as Cloudflare Worker secrets after provisioning.', 'helpcenter-communication-suite') . '</p></div></div>';
    }
}

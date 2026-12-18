<?php
if (!defined('ABSPATH')) { exit; }

final class HCCS_Admin {
    public static function init(): void {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_post_hccs_create_inbox', array(__CLASS__, 'create_inbox'));
        add_action('admin_post_hccs_sender_action', array(__CLASS__, 'sender_action'));
        add_action('admin_post_hccs_team_action', array(__CLASS__, 'team_action'));
        add_action('admin_post_hccs_retry_delivery', array(__CLASS__, 'retry_delivery'));
        add_action('admin_post_hccs_reconcile_delivery_events', array(__CLASS__, 'reconcile_delivery_events'));
        add_action('admin_post_hccs_rescan_attachment', array(__CLASS__, 'rescan_attachment'));
        add_action('admin_post_hccs_delete_quarantined_attachment', array(__CLASS__, 'delete_quarantined_attachment'));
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
        add_submenu_page('hccs-home', __('Teams & Agents', 'helpcenter-communication-suite'), __('Teams & Agents', 'helpcenter-communication-suite'), 'manage_options', 'hccs-teams', array(__CLASS__, 'teams_agents'));
        add_submenu_page('hccs-home', __('Sender Verification', 'helpcenter-communication-suite'), __('Sender Verification', 'helpcenter-communication-suite'), 'manage_options', 'hccs-senders', array(__CLASS__, 'sender_verification'));
        add_submenu_page('hccs-home', __('Delivery Queue', 'helpcenter-communication-suite'), __('Delivery Queue', 'helpcenter-communication-suite'), 'manage_options', 'hccs-delivery', array(__CLASS__, 'delivery_queue'));
        add_submenu_page('hccs-home', __('Unmatched Delivery Events', 'helpcenter-communication-suite'), __('Unmatched Events', 'helpcenter-communication-suite'), 'manage_options', 'hccs-delivery-events', array(__CLASS__, 'delivery_events'));
        add_submenu_page('hccs-home', __('Attachment Security', 'helpcenter-communication-suite'), __('Attachment Security', 'helpcenter-communication-suite'), 'manage_options', 'hccs-attachments', array(__CLASS__, 'attachment_security'));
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
        echo '</div><div class="notice notice-info" style="margin-top:18px"><p>' . esc_html__('The WordPress outbox worker now sends queued customer replies through SMTP2GO when HCCS_SMTP2GO_API_KEY is configured. Provider acceptance is not final delivery confirmation; live sender verification and end-to-end testing are still required. Cloudflare inbound transport is not yet connected.', 'helpcenter-communication-suite') . '</p></div></div>';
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
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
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
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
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

    public static function team_action(): void {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        check_admin_referer('hccs_team_action');
        $action = sanitize_key(wp_unslash($_POST['team_action'] ?? ''));
        $result = new WP_Error('hccs_invalid_team_action', __('Invalid team administration action.', 'helpcenter-communication-suite'));
        if ($action === 'create_team') {
            $name = sanitize_text_field(wp_unslash($_POST['team_name'] ?? ''));
            $result = self::sender_api_request('POST', '/v1/admin/teams', array('name' => $name));
        } elseif ($action === 'add_team_member') {
            $team_id = absint($_POST['team_id'] ?? 0);
            $agent_id = sanitize_text_field(wp_unslash($_POST['agent_id'] ?? ''));
            $role = sanitize_key(wp_unslash($_POST['member_role'] ?? 'agent'));
            $cap = isset($_POST['max_open_threads']) ? absint($_POST['max_open_threads']) : 0;
            $eligible = !empty($_POST['eligible']);
            if ($team_id && $agent_id) {
                $result = self::sender_api_request('POST', '/v1/admin/teams/' . $team_id . '/members', array(
                    'agent_id' => $agent_id, 'role' => $role, 'eligible' => $eligible, 'max_open_threads' => $cap,
                ));
            }
        } elseif ($action === 'agent_presence') {
            $agent_id = sanitize_text_field(wp_unslash($_POST['agent_id'] ?? ''));
            $available = !empty($_POST['available']);
            $cap = isset($_POST['max_open_threads']) ? absint($_POST['max_open_threads']) : null;
            if ($agent_id) {
                $payload = array('available' => $available);
                if ($cap !== null) { $payload['max_open_threads'] = $cap; }
                $result = self::sender_api_request('PUT', '/v1/admin/agents/' . rawurlencode($agent_id) . '/presence', $payload);
            }
        } elseif ($action === 'create_pool') {
            $result = self::sender_api_request('POST', '/v1/admin/pools', array(
                'name' => sanitize_text_field(wp_unslash($_POST['pool_name'] ?? '')),
                'pool_key' => sanitize_key(wp_unslash($_POST['pool_key'] ?? '')),
            ));
        } elseif ($action === 'add_pool_member') {
            $pool_key = sanitize_key(wp_unslash($_POST['pool_key'] ?? ''));
            $agent_id = sanitize_text_field(wp_unslash($_POST['agent_id'] ?? ''));
            if ($pool_key && $agent_id) {
                $result = self::sender_api_request('POST', '/v1/admin/pools/' . rawurlencode($pool_key) . '/members', array(
                    'agent_id' => $agent_id, 'eligible' => !empty($_POST['eligible']),
                ));
            }
        }
        $flash = array('success' => !is_wp_error($result), 'data' => is_wp_error($result) ? $result->get_error_message() : $result);
        set_transient('hccs_team_result_' . get_current_user_id(), $flash, 180);
        wp_safe_redirect(admin_url('admin.php?page=hccs-teams&hccs_result=1'));
        exit;
    }

    public static function teams_agents(): void {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        self::header(__('Teams & Agents', 'helpcenter-communication-suite'), __('Manage assignment teams, shared pools, agent availability and workload limits. Changes are sent securely to the separate Cloudflare service.', 'helpcenter-communication-suite'));
        $teams = self::sender_api_request('GET', '/v1/admin/teams');
        $agents = self::sender_api_request('GET', '/v1/admin/agents');
        $pools = self::sender_api_request('GET', '/v1/admin/pools');
        if (!empty($_GET['hccs_result'])) {
            $flash = get_transient('hccs_team_result_' . get_current_user_id());
            delete_transient('hccs_team_result_' . get_current_user_id());
            if (is_array($flash)) {
                echo '<div class="notice ' . (!empty($flash['success']) ? 'notice-success' : 'notice-error') . ' inline"><p>' . esc_html(is_string($flash['data']) ? $flash['data'] : wp_json_encode($flash['data'], JSON_PRETTY_PRINT)) . '</p></div>';
            }
        }
        if (is_wp_error($teams) || is_wp_error($agents) || is_wp_error($pools)) {
            $error = is_wp_error($teams) ? $teams->get_error_message() : (is_wp_error($agents) ? $agents->get_error_message() : $pools->get_error_message());
            echo '<div class="notice notice-warning inline"><p>' . esc_html($error) . '</p><p>' . esc_html__('Check the Cloudflare service URL and server-side API token under Integration.', 'helpcenter-communication-suite') . '</p></div></div>';
            return;
        }
        $team_items = $teams['items'] ?? array();
        $agent_items = $agents['items'] ?? array();
        $pool_items = $pools['items'] ?? array();
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px;max-width:1200px">';
        echo '<section class="card" style="padding:18px"><h2>' . esc_html__('Create team', 'helpcenter-communication-suite') . '</h2>';
        self::team_form_start();
        echo '<input type="hidden" name="team_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '</label><input class="regular-text" required name="team_name" maxlength="100"><p><button class="button button-primary">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></p></form></section>';
        echo '<section class="card" style="padding:18px"><h2>' . esc_html__('Add team member', 'helpcenter-communication-suite') . '</h2>';
        self::team_form_start();
        echo '<input type="hidden" name="team_action" value="add_team_member"><label>' . esc_html__('Team', 'helpcenter-communication-suite') . '</label><select name="team_id" required>';
        foreach ($team_items as $team) { echo '<option value="' . esc_attr((string) $team['id']) . '">' . esc_html($team['name']) . '</option>'; }
        echo '</select><p><label>' . esc_html__('WordPress agent user ID', 'helpcenter-communication-suite') . '</label><br><input type="text" name="agent_id" required pattern="[A-Za-z0-9_.:@-]+" maxlength="100"></p><p><label>' . esc_html__('Role', 'helpcenter-communication-suite') . '</label> <select name="member_role"><option value="agent">Agent</option><option value="manager">Manager</option></select></p><p><label>' . esc_html__('Maximum open threads (0 = no cap)', 'helpcenter-communication-suite') . '</label><br><input type="number" min="0" max="10000" name="max_open_threads" value="0"></p><p><label><input type="checkbox" name="eligible" value="1" checked> Eligible for automatic assignment</label></p><button class="button button-primary">' . esc_html__('Save team membership', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<section class="card" style="padding:18px"><h2>' . esc_html__('Create shared pool', 'helpcenter-communication-suite') . '</h2>';
        self::team_form_start();
        echo '<input type="hidden" name="team_action" value="create_pool"><p><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '</label><br><input class="regular-text" name="pool_name" required maxlength="100"></p><p><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '</label><br><input class="regular-text" name="pool_key" maxlength="90"></p><button class="button button-primary">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<section class="card" style="padding:18px"><h2>' . esc_html__('Add pool member', 'helpcenter-communication-suite') . '</h2>';
        self::team_form_start();
        echo '<input type="hidden" name="team_action" value="add_pool_member"><p><label>' . esc_html__('Pool', 'helpcenter-communication-suite') . '</label><br><select name="pool_key" required>';
        foreach ($pool_items as $pool) { echo '<option value="' . esc_attr($pool['pool_key']) . '">' . esc_html($pool['name']) . '</option>'; }
        echo '</select></p><p><label>' . esc_html__('WordPress agent user ID', 'helpcenter-communication-suite') . '</label><br><input name="agent_id" required maxlength="100"></p><p><label><input type="checkbox" name="eligible" value="1" checked> Eligible for automatic assignment</label></p><button class="button button-primary">' . esc_html__('Save pool member', 'helpcenter-communication-suite') . '</button></form></section></div>';
        echo '<h2>' . esc_html__('Agent availability & workload', 'helpcenter-communication-suite') . '</h2><table class="widefat striped"><thead><tr><th>Agent ID</th><th>Availability</th><th>Open threads</th><th>Capacity</th><th>Update</th></tr></thead><tbody>';
        if (!$agent_items) { echo '<tr><td colspan="5">' . esc_html__('No agents registered yet. Add an agent to a team or pool to register them.', 'helpcenter-communication-suite') . '</td></tr>'; }
        foreach ($agent_items as $agent) {
            echo '<tr><td>' . esc_html($agent['agent_id']) . '</td><td>' . (!empty($agent['available']) ? esc_html__('Available', 'helpcenter-communication-suite') : esc_html__('Unavailable', 'helpcenter-communication-suite')) . '</td><td>' . esc_html((string) $agent['open_thread_count']) . '</td><td>' . esc_html((string) $agent['max_open_threads']) . '</td><td>';
            self::team_form_start();
            echo '<input type="hidden" name="team_action" value="agent_presence"><input type="hidden" name="agent_id" value="' . esc_attr($agent['agent_id']) . '"><label><input type="checkbox" name="available" value="1" ' . checked(!empty($agent['available']), true, false) . '> Available</label> <label>Capacity <input type="number" min="0" max="10000" name="max_open_threads" value="' . esc_attr((string) $agent['max_open_threads']) . '" style="width:85px"></label> <button class="button">' . esc_html__('Update', 'helpcenter-communication-suite') . '</button></form></td></tr>';
        }
        echo '</tbody></table><h2>' . esc_html__('Configured teams', 'helpcenter-communication-suite') . '</h2><ul>';
        foreach ($team_items as $team) { echo '<li><strong>' . esc_html($team['name']) . '</strong> — ' . esc_html((string) $team['member_count']) . ' members (' . esc_html($team['status']) . ')</li>'; }
        echo '</ul><h2>' . esc_html__('Shared pools', 'helpcenter-communication-suite') . '</h2><ul>';
        foreach ($pool_items as $pool) { echo '<li><strong>' . esc_html($pool['name']) . '</strong> — ' . esc_html((string) $pool['member_count']) . ' members (' . esc_html($pool['status']) . ')</li>'; }
        echo '</ul><p class="description">' . esc_html__('This page configures membership and availability. It does not yet apply routing strategies to new inbound threads; round-robin/workload-aware assignment is the next backend milestone.', 'helpcenter-communication-suite') . '</p></div>';
    }

    private static function team_form_start(): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="hccs_team_action">';
        wp_nonce_field('hccs_team_action');
    }

    public static function retry_delivery(): void {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        check_admin_referer('hccs_retry_delivery');
        global $wpdb;
        $outbox_id = absint($_POST['outbox_id'] ?? 0);
        $table = $wpdb->prefix . 'hccs_outbox';
        $event = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE outbox_id=%d", $outbox_id), ARRAY_A);
        if (!$event || $event['status'] !== 'failed' || $event['event_type'] !== 'email.send' || $event['aggregate_type'] !== 'message') {
            wp_safe_redirect(add_query_arg(array('page'=>'hccs-delivery','hccs_result'=>'invalid'), admin_url('admin.php')));
            exit;
        }
        $payload = json_decode((string) $event['payload'], true);
        $message_id = absint($payload['message_id'] ?? $event['aggregate_id']);
        $message_table = $wpdb->prefix . 'hccs_messages';
        $message = $wpdb->get_row($wpdb->prepare("SELECT message_id,delivery_status,direction,visibility FROM {$message_table} WHERE message_id=%d", $message_id), ARRAY_A);
        if (!$message || $message['direction'] !== 'outbound' || $message['visibility'] !== 'customer' || $message['delivery_status'] !== 'failed') {
            wp_safe_redirect(add_query_arg(array('page'=>'hccs-delivery','hccs_result'=>'invalid'), admin_url('admin.php')));
            exit;
        }
        $updated = $wpdb->update($table, array('status'=>'pending','attempts'=>0,'available_at'=>current_time('mysql', true),'locked_at'=>null), array('outbox_id'=>$outbox_id,'status'=>'failed'), array('%s','%d','%s','%s'), array('%d','%s'));
        if ($updated === 1) {
            $wpdb->update($message_table, array('delivery_status'=>'queued'), array('message_id'=>$message_id), array('%s'), array('%d'));
            HCCS_Inboxes::audit('message.delivery_manual_retry', 'message', $message_id, array('outbox_id'=>$outbox_id,'previous_attempts'=>(int)$event['attempts']));
            wp_safe_redirect(add_query_arg(array('page'=>'hccs-delivery','hccs_result'=>'queued'), admin_url('admin.php')));
        } else {
            wp_safe_redirect(add_query_arg(array('page'=>'hccs-delivery','hccs_result'=>'error'), admin_url('admin.php')));
        }
        exit;
    }

    public static function delivery_queue(): void {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        global $wpdb;
        $outbox = $wpdb->prefix . 'hccs_outbox';
        $messages = $wpdb->prefix . 'hccs_messages';
        $threads = $wpdb->prefix . 'hccs_threads';
        $inboxes = $wpdb->prefix . 'hccs_inboxes';
        $page = max(1, absint($_GET['paged'] ?? 1));
        $per_page = 25;
        $offset = ($page - 1) * $per_page;
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$outbox} WHERE event_type='email.send' AND aggregate_type='message'");
        $counts = array();
        foreach (array('pending','processing','sent','failed') as $state) {
            $counts[$state] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$outbox} WHERE event_type='email.send' AND aggregate_type='message' AND status=%s", $state));
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT o.outbox_id,o.status AS outbox_status,o.attempts,o.available_at,o.created_at,
                    m.message_id,m.subject,m.recipient_email,m.delivery_status,m.provider_delivery_status,t.thread_id,i.email_address AS inbox_email
             FROM {$outbox} o
             LEFT JOIN {$messages} m ON m.message_id=o.aggregate_id
             LEFT JOIN {$threads} t ON t.thread_id=m.thread_id
             LEFT JOIN {$inboxes} i ON i.inbox_id=t.inbox_id
             WHERE o.event_type='email.send' AND o.aggregate_type='message'
             ORDER BY o.outbox_id DESC LIMIT %d OFFSET %d",
            $per_page,$offset
        ), ARRAY_A);
        self::header(__('Email Delivery Queue', 'helpcenter-communication-suite'), __('Monitor WordPress outbox processing and manually retry terminal failures. SMTP2GO acceptance is not final mailbox delivery confirmation.', 'helpcenter-communication-suite'));
        $result = sanitize_key(wp_unslash($_GET['hccs_result'] ?? ''));
        if ($result === 'queued') { echo '<div class="notice notice-success"><p>' . esc_html__('Failed message queued for a fresh delivery attempt.', 'helpcenter-communication-suite') . '</p></div>'; }
        elseif ($result === 'invalid') { echo '<div class="notice notice-error"><p>' . esc_html__('This delivery cannot be retried. Refresh the queue and check its current status.', 'helpcenter-communication-suite') . '</p></div>'; }
        elseif ($result === 'error') { echo '<div class="notice notice-error"><p>' . esc_html__('Could not update the outbox record. Please refresh and retry.', 'helpcenter-communication-suite') . '</p></div>'; }
        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin:18px 0">';
        foreach ($counts as $state=>$count) {
            echo '<div class="card" style="padding:14px 18px;min-width:120px"><strong style="display:block;font-size:22px">' . esc_html((string)$count) . '</strong><span>' . esc_html(ucfirst($state)) . '</span></div>';
        }
        echo '</div><p>' . esc_html__('Queue processing is scheduled by WordPress Cron. For reliable production processing, configure a system cron to trigger wp-cron.php regularly. Failed rows can be retried here; retry resets the attempt counter and makes the event immediately eligible.', 'helpcenter-communication-suite') . '</p>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Message', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('From inbox', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Recipient', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Status', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Attempts', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Queued / next attempt', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Action', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) { echo '<tr><td colspan="7">' . esc_html__('No email delivery events yet.', 'helpcenter-communication-suite') . '</td></tr>'; }
        foreach ($rows as $row) {
            echo '<tr><td><strong>' . esc_html((string)($row['subject'] ?? __('Missing message record','helpcenter-communication-suite'))) . '</strong><br><small>#' . esc_html((string)$row['message_id']) . ' · Thread #' . esc_html((string)$row['thread_id']) . '</small></td><td>' . esc_html((string)$row['inbox_email']) . '</td><td>' . esc_html((string)$row['recipient_email']) . '</td><td><strong>' . esc_html((string)$row['outbox_status']) . '</strong><br><small>' . esc_html((string)$row['delivery_status']) . ' · Provider: ' . esc_html((string)($row['provider_delivery_status'] ?? 'unknown')) . '</small></td><td>' . esc_html((string)$row['attempts']) . '</td><td><small>' . esc_html((string)$row['created_at']) . '</small><br>' . esc_html((string)$row['available_at']) . '</td><td>';
            if ($row['outbox_status'] === 'failed' && !empty($row['message_id'])) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="hccs_retry_delivery"><input type="hidden" name="outbox_id" value="' . esc_attr((string)$row['outbox_id']) . '">';
                wp_nonce_field('hccs_retry_delivery');
                echo '<button class="button button-secondary">' . esc_html__('Retry delivery', 'helpcenter-communication-suite') . '</button></form>';
            } else { echo '&mdash;'; }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        $pages = max(1, (int)ceil($total / $per_page));
        if ($pages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links(array('base'=>add_query_arg('paged','%#%'),'format'=>'','current'=>$page,'total'=>$pages,'prev_text'=>__('&laquo; Previous'),'next_text'=>__('Next &raquo;')))) . '</div></div>';
        }
        echo '</div>';
    }

    public static function reconcile_delivery_events(): void {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        check_admin_referer('hccs_reconcile_delivery_events');
        $result = HCCS_Delivery_Webhook::reconcile_unmatched(500);
        set_transient('hccs_delivery_reconcile_' . get_current_user_id(), $result, 180);
        wp_safe_redirect(admin_url('admin.php?page=hccs-delivery-events&hccs_result=reconciled'));
        exit;
    }

    public static function delivery_events(): void {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite')); }
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_delivery_events';
        $page = max(1, absint($_GET['paged'] ?? 1));
        $per_page = 25;
        $offset = ($page - 1) * $per_page;
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE message_id IS NULL");
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT delivery_event_id,provider_event_id,provider_email_id,provider_message_id,event_type,event_time,recipient_email,received_at
             FROM {$table} WHERE message_id IS NULL
             ORDER BY delivery_event_id DESC LIMIT %d OFFSET %d",
            $per_page, $offset
        ), ARRAY_A);
        $counts = array(
            'unmatched' => $total,
            'matched' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE message_id IS NOT NULL"),
        );
        self::header(__('Unmatched Delivery Events', 'helpcenter-communication-suite'), __('Provider webhooks that arrived before a matching message was known are retained here. Reconciliation only links events when the provider identifiers resolve to exactly one message.', 'helpcenter-communication-suite'));
        if (sanitize_key(wp_unslash($_GET['hccs_result'] ?? '')) === 'reconciled') {
            $result = get_transient('hccs_delivery_reconcile_' . get_current_user_id());
            delete_transient('hccs_delivery_reconcile_' . get_current_user_id());
            if (is_array($result)) {
                echo '<div class="notice notice-success"><p>' .
                    esc_html(sprintf(__('Reconciliation complete: %1$d matched, %2$d ambiguous, %3$d still unmatched, %4$d errors.', 'helpcenter-communication-suite'),
                        (int) $result['matched'], (int) $result['ambiguous'], (int) $result['unmatched'], (int) $result['failed'])) .
                    '</p></div>';
            }
        }
        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin:18px 0">';
        foreach ($counts as $label => $count) {
            echo '<div class="card" style="padding:14px 18px;min-width:140px"><strong style="display:block;font-size:22px">' .
                esc_html((string) $count) . '</strong><span>' . esc_html(ucfirst($label)) . '</span></div>';
        }
        echo '</div><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="hccs_reconcile_delivery_events">';
        wp_nonce_field('hccs_reconcile_delivery_events');
        submit_button(__('Reconcile unmatched events', 'helpcenter-communication-suite'), 'primary', 'submit', false);
        echo '</form><p class="description">' . esc_html__('Up to 500 events are checked per run. Events with no match or multiple possible matches remain safely unmatched; no event payload or message body is exposed in this list.', 'helpcenter-communication-suite') . '</p>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Event ID', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Provider event', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Type', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('SMTP2GO email ID', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('RFC Message-ID', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Recipient', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Event / received', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) { echo '<tr><td colspan="7">' . esc_html__('No unmatched delivery events.', 'helpcenter-communication-suite') . '</td></tr>'; }
        foreach ($rows as $row) {
            echo '<tr><td>' . esc_html((string) $row['delivery_event_id']) . '</td><td><code>' . esc_html((string) $row['provider_event_id']) . '</code></td><td>' . esc_html((string) $row['event_type']) . '</td><td><code>' . esc_html((string) $row['provider_email_id']) . '</code></td><td><code>' . esc_html((string) $row['provider_message_id']) . '</code></td><td>' . esc_html((string) $row['recipient_email']) . '</td><td><small>' . esc_html((string) $row['event_time']) . '<br>' . esc_html((string) $row['received_at']) . '</small></td></tr>';
        }
        echo '</tbody></table>';
        $pages = max(1, (int) ceil($total / $per_page));
        if ($pages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">' .
                wp_kses_post(paginate_links(array('base' => add_query_arg('paged', '%#%'), 'format' => '', 'current' => $page, 'total' => $pages))) .
                '</div></div>';
        }
        echo '</div>';
    }

    public static function rescan_attachment(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        check_admin_referer('hccs_rescan_attachment');
        $attachment_id = absint($_POST['attachment_id'] ?? 0);
        $kind = sanitize_key(wp_unslash($_POST['attachment_kind'] ?? ''));
        $ok = HCCS_Scanner::request_rescan($attachment_id, $kind);
        wp_safe_redirect(add_query_arg(array('page'=>'hccs-attachments','hccs_result'=>$ok ? 'rescan_queued' : 'rescan_error'), admin_url('admin.php')));
        exit;
    }


    public static function delete_quarantined_attachment(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        check_admin_referer('hccs_delete_quarantined_attachment');
        $attachment_id = absint($_POST['attachment_id'] ?? 0);
        $kind = sanitize_key(wp_unslash($_POST['attachment_kind'] ?? ''));
        $result = HCCS_Attachments::delete_quarantined($attachment_id, $kind);
        wp_safe_redirect(add_query_arg(array(
            'page' => 'hccs-attachments',
            'hccs_result' => is_wp_error($result) ? 'delete_error' : 'deleted',
            'hccs_error' => is_wp_error($result) ? $result->get_error_code() : '',
        ), admin_url('admin.php')));
        exit;
    }

    public static function attachment_security(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'helpcenter-communication-suite'));
        global $wpdb;
        $customer_table = $wpdb->prefix . 'hccs_attachments';
        $internal_table = $wpdb->prefix . 'hccs_internal_attachments';
        $states = array('pending','clean','quarantined');
        $counts = array();
        foreach ($states as $state) {
            $counts[$state] = (int)$wpdb->get_var($wpdb->prepare(
                "SELECT (SELECT COUNT(*) FROM {$customer_table} WHERE scan_status=%s) + (SELECT COUNT(*) FROM {$internal_table} WHERE scan_status=%s)",
                $state,$state
            ));
        }
        $customer = $wpdb->get_results(
            "SELECT attachment_id,file_name,mime_type,file_size,scan_status,created_at,'customer' AS attachment_kind
             FROM {$customer_table} ORDER BY attachment_id DESC LIMIT 50", ARRAY_A
        );
        $internal = $wpdb->get_results(
            "SELECT attachment_id,file_name,mime_type,file_size,scan_status,created_at,'internal' AS attachment_kind
             FROM {$internal_table} ORDER BY attachment_id DESC LIMIT 50", ARRAY_A
        );
        $rows = array_merge($customer ?: array(), $internal ?: array());
        usort($rows, static function($a,$b): int { return strcmp((string)$b['created_at'],(string)$a['created_at']); });
        self::header(__('Attachment Security', 'helpcenter-communication-suite'), __('Review scan status for customer email and internal chat attachments. Files are not downloadable or sendable until a trusted scanner clears them.', 'helpcenter-communication-suite'));
        $result = sanitize_key(wp_unslash($_GET['hccs_result'] ?? ''));
        if ($result === 'rescan_queued') echo '<div class="notice notice-success"><p>' . esc_html__('Attachment queued for scanning.', 'helpcenter-communication-suite') . '</p></div>';
        elseif ($result === 'rescan_error') echo '<div class="notice notice-error"><p>' . esc_html__('The attachment could not be queued for scanning.', 'helpcenter-communication-suite') . '</p></div>';
        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin:16px 0">';
        foreach ($counts as $state=>$count) {
            echo '<div class="card" style="padding:14px;min-width:130px"><strong>' . esc_html(ucfirst($state)) . '</strong><p style="font-size:24px;margin:8px 0 0">' . esc_html((string)$count) . '</p></div>';
        }
        echo '</div>';
        if (!has_filter('hccs_scan_attachment')) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('No trusted scanner integration is connected. Attachments will remain pending and outbound email containing them will not be sent. Connect a scanner using the hccs_scan_attachment filter before enabling attachments.', 'helpcenter-communication-suite') . '</p></div>';
        }
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('File', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Type', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Size', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Status', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Received', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Action', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="6">' . esc_html__('No attachments have been uploaded.', 'helpcenter-communication-suite') . '</td></tr>';
        foreach ($rows as $row) {
            echo '<tr><td>' . esc_html($row['file_name']) . '<br><small>#' . esc_html((string)$row['attachment_id']) . ' · ' . esc_html($row['attachment_kind']) . '</small></td><td>' . esc_html($row['mime_type']) . '</td><td>' . esc_html(size_format((int)$row['file_size'])) . '</td><td>' . esc_html(ucfirst($row['scan_status'])) . '</td><td>' . esc_html($row['created_at']) . '</td><td><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="hccs_rescan_attachment"><input type="hidden" name="attachment_id" value="' . esc_attr((string)$row['attachment_id']) . '"><input type="hidden" name="attachment_kind" value="' . esc_attr($row['attachment_kind']) . '">';
            wp_nonce_field('hccs_rescan_attachment');
            echo '<button class="button button-secondary">' . esc_html__('Rescan', 'helpcenter-communication-suite') . '</button></form>';
            if ($row['scan_status'] === 'quarantined') {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:6px"><input type="hidden" name="action" value="hccs_delete_quarantined_attachment"><input type="hidden" name="attachment_id" value="' . esc_attr((string)$row['attachment_id']) . '"><input type="hidden" name="attachment_kind" value="' . esc_attr($row['attachment_kind']) . '">';
                wp_nonce_field('hccs_delete_quarantined_attachment');
                echo '<button class="button button-link-delete" onclick="return confirm(&quot;' . esc_js(__('Permanently delete this quarantined attachment and its encrypted file? This cannot be undone.', 'helpcenter-communication-suite')) . '&quot;)">' . esc_html__('Delete permanently', 'helpcenter-communication-suite') . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table><p class="description">' . esc_html__('Rescan only returns the file to pending. Administrators cannot manually mark a file clean; that decision must come from the trusted scanner integration.', 'helpcenter-communication-suite') . '</p></div>';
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

<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Dedicated front-end entry points for the Communication Suite.
 * Authentication uses WordPress credentials, but authorization is based only
 * on Communication Suite capabilities; agent accounts never inherit site-admin rights.
 */
final class HCCS_Portal {
    public static function init(): void {
        add_action('init', array(__CLASS__, 'register_routes'));
        add_filter('query_vars', array(__CLASS__, 'query_vars'));
        add_action('template_redirect', array(__CLASS__, 'dispatch'), 0);
        add_action('admin_init', array(__CLASS__, 'restrict_agent_admin'), 1);
        add_filter('show_admin_bar', array(__CLASS__, 'admin_bar'));
        add_filter('login_redirect', array(__CLASS__, 'login_redirect'), 10, 3);
    }

    public static function register_routes(): void {
        add_rewrite_rule('^communication/admin/login/?$', 'index.php?hccs_portal=admin-login', 'top');
        add_rewrite_rule('^communication/admin/?$', 'index.php?hccs_portal=admin', 'top');
        add_rewrite_rule('^communication/agent/login/?$', 'index.php?hccs_portal=agent-login', 'top');
        add_rewrite_rule('^communication/agent/?$', 'index.php?hccs_portal=agent', 'top');
    }

    public static function query_vars(array $vars): array {
        $vars[] = 'hccs_portal';
        return $vars;
    }

    public static function restrict_agent_admin(): void {
        if (!is_user_logged_in() || wp_doing_ajax() || (defined('DOING_CRON') && DOING_CRON)) {
            return;
        }
        if (!current_user_can('manage_options')) {
            if (current_user_can('hccs_manage_suite')) {
                wp_safe_redirect(home_url('/communication/admin/'));
                exit;
            }
            if (current_user_can('hccs_use_agent_workspace')) {
                wp_safe_redirect(home_url('/communication/agent/'));
                exit;
            }
        }
    }

    public static function admin_bar(bool $show): bool {
        if (!current_user_can('manage_options') && (current_user_can('hccs_use_agent_workspace') || current_user_can('hccs_manage_suite'))) {
            return false;
        }
        return $show;
    }

    public static function login_redirect(string $redirect_to, string $requested, $user): string {
        if ($user instanceof WP_User) {
            if (user_can($user, 'hccs_manage_suite')) return home_url('/communication/admin/');
            if (user_can($user, 'hccs_use_agent_workspace')) return home_url('/communication/agent/');
        }
        return $redirect_to;
    }

    public static function dispatch(): void {
        $route = (string) get_query_var('hccs_portal');
        if ($route === '') return;

        if ($route === 'admin-login' || $route === 'agent-login') {
            self::login_page($route === 'admin-login' ? 'admin' : 'agent');
            exit;
        }

        $area = $route === 'admin' ? 'admin' : 'agent';
        $cap = $area === 'admin' ? 'hccs_manage_suite' : 'hccs_use_agent_workspace';
        $login = home_url('/communication/' . $area . '/login/');
        if (!is_user_logged_in()) {
            wp_safe_redirect($login);
            exit;
        }
        if (!current_user_can($cap)) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area);
        exit;
    }

    private static function login_page(string $area): void {
        $cap = $area === 'admin' ? 'hccs_manage_suite' : 'hccs_use_agent_workspace';
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && current_user_can($cap)) {
            wp_safe_redirect(home_url('/communication/' . $area . '/'));
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_login_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_login_nonce'])), 'hccs_' . $area . '_login')) {
            $credentials = array(
                'user_login' => sanitize_text_field(wp_unslash($_POST['log'] ?? '')),
                'user_password' => (string) wp_unslash($_POST['pwd'] ?? ''),
                'remember' => !empty($_POST['rememberme']),
            );
            $user = wp_signon($credentials, is_ssl());
            if (is_wp_error($user)) {
                $error = __('The username or password is incorrect.', 'helpcenter-communication-suite');
            } elseif (!user_can($user, $cap)) {
                wp_logout();
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                wp_safe_redirect(home_url('/communication/' . $area . '/'));
                exit;
            }
        }
        self::html_start($title);
        echo '<main class="hccs-auth"><h1>' . esc_html($title) . '</h1><p>' . esc_html__('Use your Communication Suite account credentials.', 'helpcenter-communication-suite') . '</p>';
        if ($error !== '') echo '<div class="hccs-error" role="alert">' . esc_html($error) . '</div>';
        echo '<form method="post" autocomplete="on">';
        wp_nonce_field('hccs_' . $area . '_login', 'hccs_login_nonce');
        echo '<label>' . esc_html__('Username or email', 'helpcenter-communication-suite') . '<input name="log" type="text" autocomplete="username" required></label>';
        echo '<label>' . esc_html__('Password', 'helpcenter-communication-suite') . '<input name="pwd" type="password" autocomplete="current-password" required></label>';
        echo '<label class="hccs-remember"><input name="rememberme" type="checkbox" value="1"> ' . esc_html__('Remember me', 'helpcenter-communication-suite') . '</label>';
        echo '<button type="submit">' . esc_html__('Sign in', 'helpcenter-communication-suite') . '</button></form></main>';
        self::html_end();
    }

    private static function workspace_page(string $area): void {
        if ($area === 'admin') {
            self::admin_workspace();
            return;
        }
        self::agent_workspace();
    }

    private static function admin_workspace(): void {
        $view = sanitize_key(wp_unslash($_GET['view'] ?? 'overview'));
        if (!in_array($view, array('overview', 'inboxes'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!current_user_can('hccs_manage_inboxes')) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_inbox')) {
                wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $result = HCCS_Inboxes::create(wp_unslash($_POST));
            if (is_wp_error($result)) {
                $notice = $result->get_error_message();
                $notice_type = 'error';
            } else {
                $notice = __('The inbox has been registered.', 'helpcenter-communication-suite');
                $view = 'inboxes';
            }
        }

        self::html_start(__('Communication Suite administration', 'helpcenter-communication-suite'));
        self::portal_header('admin');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/admin/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><span>' . esc_html__('Teams, routing and sender settings are next in this workspace.', 'helpcenter-communication-suite') . '</span></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } else {
            global $wpdb;
            $table = $wpdb->prefix . 'hccs_inboxes';
            $inbox_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
            $thread_table = $wpdb->prefix . 'hccs_threads';
            $thread_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$thread_table}");
            echo '<h1>' . esc_html__('Administration overview', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Manage company inboxes and the email operations workspace separately from the main website administration.', 'helpcenter-communication-suite') . '</p>';
            echo '<div class="hccs-stats"><section class="hccs-panel"><small>' . esc_html__('Registered inboxes', 'helpcenter-communication-suite') . '</small><strong>' . esc_html((string) $inbox_count) . '</strong></section><section class="hccs-panel"><small>' . esc_html__('Email threads', 'helpcenter-communication-suite') . '</small><strong>' . esc_html((string) $thread_count) . '</strong></section></div>';
            echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox administration', 'helpcenter-communication-suite') . '</h2><p>' . esc_html__('Register the receiving company addresses here. This action does not alter DNS or MX records.', 'helpcenter-communication-suite') . '</p><a class="hccs-button" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Manage email inboxes', 'helpcenter-communication-suite') . '</a></section>';
        }
        echo '</main>';
        self::html_end();
    }

    private static function admin_inboxes_screen(): void {
        $rows = HCCS_Inboxes::all();
        echo '<h1>' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Register each company address that the team will monitor. Sender-only addresses such as noreply cannot receive customer messages.', 'helpcenter-communication-suite') . '</p>';
        if (current_user_can('hccs_manage_inboxes')) {
            echo '<section class="hccs-panel"><h2>' . esc_html__('Add a company inbox', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
            wp_nonce_field('hccs_portal_inbox', 'hccs_portal_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="create_inbox"><label>' . esc_html__('Email address', 'helpcenter-communication-suite') . '<input type="email" name="email_address" placeholder="contact@example.com" required maxlength="254"></label><label>' . esc_html__('Display name', 'helpcenter-communication-suite') . '<input type="text" name="display_name" placeholder="Customer Support" maxlength="120"></label><label>' . esc_html__('Routing mode', 'helpcenter-communication-suite') . '<select name="routing_mode"><option value="team">' . esc_html__('Team-specific', 'helpcenter-communication-suite') . '</option><option value="shared_pool">' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual">' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select></label><div class="hccs-checks"><label><input type="checkbox" name="receiving_enabled" value="1" checked> ' . esc_html__('Receive incoming messages', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="sending_enabled" value="1" checked> ' . esc_html__('Allow customer replies', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add inbox', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        echo '<section class="hccs-panel"><h2>' . esc_html__('Registered addresses', 'helpcenter-communication-suite') . '</h2><div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Address', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Receive', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Send', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Status', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="5">' . esc_html__('No inboxes have been registered.', 'helpcenter-communication-suite') . '</td></tr>';
        foreach ($rows as $row) {
            echo '<tr><td><strong>' . esc_html($row['email_address']) . '</strong><small>' . esc_html($row['display_name']) . '</small></td><td>' . (!empty($row['receiving_enabled']) ? 'Yes' : 'No') . '</td><td>' . (!empty($row['sending_enabled']) ? 'Yes' : 'No') . '</td><td>' . esc_html($row['routing_mode']) . '</td><td>' . esc_html($row['status']) . '</td></tr>';
        }
        echo '</tbody></table></div><p class="hccs-muted">' . esc_html__('Inbox registration is local configuration only; it does not update DNS, MX records or provider routing.', 'helpcenter-communication-suite') . '</p></section>';
    }

    private static function agent_workspace(): void {
        $user_id = (string) get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if (!in_array($tab, array('assigned', 'closed'), true)) $tab = 'assigned';
        $thread_id = absint($_GET['thread'] ?? 0);
        $view_response = self::worker_request('GET', '/v1/agent/threads?view=' . rawurlencode($tab === 'closed' ? 'closed' : 'assigned'), $user_id);
        $rows = is_wp_error($view_response) ? array() : (array) ($view_response['items'] ?? array());
        $thread = null;
        $thread_messages = array();
        $thread_error = '';

        if ($thread_id) {
            $detail = self::worker_request('GET', '/v1/agent/threads/' . $thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = (array) ($detail['thread'] ?? array());
                $thread_messages = (array) ($detail['messages'] ?? array());
            }

            if ($thread && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_agent_reply'])) {
                $nonce = sanitize_text_field(wp_unslash($_POST['hccs_reply_nonce'] ?? ''));
                if (!wp_verify_nonce($nonce, 'hccs_reply_' . $thread_id)) {
                    $thread_error = __('The reply form expired. Refresh the conversation and try again.', 'helpcenter-communication-suite');
                } else {
                    $reply_text = sanitize_textarea_field(wp_unslash($_POST['reply_text'] ?? ''));
                    $idempotency_key = sanitize_text_field(wp_unslash($_POST['idempotency_key'] ?? ''));
                    if ($reply_text === '' || !preg_match('/^[a-zA-Z0-9._:-]{8,128}$/', $idempotency_key)) {
                        $thread_error = __('Enter a reply before sending.', 'helpcenter-communication-suite');
                    } else {
                        $sent = self::worker_request('POST', '/v1/threads/' . $thread_id . '/reply', $user_id, array('textBody' => $reply_text), $idempotency_key);
                        if (is_wp_error($sent)) {
                            $thread_error = $sent->get_error_message();
                        } else {
                            $redirect = add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'reply' => 'sent'), home_url('/communication/agent/'));
                            wp_safe_redirect($redirect);
                            exit;
                        }
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a></nav>';

        if (is_wp_error($view_response)) {
            echo '<div class="hccs-notice error">' . esc_html($view_response->get_error_message()) . '</div>';
        }
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'sent') {
            echo '<div class="hccs-notice">' . esc_html__('Your reply was saved and queued for delivery.', 'helpcenter-communication-suite') . '</div>';
        }
        echo '<div class="hccs-agent-layout"><section class="hccs-panel"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        if (!$rows && !is_wp_error($view_response)) echo '<p class="hccs-muted">' . esc_html__('No conversations are currently listed in this view.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['id'] ?? 0);
            if (!$id) continue;
            $url = add_query_arg(array('tab' => $tab, 'thread' => $id), home_url('/communication/agent/'));
            $customer = (string) (($row['customer_name'] ?? '') ?: ($row['customer_email'] ?? ''));
            echo '<a class="hccs-thread-row" href="' . esc_url($url) . '"><strong>' . esc_html($customer) . '</strong><span>' . esc_html((string) (($row['subject'] ?? '') ?: __('(No subject)', 'helpcenter-communication-suite'))) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html((string) ($row['priority'] ?? 'normal')) . ' · ' . esc_html((string) ($row['status'] ?? 'open')) . '</small></a>';
        }
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($tab === 'closed' ? add_query_arg('tab', 'closed', home_url('/communication/agent/')) : home_url('/communication/agent/')) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html((string) (($thread['subject'] ?? '') ?: __('(No subject)', 'helpcenter-communication-suite'))) . '</h2><p class="hccs-muted">' . esc_html((string) (($thread['customer_name'] ?? '') ?: ($thread['customer_email'] ?? ''))) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html((string) ($thread['inbox_email'] ?? '')) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                echo '<article class="hccs-message"><small>' . esc_html((string) ($message['sender_email'] ?? '')) . ' · ' . esc_html((string) ($message['created_at'] ?? '')) . '</small><div>' . nl2br(esc_html((string) ($message['text_body'] ?? ''))) . '</div></article>';
            }
            echo '</div>';
            if ($tab !== 'closed' && !empty($thread['sending_enabled']) && !empty($thread['sender_verified']) && ($thread['reply_policy'] ?? '') === 'allowed') {
                echo '<form class="hccs-reply-form" method="post">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea name="reply_text" rows="5" maxlength="200000" required></textarea></label>';
                echo '<input type="hidden" name="idempotency_key" value="' . esc_attr('wp-' . wp_generate_uuid4()) . '">';
                echo '<button type="submit" name="hccs_agent_reply" value="1">' . esc_html__('Send reply', 'helpcenter-communication-suite') . '</button></form>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        self::html_end();
    }

    /**
     * Server-to-server Worker request. API credentials never enter browser markup.
     */
    private static function worker_request(string $method, string $path, string $agent_id, array $payload = array(), string $idempotency_key = '') {
        if (!defined('HCCS_CLOUDFLARE_API_URL') || !defined('HCCS_CLOUDFLARE_API_TOKEN') || !HCCS_CLOUDFLARE_API_URL || !HCCS_CLOUDFLARE_API_TOKEN) {
            return new WP_Error('hccs_worker_not_configured', __('The Communication Suite service connection is not configured yet.', 'helpcenter-communication-suite'));
        }
        $base = untrailingslashit(esc_url_raw((string) HCCS_CLOUDFLARE_API_URL));
        if (!$base || !wp_http_validate_url($base)) {
            return new WP_Error('hccs_worker_url_invalid', __('The Communication Suite service URL is invalid.', 'helpcenter-communication-suite'));
        }
        $response = wp_remote_request($base . $path, array(
            'method' => $method,
            'timeout' => 12,
            'redirection' => 0,
            'headers' => array(
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . (string) HCCS_CLOUDFLARE_API_TOKEN,
                'X-HCCS-Agent-Id' => $agent_id,
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $idempotency_key,
            ),
            'body' => $payload ? wp_json_encode($payload) : '',
        ));
        if (is_wp_error($response)) {
            return new WP_Error('hccs_worker_unavailable', __('The Communication Suite service could not be reached. Please retry shortly.', 'helpcenter-communication-suite'));
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($body)) {
            if ($status === 401 || $status === 403 || $status === 404) {
                return new WP_Error('hccs_worker_access', __('The service rejected this request. Verify the agent assignment and service credentials.', 'helpcenter-communication-suite'));
            }
            return new WP_Error('hccs_worker_error', __('The Communication Suite service returned an unexpected response.', 'helpcenter-communication-suite'));
        }
        return $body;
    }

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span><a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
    }

    private static function html_start(string $title): void {
        status_header(200);
        nocache_headers();
        echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html($title) . '</title>';
        echo '<style>
            :root{color-scheme:light;font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;background:#f3f6fb;color:#17243a}
            *{box-sizing:border-box}body{margin:0;min-height:100vh;background:linear-gradient(135deg,#f4f7fc,#eaf0fa)}
            .hccs-auth{width:min(440px,calc(100% - 32px));margin:9vh auto;background:#fff;padding:34px;border:1px solid #e1e8f2;border-radius:18px;box-shadow:0 18px 55px #19365a14}
            h1{font-size:25px;margin:0 0 10px}.hccs-auth p,.hccs-workspace>p{color:#617089;line-height:1.6}
            .hccs-auth label{display:block;font-size:13px;font-weight:600;margin:18px 0;color:#33445e}
            .hccs-auth input:not([type=checkbox]){display:block;width:100%;height:46px;margin-top:7px;padding:0 12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit}
            .hccs-auth .hccs-remember{font-weight:400}.hccs-auth button{width:100%;height:46px;border:0;border-radius:9px;background:#175cd3;color:#fff;font-weight:700;font-size:15px;cursor:pointer}
            .hccs-error{padding:11px;background:#fff1f0;color:#a42620;border-radius:8px}.hccs-top{height:66px;background:#fff;border-bottom:1px solid #e2e8f0;display:flex;align-items:center;gap:22px;padding:0 max(24px,calc((100vw - 1180px)/2))}
            .hccs-top strong{margin-right:auto}.hccs-top a{color:#175cd3;text-decoration:none}.hccs-workspace{max-width:1180px;margin:48px auto;padding:0 24px}
            .hccs-panel{background:#fff;border:1px solid #e1e8f2;border-radius:14px;padding:24px;margin-top:24px;box-shadow:0 8px 28px #19365a0a}
            .hccs-nav{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:0 0 30px}.hccs-nav a{padding:10px 14px;border-radius:9px;text-decoration:none;color:#40516b;background:#fff;border:1px solid #e1e8f2}.hccs-nav a.active{background:#175cd3;color:#fff;border-color:#175cd3}.hccs-nav span{margin-left:auto;color:#718096;font-size:12px}
            .hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}


            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}

<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Dedicated front-end entry points for the Communication Suite.
 * Authentication uses the existing WordPress account. Authorization reuses
 * HelpCenter/HCK agent and supervisor identity without creating new suite roles.
 */
final class HCCS_Portal {
    public static function init(): void {
        add_action('init', array(__CLASS__, 'register_routes'));
        add_action('init', array(__CLASS__, 'maybe_flush_routes'), 99);
        add_filter('query_vars', array(__CLASS__, 'query_vars'));
        add_action('template_redirect', array(__CLASS__, 'dispatch'), 0);
        add_action('admin_init', array(__CLASS__, 'restrict_agent_admin'), 1);
        add_filter('show_admin_bar', array(__CLASS__, 'admin_bar'));
        add_filter('login_redirect', array(__CLASS__, 'login_redirect'), 10, 3);
    }

    public static function register_routes(): void {
        // Standalone suite URLs; retain the original routes for compatibility.
        add_rewrite_rule('^control/login/?$', 'index.php?hccs_portal=admin-login', 'top');
        add_rewrite_rule('^control/?$', 'index.php?hccs_portal=admin', 'top');
        add_rewrite_rule('^workspace/login/?$', 'index.php?hccs_portal=agent-login', 'top');
        add_rewrite_rule('^workspace/mail/?$', 'index.php?hccs_portal=agent-mail', 'top');
        add_rewrite_rule('^workspace/team/?$', 'index.php?hccs_portal=agent-team', 'top');
        add_rewrite_rule('^workspace/?$', 'index.php?hccs_portal=agent', 'top');
        add_rewrite_rule('^communication/admin/login/?$', 'index.php?hccs_portal=admin-login', 'top');
        add_rewrite_rule('^communication/admin/?$', 'index.php?hccs_portal=admin', 'top');
        add_rewrite_rule('^communication/agent/login/?$', 'index.php?hccs_portal=agent-login', 'top');
        add_rewrite_rule('^communication/agent/?$', 'index.php?hccs_portal=agent', 'top');
    }

    /**
     * Persist new standalone routes once after a plugin update.
     * This avoids requiring a manual WordPress Permalinks save.
     */
    public static function maybe_flush_routes(): void {
        $route_version = 'workspace-control-aliases-v2-mail-team';
        if (get_option('hccs_rewrite_route_version') === $route_version) {
            return;
        }
        flush_rewrite_rules(false);
        update_option('hccs_rewrite_route_version', $route_version, false);
    }

    public static function query_vars(array $vars): array {
        $vars[] = 'hccs_portal';
        return $vars;
    }

    public static function restrict_agent_admin(): void {
        if (!is_user_logged_in() || wp_doing_ajax() || (defined('DOING_CRON') && DOING_CRON)) {
            return;
        }
        if (!HCCS_Authorization::can_manage_suite()) {
            if (HCCS_Authorization::can_access_agent_workspace()) {
                wp_safe_redirect(home_url('/workspace/'));
                exit;
            }
        }
    }

    public static function admin_bar(bool $show): bool {
        if (!HCCS_Authorization::can_manage_suite() && HCCS_Authorization::can_access_agent_workspace()) {
            return false;
        }
        return $show;
    }

    public static function login_redirect(string $redirect_to, string $requested, $user): string {
        if ($user instanceof WP_User) {
            if (HCCS_Authorization::can_manage_suite($user)) return home_url('/control/');
            if (HCCS_Authorization::can_access_agent_workspace($user)) return home_url('/workspace/');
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
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_logout'])) {
            $nonce = sanitize_text_field(wp_unslash($_POST['hccs_logout_nonce'] ?? ''));
            if (!wp_verify_nonce($nonce, 'hccs_' . $area . '_logout')) {
                wp_die(esc_html__('The sign-out request expired. Please refresh and try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            HCCS_Session_Auth::revoke_current($area);
            wp_safe_redirect(home_url('/' . ($area === 'admin' ? 'control' : 'workspace') . '/login/'));
            exit;
        }
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $login = home_url('/' . ($area === 'admin' ? 'control' : 'workspace') . '/login/');
        if (!is_user_logged_in() || !HCCS_Session_Auth::has_session_for_scope($area)) {
            wp_safe_redirect($login);
            exit;
        }
        if (!$authorized) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area, $route);
        exit;
    }

    private static function login_page(string $area): void {
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && $authorized && HCCS_Session_Auth::has_session_for_scope($area)) {
            wp_safe_redirect(home_url('/' . ($area === 'admin' ? 'control' : 'workspace') . '/'));
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_login_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_login_nonce'])), 'hccs_' . $area . '_login')) {
            $credentials = array(
                'user_login' => sanitize_text_field(wp_unslash($_POST['log'] ?? '')),
                'user_password' => (string) wp_unslash($_POST['pwd'] ?? ''),
            );

            // Authenticate without issuing a WordPress auth cookie. A portal
            // must not log a user out merely because they chose the wrong area.
            $user = wp_authenticate($credentials['user_login'], $credentials['user_password']);
            if (is_wp_error($user)) {
                $error = __('The username or password is incorrect.', 'helpcenter-communication-suite');
            } elseif (!($area === 'admin' ? HCCS_Authorization::can_manage_suite($user) : HCCS_Authorization::can_access_agent_workspace($user))) {
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                $session = HCCS_Sessions::create((int) $user->ID, $area, !empty($_POST['rememberme']));
                if (is_wp_error($session) || !HCCS_Session_Auth::issue_cookie($area, (string) ($session['token'] ?? ''), !empty($_POST['rememberme']))) {
                    if (is_array($session) && !empty($session['token'])) HCCS_Sessions::revoke((string) $session['token']);
                    $error = __('A secure portal session could not be created. Please try again.', 'helpcenter-communication-suite');
                } else {
                    // The portal now issues only its scoped HttpOnly session cookie.
                    // REST and workspace requests resolve identity through the session bridge.
                    wp_set_current_user((int) $user->ID);
                    do_action('wp_login', $user->user_login, $user);
                    wp_safe_redirect(home_url('/' . ($area === 'admin' ? 'control' : 'workspace') . '/'));
                    exit;
                }
                exit;
            }
        }
        self::html_start($title);
        echo '<main class="hccs-auth"><h1>' . esc_html($title) . '</h1><p>' . esc_html__('Sign in with your existing HelpCenter agent or administrator account.', 'helpcenter-communication-suite') . '</p>';
        if ($error !== '') echo '<div class="hccs-error" role="alert">' . esc_html($error) . '</div>';
        echo '<form method="post" autocomplete="on">';
        wp_nonce_field('hccs_' . $area . '_login', 'hccs_login_nonce');
        echo '<label>' . esc_html__('Username or email', 'helpcenter-communication-suite') . '<input name="log" type="text" autocomplete="username" required></label>';
        echo '<label>' . esc_html__('Password', 'helpcenter-communication-suite') . '<input name="pwd" type="password" autocomplete="current-password" required></label>';
        echo '<label class="hccs-remember"><input name="rememberme" type="checkbox" value="1"> ' . esc_html__('Remember me', 'helpcenter-communication-suite') . '</label>';
        echo '<button type="submit">' . esc_html__('Sign in', 'helpcenter-communication-suite') . '</button></form>';
        // Use WordPress's existing password-reset flow; reset completion runs
        // the normal password hooks that revoke every scoped suite session.
        $recovery_url = wp_lostpassword_url(home_url('/' . ($area === 'admin' ? 'control' : 'workspace') . '/login/'));
        echo '<p class="hccs-password-recovery"><a href="' . esc_url($recovery_url) . '">' . esc_html__('Forgot your password?', 'helpcenter-communication-suite') . '</a></p>';
        echo '</main>';
        self::html_end();
    }

    private static function workspace_page(string $area, string $route = ''): void {
        if ($area === 'admin') {
            self::admin_workspace();
            return;
        }
        self::agent_workspace($route === 'agent-team' ? 'team' : 'mail');
    }

    private static function admin_workspace(): void {
        $view = sanitize_key(wp_unslash($_GET['view'] ?? 'overview'));
        if (!in_array($view, array('overview', 'conversations', 'inboxes', 'teams', 'delivery', 'delivery-events', 'audit', 'integration', 'senders', 'attachments', 'inbound-log', 'retention', 'health'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!HCCS_Authorization::can_manage_suite()) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $action = sanitize_key(wp_unslash($_POST['hccs_portal_action']));
            if ($action === 'save_thread_view' || $action === 'delete_thread_view') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_thread_saved_views')) {
                    wp_die(esc_html__('The saved-view form expired. Refresh the queue and try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'conversations';
                $_GET['queue'] = sanitize_key(wp_unslash($_POST['queue'] ?? 'unassigned'));
                if ($action === 'save_thread_view') {
                    $view_filters = array();
                    foreach (array('q', 'priority', 'sort', 'date_from', 'date_to') as $filter_key) {
                        $value = $_POST[$filter_key] ?? '';
                        $view_filters[$filter_key] = is_scalar($value) ? sanitize_text_field(wp_unslash((string) $value)) : '';
                    }
                    $result = HCCS_Threads::save_thread_view(
                        get_current_user_id(),
                        'admin',
                        is_scalar($_POST['saved_view_name'] ?? null) ? (string) wp_unslash($_POST['saved_view_name']) : '',
                        $view_filters
                    );
                    if (is_wp_error($result)) {
                        $notice = $result->get_error_message();
                        $notice_type = 'error';
                    } else {
                        $notice = __('The conversation filter view has been saved to your account.', 'helpcenter-communication-suite');
                    }
                    $_GET = array_merge($_GET, $view_filters);
                } else {
                    $result = HCCS_Threads::delete_thread_view(get_current_user_id(), 'admin', sanitize_key(wp_unslash($_POST['saved_view_id'] ?? '')));
                    if (is_wp_error($result)) {
                        $notice = $result->get_error_message();
                        $notice_type = 'error';
                    } else {
                        $notice = __('The saved conversation view has been deleted.', 'helpcenter-communication-suite');
                    }
                }
            } elseif ($action === 'retry_delivery') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_delivery_retry')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'delivery';
                $result = HCCS_Admin::retry_delivery_record(absint($_POST['outbox_id'] ?? 0));
                $notice = $result === 'queued' ? __('Failed message queued for a fresh delivery attempt.', 'helpcenter-communication-suite') : ($result === 'invalid' ? __('This delivery cannot be retried. Refresh the queue and check its current status.', 'helpcenter-communication-suite') : __('Could not update the outbox record. Please refresh and retry.', 'helpcenter-communication-suite'));
                if ($result !== 'queued') $notice_type = 'error';
            } elseif ($action === 'reconcile_delivery_events') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_delivery_reconcile')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'delivery-events';
                $result = HCCS_Delivery_Webhook::reconcile_unmatched(100);
                $notice = sprintf(
                    __('Reconciliation finished: %1$d matched, %2$d ambiguous, %3$d still unmatched, %4$d failed.', 'helpcenter-communication-suite'),
                    (int) ($result['matched'] ?? 0),
                    (int) ($result['ambiguous'] ?? 0),
                    (int) ($result['unmatched'] ?? 0),
                    (int) ($result['failed'] ?? 0)
                );
                if (!empty($result['failed'])) $notice_type = 'error';
            } elseif ($action === 'verify_audit_chain') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_audit_verify')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'audit';
                $result = HCCS_Audit_Admin::verify_chain();
                $notice = sprintf(
                    __('Audit verification: %1$d verified links, %2$d legacy records, %3$d integrity issues.', 'helpcenter-communication-suite'),
                    (int) ($result['checked'] ?? 0),
                    (int) ($result['legacy'] ?? 0),
                    (int) ($result['issues'] ?? 0)
                );
                if (($result['status'] ?? '') !== 'ok') $notice_type = 'error';
            } elseif ($action === 'export_audit_csv') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_audit_export')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                self::export_audit_csv();
            } elseif ($action === 'save_integration') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_integration')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'integration';
                $input = array();
                foreach (array('mail_transport', 'smtp2go_api_key', 'cloudflare_api_token', 'cloudflare_account_id', 'cloudflare_domain', 'cloudflare_worker_name', 'clamav_enabled', 'clamav_socket', 'clamav_timeout') as $field) {
                    if (!array_key_exists($field, $_POST)) {
                        continue;
                    }
                    $value = $_POST[$field];
                    $input[$field] = is_scalar($value) ? (string) wp_unslash($value) : '';
                }
                $saved = HCCS_Integrations::save_from_admin($input);
                if (is_wp_error($saved)) {
                    $notice = $saved->get_error_message();
                    $notice_type = 'error';
                } else {
                    HCCS_Inboxes::audit('integration.settings_saved', 'integration', 0, array(
                        'mail_transport' => sanitize_key((string) ($input['mail_transport'] ?? HCCS_Integrations::settings()['mail_transport'] ?? 'auto')),
                        'smtp2go_key_submitted' => !empty($input['smtp2go_api_key']),
                        'cloudflare_token_submitted' => !empty($input['cloudflare_api_token']),
                        'cloudflare_domain' => sanitize_text_field((string) ($input['cloudflare_domain'] ?? '')),
                    ));
                    $notice = __('Integration settings saved securely. Secret values are encrypted and never shown again.', 'helpcenter-communication-suite');
                }
            } elseif ($action === 'test_smtp2go') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_smtp2go_test')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'integration';
                $result = HCCS_Integrations::test_smtp2go();
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } else {
                    $notice = (string) ($result['message'] ?? __('SMTP2GO connection test passed.', 'helpcenter-communication-suite'));
                }
            } elseif ($action === 'register_smtp2go_webhook') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_smtp2go_webhook')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'integration';
                $result = HCCS_Integrations::register_smtp2go_webhook();
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } else {
                    $notice = __('SMTP2GO delivery webhook registered. Delivery events will be sent to this site’s authenticated webhook endpoint.', 'helpcenter-communication-suite');
                }
            } elseif ($action === 'test_wordpress_mailer') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_mailer_test')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'integration';
                $result = HCCS_Integrations::test_wordpress_mailer((string) wp_unslash($_POST['test_recipient'] ?? ''));
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } else {
                    $notice = (string) ($result['message'] ?? __('WordPress mailer accepted the test email.', 'helpcenter-communication-suite'));
                }
            } elseif ($action === 'connect_cloudflare') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_cloudflare_connect')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'integration';
                $result = HCCS_Integrations::connect_cloudflare();
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } else {
                    $notice = sprintf(__('Cloudflare connected. Account: %1$s · Domain: %2$s. No DNS records have been changed.', 'helpcenter-communication-suite'), (string) ($result['account_name'] ?? ''), (string) ($result['domain'] ?? ''));
                }
            } elseif ($action === 'test_clamav') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_clamav_test')) {
                    wp_die(esc_html__('The scanner test request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'integration';
                $result = HCCS_Integrations::test_clamav();
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } else {
                    $notice = (string) ($result['message'] ?? __('ClamAV scanner test passed.', 'helpcenter-communication-suite'));
                }
            } elseif ($action === 'test_cloudflare_worker') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_cloudflare_worker_test')) {
                    wp_die(esc_html__('The Worker test request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'integration';
                $result = HCCS_Integrations::test_cloudflare_worker();
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } else {
                    $notice = (string) ($result['message'] ?? __('Cloudflare Worker health check passed.', 'helpcenter-communication-suite'));
                }
            } elseif ($action === 'setup_cloudflare_inbound') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_cloudflare_setup')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'integration';
                $confirmed = isset($_POST['confirm_cloudflare_dns_change']) && (string) wp_unslash($_POST['confirm_cloudflare_dns_change']) === '1';
                $result = HCCS_Integrations::setup_cloudflare_email_routing($confirmed);
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } else {
                    $created = count((array) ($result['created'] ?? array()));
                    $existing = count((array) ($result['already_configured'] ?? array()));
                    $conflicts = count((array) ($result['conflicts'] ?? array()));
                    $notice = sprintf(__('Inbound Worker deployed. %1$d recipient route(s) created, %2$d already configured, %3$d conflict(s) require review.', 'helpcenter-communication-suite'), $created, $existing, $conflicts);
                    if ($conflicts > 0) $notice_type = 'error';
                    HCCS_Inboxes::audit('integration.cloudflare_inbound_setup_finished', 'integration', 0, array(
                        'domain' => sanitize_text_field((string) ($result['domain'] ?? '')),
                        'routes_created' => $created,
                        'routes_existing' => $existing,
                        'routes_conflicted' => $conflicts,
                        'external_mx_before_enable' => count((array) ($result['external_mx_records_before_enable'] ?? array())),
                    ));
                }
            } elseif (in_array($action, array('add_sender_domain', 'refresh_sender_domain', 'add_sender_email', 'refresh_sender_email'), true)) {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_sender_verification')) {
                    wp_die(esc_html__('The sender verification request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'senders';
                $sender_value = sanitize_text_field(wp_unslash($_POST['sender_value'] ?? ''));
                if ($action === 'add_sender_domain') {
                    $result = HCCS_Sender_Verification::add_domain($sender_value);
                } elseif ($action === 'refresh_sender_domain') {
                    $result = HCCS_Sender_Verification::refresh_domain($sender_value);
                } elseif ($action === 'add_sender_email') {
                    $result = HCCS_Sender_Verification::request_email($sender_value);
                } else {
                    $result = HCCS_Sender_Verification::refresh_email($sender_value);
                }
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } else {
                    $verified = !empty($result['verified']) || (($result['status'] ?? '') === 'verified');
                    $notice = $verified
                        ? __('SMTP2GO confirmed this sender identity as verified. It can be used by the direct SMTP2GO transport.', 'helpcenter-communication-suite')
                        : __('The sender identity has been registered with SMTP2GO. Complete the displayed DNS/email verification with your provider, then refresh its status here.', 'helpcenter-communication-suite');
                    if (!$verified) $notice_type = 'warning';
                }
            } elseif ($action === 'save_retention_policy') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_retention')) {
                    wp_die(esc_html__('The retention policy form expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'retention';
                $input = is_array($_POST['retention'] ?? null) ? wp_unslash($_POST['retention']) : array();
                $retention = array();
                foreach (array('audit_days', 'quarantine_days', 'inbound_event_days') as $key) {
                    $value = absint($input[$key] ?? 0);
                    $retention[$key] = in_array($value, array(0, 30, 90, 180, 365), true) ? $value : 0;
                }
                update_option('hccs_retention_policy', $retention, false);
                HCCS_Inboxes::audit('retention.policy_updated', 'retention_policy', 0, $retention);
                $notice = __('Retention policy settings saved.', 'helpcenter-communication-suite');
            } elseif ($action === 'cleanup_inbound_events') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_retention_cleanup')) {
                    wp_die(esc_html__('The cleanup request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'retention';
                $result = HCCS_Retention_Admin::cleanup_events_for_portal(get_current_user_id());
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } else {
                    $notice = sprintf(__('Deleted %1$d old inbound diagnostic event(s).', 'helpcenter-communication-suite'), (int) $result['deleted']);
                    if (!empty($result['remaining_batch'])) $notice .= ' ' . __('The 1,000-row batch limit was reached; review the updated preview before running cleanup again.', 'helpcenter-communication-suite');
                }
            } elseif ($action === 'rescan_attachment') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_attachment_rescan')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'attachments';
                $ok = HCCS_Scanner::request_rescan(absint($_POST['attachment_id'] ?? 0), sanitize_key(wp_unslash($_POST['attachment_kind'] ?? '')));
                $notice = $ok ? __('Attachment queued for scanning. It remains blocked until a trusted scanner clears it.', 'helpcenter-communication-suite') : __('The attachment could not be queued for scanning.', 'helpcenter-communication-suite');
                if (!$ok) $notice_type = 'error';
            } elseif ($action === 'delete_quarantined_attachment') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_attachment_delete')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'attachments';
                $result = HCCS_Attachments::delete_quarantined(absint($_POST['attachment_id'] ?? 0), sanitize_key(wp_unslash($_POST['attachment_kind'] ?? '')));
                $notice = is_wp_error($result) ? __('The quarantined attachment could not be deleted.', 'helpcenter-communication-suite') : __('The quarantined attachment and encrypted file were deleted.', 'helpcenter-communication-suite');
                if (is_wp_error($result)) $notice_type = 'error';
            } elseif ($action === 'reopen_thread') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_thread_reopen')) {
                    wp_die(esc_html__('The reopen form expired. Refresh and try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'conversations';
                $_GET['queue'] = 'open';
                $result = HCCS_Threads::reopen_for_admin(absint($_POST['thread_id'] ?? 0));
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } else {
                    $notice = __('The conversation has been reopened and returned to the open queue.', 'helpcenter-communication-suite');
                }
            } elseif ($action === 'bulk_assign_threads') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_thread_bulk_assignment')) {
                    wp_die(esc_html__('The bulk assignment form expired. Refresh the queue and try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'conversations';
                $_GET['queue'] = sanitize_key(wp_unslash($_POST['queue'] ?? 'unassigned'));
                $selected_ids = isset($_POST['thread_ids']) && is_array($_POST['thread_ids']) ? array_map('absint', wp_unslash($_POST['thread_ids'])) : array();
                $result = HCCS_Threads::bulk_assign_to_agent($selected_ids, (int) ($_POST['assigned_user_id'] ?? 0));
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } elseif ((int) $result['changed_count'] === 0) {
                    $notice = __('No assignment changes were needed for the selected conversations.', 'helpcenter-communication-suite');
                } else {
                    $notice = sprintf(
                        __('Bulk assignment updated %d conversation(s).', 'helpcenter-communication-suite'),
                        (int) $result['changed_count']
                    );
                }
            } elseif ($action === 'assign_thread') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_thread_assignment')) {
                    wp_die(esc_html__('The assignment form expired. Refresh and try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'conversations';
                $result = HCCS_Threads::assign_to_agent(
                    absint($_POST['thread_id'] ?? 0),
                    (int) ($_POST['assigned_user_id'] ?? 0)
                );
                if (is_wp_error($result)) {
                    $notice = $result->get_error_message();
                    $notice_type = 'error';
                } elseif (empty($result['changed'])) {
                    $notice = __('This conversation already has that assignment.', 'helpcenter-communication-suite');
                } else {
                    $notice = !empty($result['assigned_user_id'])
                        ? __('The conversation has been assigned to the selected agent.', 'helpcenter-communication-suite')
                        : __('The conversation has been returned to the unassigned queue.', 'helpcenter-communication-suite');
                }
            } elseif ($action === 'create_inbox') {
                if (!isset($_POST['hccs_portal_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_portal_nonce'])), 'hccs_portal_inbox')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $result = HCCS_Inboxes::create(wp_unslash($_POST));
                $view = 'inboxes';
                $notice = is_wp_error($result) ? $result->get_error_message() : __('The inbox has been registered.', 'helpcenter-communication-suite');
                if (is_wp_error($result)) $notice_type = 'error';
            } else {
                if (!isset($_POST['hccs_team_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hccs_team_nonce'])), 'hccs_portal_team')) {
                    wp_die(esc_html__('The request expired. Please try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
                }
                $view = 'teams';
                if ($action === 'create_team') {
                    $result = HCCS_Teams::create(wp_unslash($_POST));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The email team has been created.', 'helpcenter-communication-suite');
                } elseif ($action === 'save_team_member') {
                    $result = HCCS_Teams::save_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0), !empty($_POST['is_manager']), !empty($_POST['is_eligible']), absint($_POST['max_open_threads'] ?? 0));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('Team membership has been saved.', 'helpcenter-communication-suite');
                } elseif ($action === 'remove_team_member') {
                    $removed = HCCS_Teams::remove_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0));
                    $notice = $removed ? __('The agent was removed from this email team.', 'helpcenter-communication-suite') : __('No team membership was changed.', 'helpcenter-communication-suite');
                } elseif ($action === 'save_inbox_route') {
                    $result = HCCS_Teams::save_inbox_route(
                        absint($_POST['inbox_id'] ?? 0),
                        sanitize_key(wp_unslash($_POST['route_mode'] ?? 'team')),
                        absint($_POST['team_id'] ?? 0),
                        sanitize_key(wp_unslash($_POST['pool_key'] ?? ''))
                    );
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('Inbox routing has been saved.', 'helpcenter-communication-suite');
                } elseif ($action === 'update_team') {
                    $result = HCCS_Teams::update_team(absint($_POST['team_id'] ?? 0), sanitize_text_field(wp_unslash($_POST['team_name'] ?? '')), sanitize_key(wp_unslash($_POST['status'] ?? 'active')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('Team details and status have been saved. Existing memberships and inbox routes were preserved.', 'helpcenter-communication-suite');
                } elseif ($action === 'create_pool') {
                    $result = HCCS_Teams::create_pool(array('pool_name' => wp_unslash($_POST['pool_name'] ?? ''), 'pool_key' => wp_unslash($_POST['pool_key'] ?? '')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The named agent pool has been created.', 'helpcenter-communication-suite');
                } elseif ($action === 'update_pool') {
                    $result = HCCS_Teams::update_pool(sanitize_key(wp_unslash($_POST['pool_key'] ?? '')), sanitize_text_field(wp_unslash($_POST['pool_name'] ?? '')), sanitize_key(wp_unslash($_POST['status'] ?? 'active')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('Pool details and status have been saved. Its stable key and inbox route references were preserved.', 'helpcenter-communication-suite');
                } elseif ($action === 'save_pool_member') {
                    $result = HCCS_Teams::save_pool_member(
                        sanitize_key(wp_unslash($_POST['pool_key'] ?? '')),
                        absint($_POST['user_id'] ?? 0),
                        !empty($_POST['is_eligible'])
                    );
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('Pool membership has been saved.', 'helpcenter-communication-suite');
                } elseif ($action === 'remove_pool_member') {
                    $removed = HCCS_Teams::remove_pool_member(
                        sanitize_key(wp_unslash($_POST['pool_key'] ?? '')),
                        absint($_POST['user_id'] ?? 0)
                    );
                    $notice = $removed ? __('The agent was removed from this pool.', 'helpcenter-communication-suite') : __('No pool membership was changed.', 'helpcenter-communication-suite');
                } elseif ($action === 'save_agent_presence') {
                    $result = HCCS_Teams::set_agent_presence(absint($_POST['user_id'] ?? 0), sanitize_key(wp_unslash($_POST['availability_status'] ?? 'unavailable')), absint($_POST['max_open_threads'] ?? 10));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('Email availability and capacity have been saved.', 'helpcenter-communication-suite');
                } else {
                    $notice = __('Unknown team-management action.', 'helpcenter-communication-suite');
                    $notice_type = 'error';
                }
                if (isset($result) && is_wp_error($result)) $notice_type = 'error';
            }
        }

        self::html_start(__('Communication Suite administration', 'helpcenter-communication-suite'));
        self::portal_header('admin');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/control/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'conversations' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'conversations', home_url('/control/'))) . '">' . esc_html__('Conversations', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/control/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'teams' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'teams', home_url('/control/'))) . '">' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'delivery' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'delivery', home_url('/control/'))) . '">' . esc_html__('Delivery queue', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'delivery-events' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'delivery-events', home_url('/control/'))) . '">' . esc_html__('Delivery events', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'audit' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'audit', home_url('/control/'))) . '">' . esc_html__('Audit history', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'integration' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'integration', home_url('/control/'))) . '">' . esc_html__('Integration', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'senders' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'senders', home_url('/control/'))) . '">' . esc_html__('Sender verification', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'attachments' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'attachments', home_url('/control/'))) . '">' . esc_html__('Attachment security', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inbound-log' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inbound-log', home_url('/control/'))) . '">' . esc_html__('Inbound log', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'retention' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'retention', home_url('/control/'))) . '">' . esc_html__('Retention', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'health' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'health', home_url('/control/'))) . '">' . esc_html__('System health', 'helpcenter-communication-suite') . '</a></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'conversations') {
            self::admin_conversations_screen(sanitize_key(wp_unslash($_GET['queue'] ?? 'unassigned')));
        } elseif ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } elseif ($view === 'teams') {
            self::admin_teams_screen();
        } elseif ($view === 'delivery') {
            self::admin_delivery_screen();
        } elseif ($view === 'delivery-events') {
            self::admin_delivery_events_screen();
        } elseif ($view === 'audit') {
            self::admin_audit_screen();
        } elseif ($view === 'integration') {
            self::admin_integration_screen();
        } elseif ($view === 'senders') {
            self::admin_senders_screen();
        } elseif ($view === 'attachments') {
            self::admin_attachment_security_screen();
        } elseif ($view === 'inbound-log') {
            self::admin_inbound_log_screen();
        } elseif ($view === 'retention') {
            self::admin_retention_screen();
        } elseif ($view === 'health') {
            self::admin_health_screen();
        } else {
            global $wpdb;
            $table = $wpdb->prefix . 'hccs_inboxes';
            $inbox_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
            $thread_table = $wpdb->prefix . 'hccs_threads';
            $thread_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$thread_table}");
            echo '<h1>' . esc_html__('Administration overview', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Manage company inboxes and the email operations workspace separately from the main website administration.', 'helpcenter-communication-suite') . '</p>';
            echo '<div class="hccs-stats"><section class="hccs-panel"><small>' . esc_html__('Registered inboxes', 'helpcenter-communication-suite') . '</small><strong>' . esc_html((string) $inbox_count) . '</strong></section><section class="hccs-panel"><small>' . esc_html__('Email threads', 'helpcenter-communication-suite') . '</small><strong>' . esc_html((string) $thread_count) . '</strong></section></div>';
            echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox administration', 'helpcenter-communication-suite') . '</h2><p>' . esc_html__('Register the receiving company addresses here. This action does not alter DNS or MX records.', 'helpcenter-communication-suite') . '</p><a class="hccs-button" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/control/'))) . '">' . esc_html__('Manage email inboxes', 'helpcenter-communication-suite') . '</a></section>';
        }
        echo '</main>';
        self::html_end();
    }

    /**
     * Supervisor queue for reviewing and manually assigning customer email.
     * Agents only see conversations assigned to them in /workspace/.
     */
    private static function admin_conversations_screen(string $filter = 'unassigned'): void {
        $filter = in_array($filter, array('unassigned', 'open', 'closed', 'all'), true) ? $filter : 'unassigned';
        $list_filters = array(
            'q' => isset($_GET['q']) && is_scalar($_GET['q']) ? sanitize_text_field(wp_unslash($_GET['q'])) : '',
            'priority' => isset($_GET['priority']) && is_scalar($_GET['priority']) ? sanitize_key(wp_unslash($_GET['priority'])) : 'all',
            'sort' => isset($_GET['sort']) && is_scalar($_GET['sort']) ? sanitize_key(wp_unslash($_GET['sort'])) : 'recent',
            'date_from' => isset($_GET['date_from']) && is_scalar($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '',
            'date_to' => isset($_GET['date_to']) && is_scalar($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '',
        );
        $page = isset($_GET['page']) && is_scalar($_GET['page']) ? absint($_GET['page']) : 1;
        $per_page = isset($_GET['per_page']) && is_scalar($_GET['per_page']) ? absint($_GET['per_page']) : 25;
        $page_data = HCCS_Threads::for_admin_page($filter, $list_filters, $page, $per_page);
        $rows = $page_data['items'];
        $saved_views = HCCS_Threads::saved_thread_views(get_current_user_id(), 'admin');
        $agents = HCCS_Teams::agent_presence();
        $selected_thread_id = absint($_GET['thread'] ?? 0);
        $selected_detail = $selected_thread_id ? HCCS_Threads::get_for_admin($selected_thread_id) : null;
        $labels = array(
            'unassigned' => __('Unassigned', 'helpcenter-communication-suite'),
            'open' => __('All open', 'helpcenter-communication-suite'),
            'closed' => __('Closed', 'helpcenter-communication-suite'),
            'all' => __('All conversations', 'helpcenter-communication-suite'),
        );

        echo '<h1>' . esc_html__('Customer email conversations', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('Review incoming email, assign or reassign a conversation to a support agent, or return it to the unassigned queue. Agents only receive threads assigned to their own account.', 'helpcenter-communication-suite') . '</p>';
        echo '<div class="hccs-nav" style="margin:0 0 18px">';
        foreach ($labels as $key => $label) {
            echo '<a class="' . ($filter === $key ? 'active' : '') . '" href="' . esc_url(add_query_arg(array('view' => 'conversations', 'queue' => $key), home_url('/control/'))) . '">' . esc_html($label) . '</a>';
        }
        echo '</div>';
        echo '<section class="hccs-panel" style="margin-bottom:16px"><form method="get" action="' . esc_url(home_url('/control/')) . '" class="hccs-form" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;align-items:end">';
        echo '<input type="hidden" name="view" value="conversations"><input type="hidden" name="queue" value="' . esc_attr($filter) . '">';
        echo '<label>' . esc_html__('Search', 'helpcenter-communication-suite') . '<input type="search" name="q" maxlength="120" placeholder="' . esc_attr__('Customer, email or subject', 'helpcenter-communication-suite') . '" value="' . esc_attr($list_filters['q']) . '"></label>';
        echo '<label>' . esc_html__('Priority', 'helpcenter-communication-suite') . '<select name="priority">';
        foreach (array('all' => __('All priorities', 'helpcenter-communication-suite'), 'urgent' => __('Urgent', 'helpcenter-communication-suite'), 'high' => __('High', 'helpcenter-communication-suite'), 'normal' => __('Normal', 'helpcenter-communication-suite'), 'low' => __('Low', 'helpcenter-communication-suite')) as $priority_key => $priority_label) {
            echo '<option value="' . esc_attr($priority_key) . '" ' . selected($list_filters['priority'], $priority_key, false) . '>' . esc_html($priority_label) . '</option>';
        }
        echo '</select></label><label>' . esc_html__('Sort by', 'helpcenter-communication-suite') . '<select name="sort">';
        foreach (array('recent' => __('Newest activity', 'helpcenter-communication-suite'), 'oldest' => __('Oldest activity', 'helpcenter-communication-suite'), 'priority' => __('Priority', 'helpcenter-communication-suite'), 'customer' => __('Customer name', 'helpcenter-communication-suite')) as $sort_key => $sort_label) {
            echo '<option value="' . esc_attr($sort_key) . '" ' . selected($list_filters['sort'], $sort_key, false) . '>' . esc_html($sort_label) . '</option>';
        }
        echo '</select></label><label>' . esc_html__('From date', 'helpcenter-communication-suite') . '<input type="date" name="date_from" value="' . esc_attr($list_filters['date_from']) . '"></label>';
        echo '<label>' . esc_html__('To date', 'helpcenter-communication-suite') . '<input type="date" name="date_to" value="' . esc_attr($list_filters['date_to']) . '"></label>';
        echo '<label>' . esc_html__('Rows per page', 'helpcenter-communication-suite') . '<select name="per_page">';
        foreach (array(10, 25, 50) as $size) echo '<option value="' . esc_attr((string) $size) . '" ' . selected($page_data['per_page'], $size, false) . '>' . esc_html((string) $size) . '</option>';
        echo '</select></label>';
        echo '<div style="display:flex;gap:8px;align-items:end"><button class="hccs-button" type="submit">' . esc_html__('Apply filters', 'helpcenter-communication-suite') . '</button><a class="hccs-back" href="' . esc_url(add_query_arg(array('view'=>'conversations','queue'=>$filter), home_url('/control/'))) . '">' . esc_html__('Clear', 'helpcenter-communication-suite') . '</a></div></form></section>';
        echo '<section class="hccs-panel" style="margin-bottom:16px"><form method="post" class="hccs-form" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap">';
        echo '<input type="hidden" name="hccs_portal_action" value="save_thread_view"><input type="hidden" name="queue" value="' . esc_attr($filter) . '">';
        foreach ($list_filters as $key => $value) echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '">';
        wp_nonce_field('hccs_portal_thread_saved_views', 'hccs_portal_nonce');
        echo '<label>' . esc_html__('Save current filters as', 'helpcenter-communication-suite') . '<input type="text" name="saved_view_name" maxlength="48" required placeholder="' . esc_attr__('e.g. Urgent customer emails', 'helpcenter-communication-suite') . '"></label>';
        echo '<button class="hccs-button" type="submit">' . esc_html__('Save view', 'helpcenter-communication-suite') . '</button></form>';
        if ($saved_views) {
            echo '<div class="hccs-saved-thread-views"><strong>' . esc_html__('Your saved views', 'helpcenter-communication-suite') . '</strong><div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">';
            foreach ($saved_views as $saved_view) {
                $saved_url = add_query_arg(array_merge(array('view'=>'conversations','queue'=>$filter,'page'=>1), $saved_view['filters']), home_url('/control/'));
                echo '<div class="hccs-saved-view-item"><a class="hccs-back" href="' . esc_url($saved_url) . '">' . esc_html($saved_view['name']) . '</a> <form method="post" style="display:inline">';
                echo '<input type="hidden" name="hccs_portal_action" value="delete_thread_view"><input type="hidden" name="saved_view_id" value="' . esc_attr($saved_view['id']) . '"><input type="hidden" name="queue" value="' . esc_attr($filter) . '">';
                wp_nonce_field('hccs_portal_thread_saved_views', 'hccs_portal_nonce');
                echo '<button type="submit" class="hccs-link-button" aria-label="' . esc_attr(sprintf(__('Delete saved view %s', 'helpcenter-communication-suite'), $saved_view['name'])) . '">×</button></form></div>';
            }
            echo '</div></div>';
        }
        echo '</section>';
        if ($selected_thread_id) {
            if (is_wp_error($selected_detail)) {
                echo '<div class="hccs-notice error">' . esc_html($selected_detail->get_error_message()) . '</div>';
            } else {
                $detail_thread = $selected_detail['thread'];
                echo '<section class="hccs-panel hccs-admin-thread-detail">';
                echo '<a class="hccs-back" href="' . esc_url(add_query_arg(array('view'=>'conversations','queue'=>$filter), home_url('/control/'))) . '">← ' . esc_html__('Back to conversation queue', 'helpcenter-communication-suite') . '</a>';
                echo '<h2>' . esc_html((string) ($detail_thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite'))) . '</h2>';
                echo '<p class="hccs-muted">' . esc_html((string) ($detail_thread['customer_name'] ?: $detail_thread['customer_email'])) . ' · #' . esc_html((string) $selected_thread_id) . ' · ' . esc_html((string) $detail_thread['inbox_email']) . '</p>';
                echo '<p class="hccs-muted">' . esc_html__('Assigned agent:', 'helpcenter-communication-suite') . ' ' . esc_html((string) ($detail_thread['assigned_agent_name'] ?: __('Unassigned', 'helpcenter-communication-suite'))) . ' · ' . esc_html__('Status:', 'helpcenter-communication-suite') . ' ' . esc_html((string) $detail_thread['status']) . '</p>';
                echo '<div class="hccs-message-list">';
                if (!$selected_detail['messages']) echo '<p class="hccs-muted">' . esc_html__('No customer-visible messages have been stored for this conversation yet.', 'helpcenter-communication-suite') . '</p>';
                foreach ($selected_detail['messages'] as $message) {
                    $outbound = (string) $message['direction'] === 'outbound';
                    $message_body = trim((string) ($message['text_body'] ?? ''));
                    if ($message_body === '' && !empty($message['html_body'])) $message_body = wp_strip_all_tags((string) $message['html_body']);
                    echo '<article class="hccs-message' . ($outbound ? ' mine' : '') . '">';
                    echo '<small><strong>' . esc_html($outbound ? __('Reply from team', 'helpcenter-communication-suite') : __('Customer email', 'helpcenter-communication-suite')) . '</strong> · ' . esc_html((string) $message['created_at']) . '</small>';
                    echo '<p class="hccs-muted">' . esc_html__('From:', 'helpcenter-communication-suite') . ' ' . esc_html((string) $message['sender_email']) . ' · ' . esc_html__('To:', 'helpcenter-communication-suite') . ' ' . esc_html((string) $message['recipient_email']) . '</p>';
                    echo '<div>' . nl2br(esc_html($message_body)) . '</div>';
                    echo '<small>' . esc_html__('Delivery:', 'helpcenter-communication-suite') . ' ' . esc_html((string) $message['delivery_status']) . ' · ' . esc_html((string) ($message['provider_delivery_status'] ?: 'unknown')) . '</small>';
                    if (!empty($message['attachments'])) {
                        echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                        foreach ($message['attachments'] as $attachment) {
                            $attachment_id = absint($attachment['attachment_id']);
                            if ((string) $attachment['scan_status'] === 'clean') {
                                $download = add_query_arg('_wpnonce', HCCS_Session_Auth::create_rest_nonce(), rest_url('hccs/v1/admin/attachments/' . $attachment_id));
                                echo '<li><a href="' . esc_url($download) . '">' . esc_html((string) $attachment['file_name']) . '</a> <small>' . esc_html(size_format((int) $attachment['file_size'])) . '</small></li>';
                            } else {
                                $scan_label = (string) $attachment['scan_status'] === 'quarantined'
                                    ? __('Quarantined — download blocked', 'helpcenter-communication-suite')
                                    : __('Security scan pending — download blocked', 'helpcenter-communication-suite');
                                echo '<li>' . esc_html((string) $attachment['file_name']) . ' <small>' . esc_html($scan_label) . '</small></li>';
                            }
                        }
                        echo '</ul></div>';
                    }
                    echo '</article>';
                }
                echo '</div></section>';
            }
        }
        $bulk_action_url = add_query_arg(array(
            'view' => 'conversations',
            'queue' => $filter,
            'q' => $list_filters['q'],
            'priority' => $list_filters['priority'],
            'sort' => $list_filters['sort'],
            'date_from' => $list_filters['date_from'],
            'date_to' => $list_filters['date_to'],
        ), home_url('/control/'));
        echo '<section class="hccs-panel">';
        if (in_array($filter, array('unassigned', 'open', 'all'), true)) {
            echo '<form id="hccs-bulk-thread-assignment" method="post" action="' . esc_url($bulk_action_url) . '" class="hccs-form" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:14px">';
            echo '<input type="hidden" name="hccs_portal_action" value="bulk_assign_threads"><input type="hidden" name="queue" value="' . esc_attr($filter) . '">';
            wp_nonce_field('hccs_portal_thread_bulk_assignment', 'hccs_portal_nonce');
            echo '<label>' . esc_html__('Assign selected conversations to', 'helpcenter-communication-suite') . '<select name="assigned_user_id"><option value="0">' . esc_html__('Unassigned', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) {
                echo '<option value="' . esc_attr((string) (int) $agent['user_id']) . '">' . esc_html((string) $agent['display_name'] . ' — ' . (string) $agent['availability_status']) . '</option>';
            }
            echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Apply to selected', 'helpcenter-communication-suite') . '</button><span class="hccs-muted">' . esc_html__('Select up to 50 active conversations below. The operation is all-or-nothing.', 'helpcenter-communication-suite') . '</span></form>';
        }
        echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr>';
        if (in_array($filter, array('unassigned', 'open', 'all'), true)) echo '<th>' . esc_html__('Select', 'helpcenter-communication-suite') . '</th>';
        echo '<th>' . esc_html__('Customer / subject', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Inbox', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Status', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Assigned agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Assignment', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="' . (in_array($filter, array('unassigned', 'open', 'all'), true) ? '6' : '5') . '">' . esc_html__('No conversations match these filters.', 'helpcenter-communication-suite') . '</td></tr>';
        }
        foreach ($rows as $row) {
            $thread_id = absint($row['thread_id']);
            $customer = (string) ($row['customer_name'] ?: $row['customer_email']);
            $subject = (string) ($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite'));
            $assigned_id = (int) ($row['assigned_user_id'] ?? 0);
            $assigned_name = (string) ($row['assigned_agent_name'] ?? '');
            $detail_url = add_query_arg(array('view'=>'conversations','queue'=>$filter,'thread'=>$thread_id),home_url('/control/'));
            echo '<tr>';
            if (in_array($filter, array('unassigned', 'open', 'all'), true)) {
                $can_bulk_assign = !in_array((string) $row['status'], array('closed', 'archived'), true);
                echo '<td>' . ($can_bulk_assign ? '<input type="checkbox" form="hccs-bulk-thread-assignment" name="thread_ids[]" value="' . esc_attr((string) $thread_id) . '" aria-label="' . esc_attr(sprintf(__('Select conversation %d', 'helpcenter-communication-suite'), $thread_id)) . '">' : '—') . '</td>';
            }
            echo '<td><strong><a href="' . esc_url($detail_url) . '">' . esc_html($customer) . '</a></strong><small>' . esc_html($subject) . '</small><small>#' . esc_html((string) $thread_id) . ' · ' . esc_html((string) $row['last_message_at']) . '</small></td>';
            echo '<td>' . esc_html((string) $row['inbox_email']) . '</td><td>' . esc_html(ucfirst((string) $row['status'])) . '<small>' . esc_html((string) $row['priority']) . '</small></td>';
            echo '<td>' . esc_html($assigned_name !== '' ? $assigned_name : ($assigned_id ? __('Agent account unavailable', 'helpcenter-communication-suite') : __('Unassigned', 'helpcenter-communication-suite'))) . '</td>';
            echo '<td>';
            if (!in_array((string) $row['status'], array('closed', 'archived'), true)) {
                echo '<form method="post" class="hccs-form" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">';
                echo '<input type="hidden" name="hccs_portal_action" value="assign_thread"><input type="hidden" name="thread_id" value="' . esc_attr((string) $thread_id) . '">';
                wp_nonce_field('hccs_portal_thread_assignment', 'hccs_portal_nonce');
                echo '<select name="assigned_user_id"><option value="0">' . esc_html__('Unassigned', 'helpcenter-communication-suite') . '</option>';
                $current_agent_found = false;
                foreach ($agents as $agent) {
                    $agent_id = (int) $agent['user_id'];
                    if ($agent_id === $assigned_id) $current_agent_found = true;
                    $agent_label = (string) $agent['display_name'] . ' — ' . (string) $agent['availability_status'];
                    echo '<option value="' . esc_attr((string) $agent_id) . '" ' . selected($assigned_id, $agent_id, false) . '>' . esc_html($agent_label) . '</option>';
                }
                if ($assigned_id > 0 && !$current_agent_found) {
                    echo '<option value="' . esc_attr((string) $assigned_id) . '" selected>' . esc_html($assigned_name !== '' ? $assigned_name . ' — ' . __('no longer eligible', 'helpcenter-communication-suite') : __('Current agent account unavailable', 'helpcenter-communication-suite')) . '</option>';
                }
                echo '</select><button class="hccs-button" type="submit">' . esc_html($assigned_id ? __('Update assignment', 'helpcenter-communication-suite') : __('Assign', 'helpcenter-communication-suite')) . '</button></form>';
            } elseif ((string) $row['status'] === 'closed') {
                echo '<form method="post" class="hccs-form"><input type="hidden" name="hccs_portal_action" value="reopen_thread"><input type="hidden" name="thread_id" value="' . esc_attr((string) $thread_id) . '">';
                wp_nonce_field('hccs_portal_thread_reopen', 'hccs_portal_nonce');
                echo '<button class="hccs-button" type="submit">' . esc_html__('Reopen conversation', 'helpcenter-communication-suite') . '</button></form>';
            } else {
                echo '<span class="hccs-muted">—</span>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div><p class="hccs-muted">' . esc_html__('Manual assignment is a supervisor override and does not change the inbox routing rule or an agent’s availability setting. Closed conversations can be reopened by a supervisor; archived threads remain read-only.', 'helpcenter-communication-suite') . '</p>';
        self::render_thread_pagination($page_data, home_url('/control/'), array_merge(array('view'=>'conversations','queue'=>$filter), $list_filters, array('per_page'=>$page_data['per_page'])));
        echo '</section>';
    }

    /**
     * Read-only delivery operations view. Mutating retry controls stay in the
     * legacy admin screen until the standalone nonce/redirect workflow is added.
     */
    private static function admin_delivery_screen(): void {
        global $wpdb;
        $outbox = $wpdb->prefix . 'hccs_outbox';
        $messages = $wpdb->prefix . 'hccs_messages';
        $threads = $wpdb->prefix . 'hccs_threads';
        $inboxes = $wpdb->prefix . 'hccs_inboxes';
        $counts = array();
        foreach (array('pending', 'processing', 'sent', 'failed') as $state) {
            $counts[$state] = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$outbox} WHERE event_type='email.send' AND aggregate_type='message' AND status=%s",
                $state
            ));
        }
        $rows = $wpdb->get_results(
            "SELECT o.outbox_id,o.status,o.attempts,o.available_at,o.created_at,
                    m.message_id,m.subject,m.recipient_email,m.delivery_status,m.provider_delivery_status,
                    t.thread_id,i.email_address AS inbox_email
             FROM {$outbox} o
             LEFT JOIN {$messages} m ON m.message_id=o.aggregate_id
             LEFT JOIN {$threads} t ON t.thread_id=m.thread_id
             LEFT JOIN {$inboxes} i ON i.inbox_id=t.inbox_id
             WHERE o.event_type='email.send' AND o.aggregate_type='message'
             ORDER BY o.outbox_id DESC LIMIT 50",
            ARRAY_A
        );
        echo '<h1>' . esc_html__('Email delivery operations', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('Live WordPress outbox state. “Sent” means SMTP2GO accepted the request; it is not a final mailbox-delivery confirmation.', 'helpcenter-communication-suite') . '</p>';
        echo '<div class="hccs-stats">';
        foreach ($counts as $state => $count) {
            echo '<section class="hccs-panel"><small>' . esc_html(ucfirst($state)) . '</small><strong>' . esc_html((string) $count) . '</strong></section>';
        }
        echo '</div><section class="hccs-panel"><h2>' . esc_html__('Recent delivery events', 'helpcenter-communication-suite') . '</h2><div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Message', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Inbox → recipient', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Queue state', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Attempts', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Next eligible attempt', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Action', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="6">' . esc_html__('No outbound email events yet.', 'helpcenter-communication-suite') . '</td></tr>';
        foreach ($rows as $row) {
            echo '<tr><td><strong>' . esc_html((string) ($row['subject'] ?: __('(no subject)', 'helpcenter-communication-suite'))) . '</strong><small>#' . esc_html((string) $row['message_id']) . ' · Thread #' . esc_html((string) $row['thread_id']) . '</small></td>';
            echo '<td>' . esc_html((string) $row['inbox_email']) . '<small>' . esc_html((string) $row['recipient_email']) . '</small></td>';
            echo '<td><strong>' . esc_html((string) $row['status']) . '</strong><small>' . esc_html((string) $row['delivery_status']) . ' · Provider: ' . esc_html((string) ($row['provider_delivery_status'] ?: 'unknown')) . '</small></td>';
            echo '<td>' . esc_html((string) $row['attempts']) . '</td><td>' . esc_html((string) $row['available_at']) . '</td><td>';
            if ((string) $row['status'] === 'failed' && !empty($row['message_id'])) {
                echo '<form method="post" action="' . esc_url(home_url('/control/')) . '">';
                echo '<input type="hidden" name="hccs_portal_action" value="retry_delivery"><input type="hidden" name="outbox_id" value="' . esc_attr((string) $row['outbox_id']) . '">';
                wp_nonce_field('hccs_portal_delivery_retry', 'hccs_portal_nonce');
                echo '<button class="hccs-button" type="submit">' . esc_html__('Retry delivery', 'helpcenter-communication-suite') . '</button></form>';
            } else {
                echo '<span class="hccs-muted">—</span>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div><p class="hccs-muted">' . esc_html__('Manual retry controls will be moved here after their standalone action and audit flow are validated. Existing WordPress admin controls remain available in the meantime.', 'helpcenter-communication-suite') . '</p></section>';
    }

    /**
     * Provider delivery events are operational records, not proof of mailbox
     * delivery. Unmatched and ambiguous events remain visible for safe review.
     */
    private static function admin_delivery_events_screen(): void {
        global $wpdb;
        $events = $wpdb->prefix . 'hccs_delivery_events';
        $messages = $wpdb->prefix . 'hccs_messages';
        $filter = sanitize_key(wp_unslash($_GET['match'] ?? 'all'));
        if (!in_array($filter, array('all', 'matched', 'unmatched'), true)) $filter = 'all';
        $matched = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$events} WHERE message_id IS NOT NULL");
        $unmatched = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$events} WHERE message_id IS NULL");
        $where = $filter === 'matched' ? 'WHERE e.message_id IS NOT NULL' : ($filter === 'unmatched' ? 'WHERE e.message_id IS NULL' : '');
        $rows = $wpdb->get_results(
            "SELECT e.delivery_event_id,e.provider_event_id,e.message_id,e.provider_email_id,e.provider_message_id,
                    e.event_type,e.event_time,e.recipient_email,e.detail_message,e.received_at,m.subject
             FROM {$events} e LEFT JOIN {$messages} m ON m.message_id=e.message_id
             {$where} ORDER BY e.delivery_event_id DESC LIMIT 75",
            ARRAY_A
        ) ?: array();
        echo '<h1>' . esc_html__('Provider delivery events', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('Events received from SMTP2GO. Unmatched events are never attached to a message unless provider identifiers resolve to exactly one candidate.', 'helpcenter-communication-suite') . '</p>';
        echo '<div class="hccs-stats"><section class="hccs-panel"><small>' . esc_html__('Matched events', 'helpcenter-communication-suite') . '</small><strong>' . esc_html((string) $matched) . '</strong></section><section class="hccs-panel"><small>' . esc_html__('Unmatched events', 'helpcenter-communication-suite') . '</small><strong>' . esc_html((string) $unmatched) . '</strong></section></div>';
        echo '<section class="hccs-panel"><div style="display:flex;gap:12px;align-items:center;justify-content:space-between;flex-wrap:wrap"><h2>' . esc_html__('Recent provider events', 'helpcenter-communication-suite') . '</h2><div>';
        foreach (array('all' => __('All', 'helpcenter-communication-suite'), 'matched' => __('Matched', 'helpcenter-communication-suite'), 'unmatched' => __('Unmatched', 'helpcenter-communication-suite')) as $key => $label) {
            echo '<a class="hccs-button" style="margin:0 4px 6px 0" href="' . esc_url(add_query_arg(array('view'=>'delivery-events','match'=>$key), home_url('/control/'))) . '">' . esc_html($label) . '</a>';
        }
        echo '</div></div>';
        if ($unmatched > 0) {
            echo '<form method="post" action="' . esc_url(home_url('/control/')) . '" style="margin:10px 0 18px">';
            echo '<input type="hidden" name="hccs_portal_action" value="reconcile_delivery_events">';
            wp_nonce_field('hccs_portal_delivery_reconcile', 'hccs_portal_nonce');
            echo '<button class="hccs-button" type="submit">' . esc_html__('Reconcile unmatched events (up to 100)', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Received (UTC)', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Provider event', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Event', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Message', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Recipient', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Details', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="6">' . esc_html__('No provider events match this filter.', 'helpcenter-communication-suite') . '</td></tr>';
        foreach ($rows as $row) {
            $event_id = (int) $row['delivery_event_id'];
            $message_id = (int) ($row['message_id'] ?? 0);
            echo '<tr><td><code>' . esc_html((string) $row['received_at']) . '</code></td>';
            echo '<td><code>#' . esc_html((string) $event_id) . '</code><small>' . esc_html((string) $row['provider_event_id']) . '</small></td>';
            echo '<td><strong>' . esc_html((string) $row['event_type']) . '</strong><small>' . esc_html((string) ($row['event_time'] ?: 'Provider time unavailable')) . '</small></td>';
            echo '<td>' . ($message_id ? '<strong>' . esc_html((string) ($row['subject'] ?: __('(no subject)', 'helpcenter-communication-suite'))) . '</strong><small>#' . esc_html((string) $message_id) . '</small>' : '<span class="hccs-muted">' . esc_html__('Unmatched', 'helpcenter-communication-suite') . '</span>');
            if (!empty($row['provider_email_id'])) echo '<small>Provider email: ' . esc_html((string) $row['provider_email_id']) . '</small>';
            if (!empty($row['provider_message_id'])) echo '<small>Message-ID: ' . esc_html((string) $row['provider_message_id']) . '</small>';
            echo '</td><td>' . esc_html((string) $row['recipient_email']) . '</td><td>' . esc_html((string) $row['detail_message']) . '</td></tr>';
        }
        echo '</tbody></table></div><p class="hccs-muted">' . esc_html__('Only a unique provider-ID match is linked. Ambiguous events remain unmatched for investigation; this screen does not guess or alter message recipients.', 'helpcenter-communication-suite') . '</p></section>';
    }

    /** Read-only, paginated operational audit history in the standalone control centre. */
    private static function admin_audit_screen(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_audit';
        $page = max(1, absint($_GET['paged'] ?? 1));
        $per_page = 30;
        $event = sanitize_text_field(wp_unslash($_GET['event'] ?? ''));
        $object = sanitize_key(wp_unslash($_GET['object'] ?? ''));
        $actor = absint($_GET['actor'] ?? 0);
        $where = array('1=1');
        $args = array();
        if ($event !== '') { $where[] = 'event_type LIKE %s'; $args[] = '%' . $wpdb->esc_like($event) . '%'; }
        if ($object !== '') { $where[] = 'object_type=%s'; $args[] = $object; }
        if ($actor > 0) { $where[] = 'actor_user_id=%d'; $args[] = $actor; }
        $where_sql = implode(' AND ', $where);
        $count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($count_sql, $args)) : $wpdb->get_var($count_sql));
        $rows_sql = "SELECT audit_id,actor_user_id,event_type,object_type,object_id,details_json,created_at
                     FROM {$table} WHERE {$where_sql} ORDER BY audit_id DESC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($rows_sql, array_merge($args, array($per_page, ($page - 1) * $per_page))), ARRAY_A) ?: array();
        echo '<h1>' . esc_html__('Audit history', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('Read-only record of security and operational events emitted by the Communication Suite. This is not a complete access log.', 'helpcenter-communication-suite') . '</p>';
        echo '<div style="display:flex;gap:10px;flex-wrap:wrap;margin:14px 0">';
        echo '<form method="post" action="' . esc_url(home_url('/control/')) . '"><input type="hidden" name="hccs_portal_action" value="verify_audit_chain">';
        wp_nonce_field('hccs_portal_audit_verify', 'hccs_portal_nonce');
        echo '<button class="hccs-button" type="submit">' . esc_html__('Verify audit integrity', 'helpcenter-communication-suite') . '</button></form>';
        echo '<form method="post" action="' . esc_url(home_url('/control/')) . '"><input type="hidden" name="hccs_portal_action" value="export_audit_csv">';
        wp_nonce_field('hccs_portal_audit_export', 'hccs_portal_nonce');
        echo '<input type="hidden" name="event" value="' . esc_attr($event) . '"><input type="hidden" name="object" value="' . esc_attr($object) . '"><input type="hidden" name="actor" value="' . esc_attr((string) $actor) . '">';
        echo '<button class="hccs-button" type="submit">' . esc_html__('Export filtered CSV (up to 10,000 rows)', 'helpcenter-communication-suite') . '</button></form></div>';
        echo '<form method="get" action="' . esc_url(home_url('/control/')) . '" class="hccs-form"><input type="hidden" name="view" value="audit">';
        echo '<label>' . esc_html__('Event contains', 'helpcenter-communication-suite') . '<input type="search" name="event" value="' . esc_attr($event) . '" placeholder="attachment.scan"></label>';
        echo '<label>' . esc_html__('Object type', 'helpcenter-communication-suite') . '<select name="object"><option value="">' . esc_html__('All objects', 'helpcenter-communication-suite') . '</option>';
        foreach (array('attachment'=>'Attachment','internal_attachment'=>'Internal attachment','message'=>'Message','thread'=>'Thread','team'=>'Team','inbox'=>'Inbox','integration'=>'Integration') as $key=>$label) echo '<option value="' . esc_attr($key) . '"' . selected($object,$key,false) . '>' . esc_html($label) . '</option>';
        echo '</select></label><label>' . esc_html__('Actor user ID', 'helpcenter-communication-suite') . '<input type="number" min="1" name="actor" value="' . ($actor ? esc_attr((string)$actor) : '') . '"></label><button class="hccs-button" type="submit">' . esc_html__('Filter history', 'helpcenter-communication-suite') . '</button></form>';
        echo '<section class="hccs-panel"><div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Time (UTC)', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Event', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Object', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Actor', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Details', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="5">' . esc_html__('No matching audit events.', 'helpcenter-communication-suite') . '</td></tr>';
        foreach ($rows as $row) {
            $details = json_decode((string) $row['details_json'], true);
            $details_text = is_array($details) ? wp_json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : (string) $row['details_json'];
            $actor_id = (int) $row['actor_user_id'];
            $user = $actor_id ? get_user_by('id', $actor_id) : false;
            $actor_label = $user ? $user->display_name . ' (#' . $actor_id . ')' : ($actor_id ? 'User #' . $actor_id : __('System', 'helpcenter-communication-suite'));
            echo '<tr><td><code>' . esc_html((string) $row['created_at']) . '</code></td><td><strong>' . esc_html((string) $row['event_type']) . '</strong><small>#' . esc_html((string) $row['audit_id']) . '</small></td>';
            echo '<td>' . esc_html((string) $row['object_type']) . ' #' . esc_html((string) $row['object_id']) . '</td><td>' . esc_html($actor_label) . '</td><td><code style="white-space:pre-wrap;word-break:break-word">' . esc_html((string) $details_text) . '</code></td></tr>';
        }
        echo '</tbody></table></div><p>' . esc_html(sprintf(_n('%s matching event', '%s matching events', $total, 'helpcenter-communication-suite'), number_format_i18n($total))) . '</p>';
        $pages = max(1, (int) ceil($total / $per_page));
        if ($pages > 1) {
            $base = add_query_arg(array('view'=>'audit','event'=>$event,'object'=>$object,'actor'=>$actor,'paged'=>'%#%'), home_url('/control/'));
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links(array('base'=>$base,'format'=>'','current'=>$page,'total'=>$pages))) . '</div></div>';
        }
        echo '</section>';
    }

    /** Store only the public Worker URL; all credentials remain in server secrets. */
    private static function admin_inbound_log_screen(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_inbound_events';
        $exists = (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
        echo '<h1>' . esc_html__('Inbound processing log', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('Recent inbound email authentication, MIME processing, persistence and assignment outcomes. Raw MIME, message bodies, attachment bytes and webhook secrets are never displayed.', 'helpcenter-communication-suite') . '</p>';
        if (!$exists) {
            echo '<div class="hccs-notice error">' . esc_html__('The inbound event table is not available. Confirm that the plugin database upgrade has completed.', 'helpcenter-communication-suite') . '</div>';
            return;
        }
        $allowed = array('authenticated','accepted','assigned','unassigned','skipped','rejected','failed','duplicate');
        $outcome = sanitize_key(wp_unslash($_GET['outcome'] ?? ''));
        if (!in_array($outcome, $allowed, true)) $outcome = '';
        $where = $outcome !== '' ? $wpdb->prepare('WHERE outcome=%s', $outcome) : '';
        $rows = $wpdb->get_results("SELECT inbound_event_id,request_id,stage,outcome,reason_code,detail_message,provider_message_id,sender_email,recipient_email,inbox_id,thread_id,message_id,attachment_count,created_at FROM {$table} {$where} ORDER BY inbound_event_id DESC LIMIT 100", ARRAY_A);
        $counts = array();
        foreach ($allowed as $state) {
            $counts[$state] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE outcome=%s AND created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR", $state));
        }
        echo '<div class="hccs-stats">';
        foreach ($counts as $state => $count) {
            echo '<section class="hccs-panel"><small>' . esc_html(ucfirst($state)) . ' · ' . esc_html__('Last 24 hours', 'helpcenter-communication-suite') . '</small><strong>' . esc_html(number_format_i18n($count)) . '</strong></section>';
        }
        echo '</div><section class="hccs-panel"><div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">';
        echo '<a class="hccs-button" href="' . esc_url(add_query_arg(array('view'=>'inbound-log'), home_url('/control/'))) . '">' . esc_html__('All outcomes', 'helpcenter-communication-suite') . '</a>';
        foreach ($allowed as $state) {
            echo '<a class="hccs-button" href="' . esc_url(add_query_arg(array('view'=>'inbound-log','outcome'=>$state), home_url('/control/'))) . '">' . esc_html(ucfirst($state)) . '</a>';
        }
        echo '</div><div class="hccs-table-wrap"><table class="hccs-table"><thead><tr>';
        foreach (array('Time (UTC)','Outcome','Stage','Reason','Sender','Recipient inbox','Thread / message','Attachments','Details') as $heading) echo '<th>' . esc_html($heading) . '</th>';
        echo '</tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="9">' . esc_html__('No inbound events match this filter.', 'helpcenter-communication-suite') . '</td></tr>';
        foreach ($rows as $row) {
            $status_color = in_array($row['outcome'], array('accepted','authenticated','assigned'), true) ? '#008a20' : (in_array($row['outcome'], array('rejected','failed'), true) ? '#b32d2e' : '#996800');
            $thread_message = sprintf('T%s / M%s', $row['thread_id'] ?: '—', $row['message_id'] ?: '—');
            echo '<tr><td>' . esc_html((string) $row['created_at']) . '</td>';
            echo '<td><strong style="color:' . esc_attr($status_color) . '">' . esc_html(strtoupper((string) $row['outcome'])) . '</strong></td>';
            echo '<td>' . esc_html((string) $row['stage']) . '</td><td>' . esc_html((string) $row['reason_code']) . '</td>';
            echo '<td>' . esc_html((string) ($row['sender_email'] ?: '—')) . '</td><td>' . esc_html((string) ($row['recipient_email'] ?: '—')) . '</td>';
            echo '<td>' . esc_html($thread_message) . '</td><td>' . esc_html((string) $row['attachment_count']) . '</td>';
            echo '<td><details><summary>' . esc_html__('View', 'helpcenter-communication-suite') . '</summary><p>' . esc_html((string) $row['detail_message']) . '</p><small>' . esc_html(sprintf('Event #%1$s · Request %2$s · Inbox %3$s · Provider Message-ID %4$s', $row['inbound_event_id'], $row['request_id'], $row['inbox_id'] ?: '—', $row['provider_message_id'] ?: '—')) . '</small></details></td></tr>';
        }
        echo '</tbody></table></div><p class="hccs-muted">' . esc_html__('Showing up to the latest 100 matching events. Events are retained until an administrator applies an approved retention policy.', 'helpcenter-communication-suite') . '</p></section>';
    }

    private static function admin_retention_screen(): void {
        global $wpdb;
        $settings = get_option('hccs_retention_policy', array());
        if (!is_array($settings)) $settings = array();
        $allowed = array(0, 30, 90, 180, 365);
        $days = array();
        foreach (array('audit_days','quarantine_days','inbound_event_days') as $key) {
            $value = absint($settings[$key] ?? 0);
            $days[$key] = in_array($value, $allowed, true) ? $value : 0;
        }
        $cutoff = static function (int $window): ?string {
            return $window > 0 ? gmdate('Y-m-d H:i:s', time() - ($window * DAY_IN_SECONDS)) : null;
        };
        $count = static function (string $table, string $where, string $date): int {
            global $wpdb;
            $exists = (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
            if (!$exists) return 0;
            return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where} AND created_at < %s", $date));
        };
        $audit_expired = $days['audit_days'] ? $count($wpdb->prefix . 'hccs_audit', '1=1', $cutoff($days['audit_days'])) : 0;
        $customer_expired = $days['quarantine_days'] ? $count($wpdb->prefix . 'hccs_attachments', "scan_status='quarantined'", $cutoff($days['quarantine_days'])) : 0;
        $internal_expired = $days['quarantine_days'] ? $count($wpdb->prefix . 'hccs_internal_attachments', "scan_status='quarantined'", $cutoff($days['quarantine_days'])) : 0;
        $inbound_expired = $days['inbound_event_days'] ? $count($wpdb->prefix . 'hccs_inbound_events', '1=1', $cutoff($days['inbound_event_days'])) : 0;

        echo '<h1>' . esc_html__('Retention policies', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('Configure retention windows and preview eligible records. Only inbound processing events have an explicit manual cleanup action in this version; audit history and quarantined attachments remain preview-only.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><form method="post" action="' . esc_url(home_url('/control/?view=retention')) . '" class="hccs-form">';
        echo '<input type="hidden" name="hccs_portal_action" value="save_retention_policy">';
        wp_nonce_field('hccs_portal_retention', 'hccs_portal_nonce');
        foreach (array(
            'audit_days' => __('Audit history retention', 'helpcenter-communication-suite'),
            'quarantine_days' => __('Quarantined attachment retention', 'helpcenter-communication-suite'),
            'inbound_event_days' => __('Inbound processing log retention', 'helpcenter-communication-suite'),
        ) as $key => $label) {
            echo '<label>' . esc_html($label) . '<select name="retention[' . esc_attr($key) . ']">';
            foreach ($allowed as $option) {
                $caption = $option === 0 ? __('Retain indefinitely', 'helpcenter-communication-suite') : sprintf(_n('%d day', '%d days', $option, 'helpcenter-communication-suite'), $option);
                echo '<option value="' . esc_attr((string) $option) . '" ' . selected($days[$key], $option, false) . '>' . esc_html($caption) . '</option>';
            }
            echo '</select></label>';
        }
        echo '<button class="hccs-button" type="submit">' . esc_html__('Save retention policy', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Expiry preview', 'helpcenter-communication-suite') . '</h2><div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Data category', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Retention window', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('UTC cutoff', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Eligible rows', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        foreach (array(
            array(__('Audit history', 'helpcenter-communication-suite'),$days['audit_days'],$audit_expired),
            array(__('Customer quarantined attachments', 'helpcenter-communication-suite'),$days['quarantine_days'],$customer_expired),
            array(__('Internal chat quarantined attachments', 'helpcenter-communication-suite'),$days['quarantine_days'],$internal_expired),
            array(__('Inbound diagnostic events', 'helpcenter-communication-suite'),$days['inbound_event_days'],$inbound_expired),
        ) as $item) {
            echo '<tr><td>' . esc_html($item[0]) . '</td><td>' . esc_html($item[1] ? sprintf(__('%d days', 'helpcenter-communication-suite'), $item[1]) : __('Disabled', 'helpcenter-communication-suite')) . '</td><td>' . esc_html($item[1] ? $cutoff($item[1]) : '—') . '</td><td>' . esc_html(number_format_i18n($item[2])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($days['inbound_event_days'] > 0) {
            echo '<form method="post" action="' . esc_url(home_url('/control/?view=retention')) . '" style="margin-top:14px"><input type="hidden" name="hccs_portal_action" value="cleanup_inbound_events">';
            wp_nonce_field('hccs_portal_retention_cleanup', 'hccs_portal_nonce');
            echo '<button class="hccs-button" type="submit" ' . disabled($inbound_expired < 1, true, false) . '>' . esc_html__('Clean eligible inbound events', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '<p class="hccs-muted">' . esc_html__('Cleanup is manual, administrator-authorized, capped at 1,000 rows per run and recorded in Audit History. This action does not delete messages, threads, clean attachments or audit-chain records. Database backups and hosting snapshots may retain copies beyond application cleanup.', 'helpcenter-communication-suite') . '</p></section>';
    }

    private static function admin_health_screen(): void {
        global $wpdb;
        $mail = HCCS_Integrations::mail_transport_status();
        $settings = HCCS_Integrations::settings();
        $cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        $next_outbox = wp_next_scheduled('hccs_process_outbox');
        $next_reconcile = wp_next_scheduled('hccs_reconcile_delivery_events');
        $outbox_table = $wpdb->prefix . 'hccs_outbox';
        $pending = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$outbox_table} WHERE status='pending'");
        $failed = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$outbox_table} WHERE status='failed'");
        $worker_state = sanitize_key((string) ($settings['cloudflare_worker_status'] ?? 'not_deployed'));
        $scanner_ready = class_exists('HCCS_Scanner') && HCCS_Scanner::clamav_configured();
        echo '<h1>' . esc_html__('System health', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('Operational status for mail transport, queue scheduling, inbound routing and attachment scanning. These are local configuration checks, not a substitute for live end-to-end testing.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Component', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Status', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Details', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        $items = array(
            array(__('Outbound mail transport','helpcenter-communication-suite'), ($mail['selected'] ?? 'unconfigured') !== 'unconfigured' ? 'READY' : 'ACTION REQUIRED', (string) ($mail['reason'] ?? '')),
            array(__('WordPress cron','helpcenter-communication-suite'), $cron_disabled ? 'ACTION REQUIRED' : 'CHECK', $cron_disabled ? __('DISABLE_WP_CRON is enabled. Configure server cron.','helpcenter-communication-suite') : __('Confirm the scheduler is actually executing.','helpcenter-communication-suite')),
            array(__('Outbound worker','helpcenter-communication-suite'), $next_outbox ? 'SCHEDULED' : 'MISSING', $next_outbox ? gmdate('Y-m-d H:i:s', $next_outbox) . ' UTC' : __('No worker event is scheduled.','helpcenter-communication-suite')),
            array(__('Delivery reconciliation','helpcenter-communication-suite'), $next_reconcile ? 'SCHEDULED' : 'MISSING', $next_reconcile ? gmdate('Y-m-d H:i:s', $next_reconcile) . ' UTC' : __('No reconciliation event is scheduled.','helpcenter-communication-suite')),
            array(__('Outbound queue','helpcenter-communication-suite'), $failed > 0 ? 'WARNING' : 'READY', sprintf(__('Pending: %1$d · Failed: %2$d','helpcenter-communication-suite'),$pending,$failed)),
            array(__('Cloudflare inbound Worker','helpcenter-communication-suite'), strtoupper($worker_state), !empty($settings['cloudflare_worker_url']) ? (string) $settings['cloudflare_worker_url'] : __('Not deployed.','helpcenter-communication-suite')),
            array(__('SMTP2GO delivery webhook','helpcenter-communication-suite'), sanitize_key((string) ($settings['smtp2go_webhook_status'] ?? 'not_configured')), !empty($settings['smtp2go_webhook_id']) ? 'ID ' . $settings['smtp2go_webhook_id'] : __('Not registered.','helpcenter-communication-suite')),
            array(__('Local ClamAV scanner','helpcenter-communication-suite'), $scanner_ready ? 'READY' : 'NOT DETECTED', $scanner_ready ? __('Local daemon socket detected. Run the scanner self-test.','helpcenter-communication-suite') : __('No usable local socket detected; attachments remain pending until a trusted scanner clears them.','helpcenter-communication-suite')),
        );
        foreach ($items as $item) echo '<tr><td><strong>' . esc_html($item[0]) . '</strong></td><td>' . esc_html($item[1]) . '</td><td>' . esc_html($item[2]) . '</td></tr>';
        echo '</tbody></table></div></section>';
        echo '<div style="display:flex;gap:10px;flex-wrap:wrap"><a class="hccs-button" href="' . esc_url(add_query_arg('view','integration',home_url('/control/'))) . '">' . esc_html__('Open integrations','helpcenter-communication-suite') . '</a><a class="hccs-button" href="' . esc_url(add_query_arg('view','inbound-log',home_url('/control/'))) . '">' . esc_html__('Open inbound log','helpcenter-communication-suite') . '</a><a class="hccs-button" href="' . esc_url(add_query_arg('view','delivery',home_url('/control/'))) . '">' . esc_html__('Open delivery queue','helpcenter-communication-suite') . '</a></div>';
    }

    private static function admin_integration_screen(): void {
        $settings = HCCS_Integrations::settings();
        $transport = HCCS_Integrations::mail_transport_status();
        $plugins = is_array($transport['plugins'] ?? null) ? $transport['plugins'] : array();
        $installed_mailers = is_array($transport['installed_plugins'] ?? null) ? $transport['installed_plugins'] : array();
        $inactive_mailers = array_values(array_filter($installed_mailers, static function ($plugin) { return empty($plugin['active']); }));
        $smtp_ready = !empty($settings['smtp2go_api_key_configured']);
        $webhook_ready = !empty($settings['smtp2go_webhook_configured']);
        $cloudflare_token_ready = !empty($settings['cloudflare_api_token_configured']);
        $cloudflare_connected = !empty($settings['cloudflare_zone_id']) && $cloudflare_token_ready;
        $mx_result = $cloudflare_connected ? HCCS_Integrations::cloudflare_mx_records() : array();
        $mx_error = is_wp_error($mx_result) ? $mx_result->get_error_message() : '';
        $mx_records = is_array($mx_result) ? $mx_result : array();
        $external_mx = array_values(array_filter($mx_records, static function ($record) {
            $target = rtrim(strtolower((string) ($record['target'] ?? '')), '.');
            return $target !== '' && substr($target, -strlen('.mx.cloudflare.net')) !== '.mx.cloudflare.net';
        }));
        $worker_status = sanitize_key((string) ($settings['cloudflare_worker_status'] ?? 'not_deployed'));
        echo '<h1>' . esc_html__('Integrations & setup', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('Connect outbound email and inbound email delivery here. The Communication Suite keeps these connections separate: your mailer sends replies, while Cloudflare receives email and forwards the original message into this WordPress inbox.', 'helpcenter-communication-suite') . '</p>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('1. Outbound email', 'helpcenter-communication-suite') . '</h2>';
        echo '<p class="hccs-muted">' . esc_html__('Choose how agent replies are sent. Automatic mode detects a supported active WordPress SMTP plugin and reuses it through wp_mail(). It never copies or changes that plugin’s credentials.', 'helpcenter-communication-suite') . '</p>';
        if ($plugins) {
            echo '<p><strong>' . esc_html__('Detected active mailer plugin(s):', 'helpcenter-communication-suite') . '</strong> ';
            echo esc_html(implode(', ', array_column($plugins, 'name'))) . '</p>';
        } else {
            echo '<p class="hccs-muted">' . esc_html__('No supported SMTP plugin was detected as active. Automatic mode will use SMTP2GO API if you connect it below. Otherwise, choose WordPress mailer and test the server mail function.', 'helpcenter-communication-suite') . '</p>';
        }
        if (count($plugins) > 1) {
            echo '<div class="hccs-notice error">' . esc_html__('Multiple SMTP/mailer plugins are active. They may compete for the same wp_mail() hook. Disable duplicate mailer plugins and leave one primary provider before sending customer replies.', 'helpcenter-communication-suite') . '</div>';
        }
        if ($inactive_mailers) {
            echo '<div class="hccs-notice warning"><strong>' . esc_html__('Installed but inactive mailer plugin(s):', 'helpcenter-communication-suite') . '</strong> ';
            echo esc_html(implode(', ', array_column($inactive_mailers, 'name')));
            echo '. ' . esc_html__('Automatic mode does not use an inactive plugin. Activate and configure one mailer in WordPress Plugins, then return here and send a test. The Communication Suite will not activate plugins or change their private settings automatically.', 'helpcenter-communication-suite') . '</div>';
        }
        echo '<p><strong>' . esc_html__('Currently selected transport:', 'helpcenter-communication-suite') . '</strong> ' . esc_html(strtoupper((string) ($transport['selected'] ?? 'unconfigured'))) . '</p>';
        echo '<p class="hccs-muted">' . esc_html((string) ($transport['reason'] ?? '')) . '</p>';
        echo '<form method="post" action="' . esc_url(home_url('/control/?view=integration')) . '" class="hccs-form">';
        echo '<input type="hidden" name="hccs_portal_action" value="save_integration">';
        wp_nonce_field('hccs_portal_integration', 'hccs_portal_nonce');
        echo '<label>' . esc_html__('Mail transport', 'helpcenter-communication-suite') . '<select name="mail_transport">';
        foreach (array('auto' => __('Automatic — reuse an active SMTP plugin, otherwise SMTP2GO', 'helpcenter-communication-suite'), 'wordpress' => __('WordPress mailer — use wp_mail() and the active SMTP plugin', 'helpcenter-communication-suite'), 'smtp2go' => __('SMTP2GO API — send directly through SMTP2GO', 'helpcenter-communication-suite')) as $key => $label) {
            echo '<option value="' . esc_attr($key) . '"' . selected((string) ($transport['mode'] ?? 'auto'), $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label>';
        echo '<label>' . esc_html__('SMTP2GO API key', 'helpcenter-communication-suite') . '<input type="password" name="smtp2go_api_key" value="" autocomplete="new-password" placeholder="' . esc_attr($smtp_ready ? __('Already saved securely — leave blank to keep it', 'helpcenter-communication-suite') : __('Paste your SMTP2GO API key', 'helpcenter-communication-suite')) . '"></label>';
        echo '<div class="hccs-checks"><span>' . esc_html($smtp_ready ? __('SMTP2GO API key saved', 'helpcenter-communication-suite') : __('SMTP2GO API key not saved', 'helpcenter-communication-suite')) . '</span></div>';
        echo '<button class="hccs-button" type="submit">' . esc_html__('Save outbound settings', 'helpcenter-communication-suite') . '</button></form>';

        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:18px">';
        echo '<form method="post" action="' . esc_url(home_url('/control/?view=integration')) . '"><input type="hidden" name="hccs_portal_action" value="test_smtp2go">';
        wp_nonce_field('hccs_portal_smtp2go_test', 'hccs_portal_nonce');
        echo '<button class="hccs-button" type="submit">' . esc_html__('Test SMTP2GO connection', 'helpcenter-communication-suite') . '</button></form>';
        echo '<form method="post" action="' . esc_url(home_url('/control/?view=integration')) . '" class="hccs-form" style="display:flex;align-items:end">';
        echo '<input type="hidden" name="hccs_portal_action" value="test_wordpress_mailer">';
        wp_nonce_field('hccs_portal_mailer_test', 'hccs_portal_nonce');
        echo '<label>' . esc_html__('Test recipient email', 'helpcenter-communication-suite') . '<input type="email" name="test_recipient" required placeholder="you@example.com"></label>';
        echo '<button class="hccs-button" type="submit">' . esc_html__('Send WordPress mailer test', 'helpcenter-communication-suite') . '</button></form></div>';
        echo '<p class="hccs-muted">' . esc_html__('The WordPress mailer test sends one clearly labelled test email to the recipient you enter. SMTP2GO connection test checks API authentication only; it does not send a message.', 'helpcenter-communication-suite') . '</p>';
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('2. SMTP2GO delivery notifications', 'helpcenter-communication-suite') . '</h2>';
        echo '<p class="hccs-muted">' . esc_html__('When SMTP2GO is selected, register its delivery webhook automatically. The plugin creates a private bearer token and stores it encrypted; you do not need to paste a webhook URL or token into SMTP2GO manually.', 'helpcenter-communication-suite') . '</p>';
        echo '<p><strong>' . esc_html__('Webhook endpoint:', 'helpcenter-communication-suite') . '</strong> <code>' . esc_html(rest_url('hccs/v1/webhooks/smtp2go')) . '</code></p>';
        echo '<p><strong>' . esc_html__('Webhook token:', 'helpcenter-communication-suite') . '</strong> ' . esc_html($webhook_ready ? __('Generated and stored securely', 'helpcenter-communication-suite') : __('Will be generated during registration', 'helpcenter-communication-suite')) . '</p>';
        $webhook_state = sanitize_key((string) ($settings['smtp2go_webhook_status'] ?? 'not_configured'));
        echo '<p><strong>' . esc_html__('Registration state:', 'helpcenter-communication-suite') . '</strong> ' . esc_html($webhook_state) . '</p>';
        echo '<form method="post" action="' . esc_url(home_url('/control/?view=integration')) . '"><input type="hidden" name="hccs_portal_action" value="register_smtp2go_webhook">';
        wp_nonce_field('hccs_portal_smtp2go_webhook', 'hccs_portal_nonce');
        echo '<button class="hccs-button" type="submit">' . esc_html__('Register / refresh SMTP2GO webhook', 'helpcenter-communication-suite') . '</button></form>';
        echo '<p class="hccs-muted">' . esc_html__('This registration calls the SMTP2GO account API. It requires the SMTP2GO API key above and permission to manage webhooks in that SMTP2GO account.', 'helpcenter-communication-suite') . '</p>';
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('3. Cloudflare inbound email', 'helpcenter-communication-suite') . '</h2>';
        echo '<p class="hccs-muted">' . esc_html__('Connect Cloudflare to deploy the thin inbound email Worker and route each enabled receiving inbox to WordPress. Your WordPress database remains the source of truth; Cloudflare only forwards raw email.', 'helpcenter-communication-suite') . '</p>';
        echo '<form method="post" action="' . esc_url(home_url('/control/?view=integration')) . '" class="hccs-form">';
        echo '<input type="hidden" name="hccs_portal_action" value="save_integration">';
        wp_nonce_field('hccs_portal_integration', 'hccs_portal_nonce');
        echo '<label>' . esc_html__('Cloudflare API token', 'helpcenter-communication-suite') . '<input type="password" name="cloudflare_api_token" value="" autocomplete="new-password" placeholder="' . esc_attr($cloudflare_token_ready ? __('Already saved securely — leave blank to keep it', 'helpcenter-communication-suite') : __('Paste a scoped Cloudflare API token', 'helpcenter-communication-suite')) . '"></label>';
        echo '<label>' . esc_html__('Cloudflare account ID', 'helpcenter-communication-suite') . '<input type="text" name="cloudflare_account_id" value="' . esc_attr((string) ($settings['cloudflare_account_id'] ?? '')) . '" maxlength="32" placeholder="32-character account ID"></label>';
        echo '<label>' . esc_html__('Email domain', 'helpcenter-communication-suite') . '<input type="text" name="cloudflare_domain" value="' . esc_attr((string) ($settings['cloudflare_domain'] ?? '')) . '" placeholder="example.com"></label>';
        echo '<label>' . esc_html__('Inbound Worker name', 'helpcenter-communication-suite') . '<input type="text" name="cloudflare_worker_name" value="' . esc_attr((string) ($settings['cloudflare_worker_name'] ?? 'hccs-email-ingress')) . '" maxlength="63"></label>';
        echo '<button class="hccs-button" type="submit">' . esc_html__('Save Cloudflare connection', 'helpcenter-communication-suite') . '</button></form>';
        echo '<p class="hccs-muted">' . esc_html__('Create a scoped token for the selected account and zone with Account Read, Workers Scripts Write, Zone Read, Zone Settings Read + Write, DNS Read (to inspect current MX), and Email Routing Rules Read + Write. The token is encrypted in this site’s database and is never returned to the browser.', 'helpcenter-communication-suite') . '</p>';
        echo '<form method="post" action="' . esc_url(home_url('/control/?view=integration')) . '" style="margin-top:14px"><input type="hidden" name="hccs_portal_action" value="connect_cloudflare">';
        wp_nonce_field('hccs_portal_cloudflare_connect', 'hccs_portal_nonce');
        echo '<button class="hccs-button" type="submit">' . esc_html__('Verify Cloudflare account and domain', 'helpcenter-communication-suite') . '</button></form>';
        echo '<p><strong>' . esc_html__('Cloudflare connection:', 'helpcenter-communication-suite') . '</strong> ' . esc_html($cloudflare_connected ? __('Connected', 'helpcenter-communication-suite') : __('Not connected', 'helpcenter-communication-suite')) . ' · ';
        echo '<strong>' . esc_html__('Inbound Worker:', 'helpcenter-communication-suite') . '</strong> ' . esc_html($worker_status) . '</p>';
        if (!empty($settings['cloudflare_worker_url'])) {
            echo '<p><strong>' . esc_html__('Worker URL:', 'helpcenter-communication-suite') . '</strong> <a href="' . esc_url((string) $settings['cloudflare_worker_url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html((string) $settings['cloudflare_worker_url']) . '</a></p>';
            echo '<form method="post" action="' . esc_url(home_url('/control/?view=integration')) . '"><input type="hidden" name="hccs_portal_action" value="test_cloudflare_worker">';
            wp_nonce_field('hccs_portal_cloudflare_worker_test', 'hccs_portal_nonce');
            echo '<button class="hccs-button" type="submit">' . esc_html__('Test deployed Worker', 'helpcenter-communication-suite') . '</button></form>';
        }
        if ($cloudflare_connected) {
            echo '<h3>' . esc_html__('Current MX records', 'helpcenter-communication-suite') . '</h3>';
            if ($mx_records) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Mail domain', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('MX destination', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Priority', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
                foreach ($mx_records as $record) {
                    echo '<tr><td>' . esc_html((string) ($record['name'] ?? '')) . '</td><td>' . esc_html((string) ($record['target'] ?? '')) . '</td><td>' . esc_html((string) ($record['priority'] ?? 0)) . '</td></tr>';
                }
                echo '</tbody></table></div>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('No MX records were returned by Cloudflare, or the zone has not been configured for email routing.', 'helpcenter-communication-suite') . '</p>';
            }
            if ($mx_error !== '') {
                echo '<div class="hccs-notice error"><strong>' . esc_html__('MX preflight could not be completed.', 'helpcenter-communication-suite') . '</strong> ' . esc_html($mx_error) . ' ' . esc_html__('The setup action is disabled until DNS records can be read.', 'helpcenter-communication-suite') . '</div>';
            } elseif ($external_mx) {
                echo '<div class="hccs-notice error"><strong>' . esc_html__('Existing external mail routing detected — setup blocked.', 'helpcenter-communication-suite') . '</strong> ' . esc_html__('Cloudflare Email Routing onboarding does not accept non-Cloudflare MX records. This plugin will not remove or overwrite them. Keep your current inbound provider, use a dedicated receiving subdomain, or complete a planned migration before trying again.', 'helpcenter-communication-suite') . '</div>';
            } else {
                echo '<form method="post" action="' . esc_url(home_url('/control/?view=integration')) . '" class="hccs-form" style="margin-top:18px">';
                echo '<input type="hidden" name="hccs_portal_action" value="setup_cloudflare_inbound">';
                wp_nonce_field('hccs_portal_cloudflare_setup', 'hccs_portal_nonce');
                echo '<label class="hccs-checks"><input type="checkbox" name="confirm_cloudflare_dns_change" value="1" required> ' . esc_html__('I reviewed the MX records above and approve Cloudflare Email Routing to add and lock its MX/SPF records for this domain. This may affect every inbound address at the domain.', 'helpcenter-communication-suite') . '</label>';
                echo '<button class="hccs-button" type="submit">' . esc_html__('Deploy Worker and configure receiving inbox routes', 'helpcenter-communication-suite') . '</button></form>';
                echo '<p class="hccs-muted">' . esc_html__('The setup wizard creates routes only for active receiving inboxes on the domain above. Existing non-Worker routing rules are not overwritten; conflicts are reported for review.', 'helpcenter-communication-suite') . '</p>';
            }
        }
        echo '</section>';

        $clamav_enabled = !empty($settings['clamav_enabled']);
        $clamav_socket = (string) ($settings['clamav_socket'] ?? '/run/clamav/clamd.ctl');
        $clamav_timeout = (int) ($settings['clamav_timeout'] ?? 15);
        $clamav_socket_exists = $clamav_enabled && $clamav_socket !== '' && file_exists($clamav_socket);
        echo '<section class="hccs-panel"><h2>' . esc_html__('4. Attachment malware scanning', 'helpcenter-communication-suite') . '</h2>';
        echo '<p class="hccs-muted">' . esc_html__('The plugin automatically detects a local ClamAV daemon socket. If it exists and PHP can access it, attachments are scanned before they can be downloaded or sent. No wp-config.php constants are required for this setting.', 'helpcenter-communication-suite') . '</p>';
        echo '<p><strong>' . esc_html__('Detected scanner:', 'helpcenter-communication-suite') . '</strong> ' . esc_html($clamav_socket_exists ? __('ClamAV socket detected', 'helpcenter-communication-suite') : __('No local ClamAV socket detected', 'helpcenter-communication-suite')) . '</p>';
        echo '<form method="post" action="' . esc_url(home_url('/control/?view=integration')) . '" class="hccs-form"><input type="hidden" name="hccs_portal_action" value="save_integration">';
        wp_nonce_field('hccs_portal_integration', 'hccs_portal_nonce');
        echo '<input type="hidden" name="mail_transport" value="' . esc_attr((string) ($transport['mode'] ?? 'auto')) . '"><input type="hidden" name="clamav_enabled" value="0">';
        echo '<label class="hccs-checks"><input type="checkbox" name="clamav_enabled" value="1" ' . checked($clamav_enabled, true, false) . '> ' . esc_html__('Enable automatic local ClamAV scanning when the daemon socket is available', 'helpcenter-communication-suite') . '</label>';
        echo '<label>' . esc_html__('ClamAV Unix socket path', 'helpcenter-communication-suite') . '<input type="text" name="clamav_socket" value="' . esc_attr($clamav_socket) . '" placeholder="/run/clamav/clamd.ctl"></label>';
        echo '<label>' . esc_html__('Scan timeout (seconds)', 'helpcenter-communication-suite') . '<input type="number" name="clamav_timeout" min="3" max="60" value="' . esc_attr((string) $clamav_timeout) . '"></label>';
        echo '<button class="hccs-button" type="submit">' . esc_html__('Save scanner settings', 'helpcenter-communication-suite') . '</button></form>';
        echo '<form method="post" action="' . esc_url(home_url('/control/?view=integration')) . '" style="margin-top:12px"><input type="hidden" name="hccs_portal_action" value="test_clamav">';
        wp_nonce_field('hccs_portal_clamav_test', 'hccs_portal_nonce');
        echo '<button class="hccs-button" type="submit" ' . disabled(!$clamav_socket_exists, true, false) . '>' . esc_html__('Run ClamAV scanner self-test', 'helpcenter-communication-suite') . '</button></form>';
        echo '<p class="hccs-muted">' . esc_html__('If no socket exists, install and start the clamd service on the WordPress host and grant the PHP worker account access to the Unix socket. The plugin cannot install operating-system packages or start a privileged system service. Until a scanner returns an explicit clean verdict, attachments remain blocked (fail closed).', 'helpcenter-communication-suite') . '</p>';
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('4. What happens when an SMTP plugin is already installed?', 'helpcenter-communication-suite') . '</h2>';
        echo '<ol class="hccs-muted">';
        echo '<li>' . esc_html__('One supported SMTP plugin is active: Automatic mode detects it and reuses it through wp_mail(). Keep its existing server, port, encryption and credentials; the Communication Suite does not overwrite them.', 'helpcenter-communication-suite') . '</li>';
        echo '<li>' . esc_html__('No SMTP plugin is active: Automatic mode uses the SMTP2GO API when its key is saved. Otherwise the outbound transport remains unconfigured and customer replies stay queued/failed closed.', 'helpcenter-communication-suite') . '</li>';
        echo '<li>' . esc_html__('More than one SMTP plugin is active: disable duplicate mailers first, then send a test email. Competing wp_mail() hooks can cause unpredictable routing.', 'helpcenter-communication-suite') . '</li>';
        echo '<li>' . esc_html__('Cloudflare inbound is separate from outbound SMTP. You can keep your existing outbound SMTP plugin and still use Cloudflare only for inbound email routing.', 'helpcenter-communication-suite') . '</li>';
        echo '</ol></section>';
    }

    private static function admin_senders_screen(): void {
        $records = HCCS_Sender_Verification::all();
        $smtp_ready = HCCS_Integrations::smtp2go_api_key() !== '';
        echo '<h1>' . esc_html__('SMTP2GO sender verification', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('When direct SMTP2GO API delivery is selected, each sending inbox must be authorized by SMTP2GO. Add a whole domain once (recommended) or verify individual sender addresses. This does not change the selected outbound transport.', 'helpcenter-communication-suite') . '</p>';
        if (!$smtp_ready) {
            echo '<div class="hccs-notice error">' . esc_html__('Connect and test SMTP2GO in Integrations before managing sender verification.', 'helpcenter-communication-suite') . '</div>';
        }
        echo '<div class="hccs-stats">';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Verify a domain', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Recommended: verify the domain that contains your company sending inboxes.', 'helpcenter-communication-suite') . '</p>';
        echo '<form method="post" action="' . esc_url(home_url('/control/?view=senders')) . '" class="hccs-form"><input type="hidden" name="hccs_portal_action" value="add_sender_domain">';
        wp_nonce_field('hccs_portal_sender_verification', 'hccs_portal_nonce');
        echo '<label>' . esc_html__('Domain', 'helpcenter-communication-suite') . '<input type="text" name="sender_value" required placeholder="example.com"></label><button class="hccs-button" type="submit" ' . disabled(!$smtp_ready, true, false) . '>' . esc_html__('Register domain with SMTP2GO', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Verify one email address', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Use this when you cannot verify the whole sending domain.', 'helpcenter-communication-suite') . '</p>';
        echo '<form method="post" action="' . esc_url(home_url('/control/?view=senders')) . '" class="hccs-form"><input type="hidden" name="hccs_portal_action" value="add_sender_email">';
        wp_nonce_field('hccs_portal_sender_verification', 'hccs_portal_nonce');
        echo '<label>' . esc_html__('Sender email', 'helpcenter-communication-suite') . '<input type="email" name="sender_value" required placeholder="support@example.com"></label><button class="hccs-button" type="submit" ' . disabled(!$smtp_ready, true, false) . '>' . esc_html__('Request email verification', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '</div>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Registered sender identities', 'helpcenter-communication-suite') . '</h2><div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Type', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Identity', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Status', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Last checked (UTC)', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Action', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$records) echo '<tr><td colspan="5">' . esc_html__('No SMTP2GO sender identities registered yet.', 'helpcenter-communication-suite') . '</td></tr>';
        foreach ($records as $record) {
            $type = (string) ($record['sender_type'] ?? '');
            $value = (string) ($record['sender_value'] ?? '');
            $action = $type === 'domain' ? 'refresh_sender_domain' : 'refresh_sender_email';
            echo '<tr><td>' . esc_html($type) . '</td><td><strong>' . esc_html($value) . '</strong></td><td>' . esc_html((string) ($record['provider_status'] ?? 'unknown')) . '</td><td>' . esc_html((string) ($record['last_checked_at'] ?? '—')) . '</td><td>';
            echo '<form method="post" action="' . esc_url(home_url('/control/?view=senders')) . '"><input type="hidden" name="hccs_portal_action" value="' . esc_attr($action) . '"><input type="hidden" name="sender_value" value="' . esc_attr($value) . '">';
            wp_nonce_field('hccs_portal_sender_verification', 'hccs_portal_nonce');
            echo '<button class="hccs-button" type="submit" ' . disabled(!$smtp_ready, true, false) . '>' . esc_html__('Refresh status', 'helpcenter-communication-suite') . '</button></form></td></tr>';
        }
        echo '</tbody></table></div><p class="hccs-muted">' . esc_html__('SMTP2GO provides DNS records or an email verification step when an identity is registered. Complete that step, then return here and select Refresh status. Sending remains blocked until SMTP2GO confirms the exact sender or domain.', 'helpcenter-communication-suite') . '</p></section>';
    }

    /** Export a bounded audit snapshot with spreadsheet-formula neutralization. */
    private static function export_audit_csv(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_audit';
        $event = sanitize_text_field(wp_unslash($_POST['event'] ?? ''));
        $object = sanitize_key(wp_unslash($_POST['object'] ?? ''));
        $actor = absint($_POST['actor'] ?? 0);
        $where = array('1=1');
        $args = array();
        if ($event !== '') { $where[] = 'event_type LIKE %s'; $args[] = '%' . $wpdb->esc_like($event) . '%'; }
        if ($object !== '') { $where[] = 'object_type=%s'; $args[] = $object; }
        if ($actor > 0) { $where[] = 'actor_user_id=%d'; $args[] = $actor; }
        $sql = "SELECT audit_id,created_at,event_type,object_type,object_id,actor_user_id,details_json
                FROM {$table} WHERE " . implode(' AND ', $where) . " ORDER BY audit_id DESC LIMIT 10000";
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A) : $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows)) wp_die(esc_html__('Could not export audit history.', 'helpcenter-communication-suite'));
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="communication-suite-audit-' . gmdate('Y-m-d-His') . '.csv"');
        $output = fopen('php://output', 'w');
        if (!$output) wp_die(esc_html__('Could not open the export stream.', 'helpcenter-communication-suite'));
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, array('Audit ID','Created At UTC','Event','Object Type','Object ID','Actor User ID','Details JSON'));
        foreach ($rows as $row) {
            $values = array_values($row);
            foreach ($values as &$value) {
                $value = (string) $value;
                if (preg_match('/^[\\s]*[=+@\\-]/u', $value)) $value = "'" . $value;
            }
            unset($value);
            fputcsv($output, $values);
        }
        fclose($output);
        exit;
    }

    /**
     * Read-only scan oversight for both customer-email and internal-chat files.
     * No administrator action can mark a file clean; only a trusted scanner can.
     */
    private static function admin_attachment_security_screen(): void {
        global $wpdb;
        $customer_table = $wpdb->prefix . 'hccs_attachments';
        $internal_table = $wpdb->prefix . 'hccs_internal_attachments';
        $counts = array();
        foreach (array('pending', 'clean', 'quarantined') as $state) {
            $counts[$state] = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT (SELECT COUNT(*) FROM {$customer_table} WHERE scan_status=%s) + (SELECT COUNT(*) FROM {$internal_table} WHERE scan_status=%s)",
                $state, $state
            ));
        }
        $customer = $wpdb->get_results(
            "SELECT attachment_id,file_name,mime_type,file_size,scan_status,created_at,'customer' AS attachment_kind FROM {$customer_table} ORDER BY attachment_id DESC LIMIT 50",
            ARRAY_A
        );
        $internal = $wpdb->get_results(
            "SELECT attachment_id,file_name,mime_type,file_size,scan_status,created_at,'internal' AS attachment_kind FROM {$internal_table} ORDER BY attachment_id DESC LIMIT 50",
            ARRAY_A
        );
        $rows = array_merge($customer ?: array(), $internal ?: array());
        usort($rows, static function (array $a, array $b): int {
            return strcmp((string) $b['created_at'], (string) $a['created_at']);
        });
        echo '<h1>' . esc_html__('Attachment security', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('Customer email and internal chat attachments remain blocked until a trusted scanner reports a clean verdict.', 'helpcenter-communication-suite') . '</p>';
        echo '<div class="hccs-stats">';
        foreach ($counts as $state => $count) {
            echo '<section class="hccs-panel"><small>' . esc_html(ucfirst($state)) . '</small><strong>' . esc_html((string) $count) . '</strong></section>';
        }
        echo '</div>';
        if (!has_filter('hccs_scan_attachment')) {
            echo '<div class="hccs-notice error">' . esc_html__('No trusted scanner adapter is connected. Files remain pending and outbound messages containing them are held.', 'helpcenter-communication-suite') . '</div>';
        }
        echo '<section class="hccs-panel"><h2>' . esc_html__('Recent attachments', 'helpcenter-communication-suite') . '</h2><div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('File', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Source', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Type / size', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Scan state', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Received', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Actions', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="6">' . esc_html__('No attachments have been uploaded.', 'helpcenter-communication-suite') . '</td></tr>';
        foreach ($rows as $row) {
            echo '<tr><td>' . esc_html((string) $row['file_name']) . '<small>#' . esc_html((string) $row['attachment_id']) . '</small></td>';
            $source_label = $row['attachment_kind'] === 'customer' ? __('Customer email', 'helpcenter-communication-suite') : __('Internal chat', 'helpcenter-communication-suite');
            echo '<td>' . esc_html($source_label) . '</td><td>' . esc_html((string) $row['mime_type']) . '<small>' . esc_html(size_format((int) $row['file_size'])) . '</small></td>';
            echo '<td>' . esc_html(ucfirst((string) $row['scan_status'])) . '</td><td>' . esc_html((string) $row['created_at']) . '</td><td>';
            echo '<form method="post" action="' . esc_url(home_url('/control/')) . '"><input type="hidden" name="hccs_portal_action" value="rescan_attachment"><input type="hidden" name="attachment_id" value="' . esc_attr((string) $row['attachment_id']) . '"><input type="hidden" name="attachment_kind" value="' . esc_attr((string) $row['attachment_kind']) . '">';
            wp_nonce_field('hccs_portal_attachment_rescan', 'hccs_portal_nonce');
            echo '<button class="hccs-button" type="submit">' . esc_html__('Rescan', 'helpcenter-communication-suite') . '</button></form>';
            if ((string) $row['scan_status'] === 'quarantined') {
                echo '<form method="post" action="' . esc_url(home_url('/control/')) . '" onsubmit="return confirm(&quot;' . esc_js(__('Permanently delete this quarantined attachment and its encrypted file? This cannot be undone.', 'helpcenter-communication-suite')) . '&quot;)"><input type="hidden" name="hccs_portal_action" value="delete_quarantined_attachment"><input type="hidden" name="attachment_id" value="' . esc_attr((string) $row['attachment_id']) . '"><input type="hidden" name="attachment_kind" value="' . esc_attr((string) $row['attachment_kind']) . '">';
                wp_nonce_field('hccs_portal_attachment_delete', 'hccs_portal_nonce');
                echo '<button class="hccs-button" type="submit">' . esc_html__('Delete permanently', 'helpcenter-communication-suite') . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div><p class="hccs-muted">' . esc_html__('Rescan returns a file to pending; only a trusted scanner can mark it clean. Permanent deletion is available only for quarantined files and is recorded in the security audit log.', 'helpcenter-communication-suite') . '</p></section>';
    }

    private static function admin_teams_screen(): void {
        $teams = HCCS_Teams::all();
        $pools = HCCS_Teams::all_pools();
        $agents = HCCS_Teams::eligible_agents();
        $presence_by_user = array();
        foreach (HCCS_Teams::agent_presence() as $presence_row) $presence_by_user[(int) $presence_row['user_id']] = $presence_row;
        $inboxes = HCCS_Inboxes::all();
        $routes = array();
        foreach (HCCS_Teams::routes() as $route) $routes[(int) $route['inbox_id']] = $route;

        echo '<h1>' . esc_html__('Teams, agents & routing', 'helpcenter-communication-suite') . '</h1>';
        echo '<p class="hccs-muted">' . esc_html__('Manage email teams, existing HelpCenter agent memberships, availability, workload limits, named pools and inbox routing. These controls affect Communication Suite email only; they do not create WordPress accounts or change HelpCenter/HCK roles and ticket assignments.', 'helpcenter-communication-suite') . '</p>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create an email team', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" placeholder="Customer Support" required></label><button class="hccs-button" type="submit">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox routing', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Choose the team or named pool that receives each inbox, use the shared eligible-agent pool, or keep assignment manual. Saving a route affects future assignments only; existing conversations are not moved.', 'helpcenter-communication-suite') . '</p>';
        if (!$inboxes) echo '<p class="hccs-muted">' . esc_html__('Register an inbox before configuring its route.', 'helpcenter-communication-suite') . '</p>';
        foreach ($inboxes as $inbox) {
            $iid = (int) $inbox['inbox_id'];
            $route = $routes[$iid] ?? array('route_mode' => $inbox['routing_mode'], 'team_id' => 0, 'pool_key' => '');
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_inbox_route"><input type="hidden" name="inbox_id" value="' . esc_attr((string) $iid) . '"><strong>' . esc_html($inbox['email_address']) . '</strong>';
            echo '<select name="route_mode"><option value="team" ' . selected($route['route_mode'], 'team', false) . '>' . esc_html__('Specific team', 'helpcenter-communication-suite') . '</option><option value="pool" ' . selected($route['route_mode'], 'pool', false) . '>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool" ' . selected($route['route_mode'], 'shared_pool', false) . '>' . esc_html__('Shared eligible agents', 'helpcenter-communication-suite') . '</option><option value="manual" ' . selected($route['route_mode'], 'manual', false) . '>' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select><select name="team_id"><option value="0">' . esc_html__('Select team', 'helpcenter-communication-suite') . '</option>';
            foreach ($teams as $team) {
                $label = (string) $team['team_name'] . ((string) $team['status'] === 'active' ? '' : ' — ' . __('Inactive', 'helpcenter-communication-suite'));
                echo '<option value="' . esc_attr((string) $team['team_id']) . '" ' . selected((int) ($route['team_id'] ?? 0), (int) $team['team_id'], false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select><select name="pool_key"><option value="">' . esc_html__('Select named pool', 'helpcenter-communication-suite') . '</option>';
            foreach ($pools as $pool) {
                $label = (string) $pool['pool_name'] . ((string) $pool['status'] === 'active' ? '' : ' — ' . __('Inactive', 'helpcenter-communication-suite'));
                echo '<option value="' . esc_attr($pool['pool_key']) . '" ' . selected((string) ($route['pool_key'] ?? ''), (string) $pool['pool_key'], false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select><button class="hccs-button" type="submit">' . esc_html__('Save route', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '<p class="hccs-muted">' . esc_html__('Inactive teams and pools are retained for audit and can be reactivated. Their existing auto-routing rules remain stored, but new automatic assignments pause until the team or pool is active again.', 'helpcenter-communication-suite') . '</p></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create a named agent pool', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_pool"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required placeholder="General Support"></label><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '<input name="pool_key" type="text" maxlength="90" placeholder="general-support"></label><button class="hccs-button" type="submit">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<h2>' . esc_html__('Named agent pools', 'helpcenter-communication-suite') . '</h2>';
        if (!$pools) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No named pools have been created.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($pools as $pool) {
            $pool_key = (string) $pool['pool_key'];
            echo '<section class="hccs-panel"><div class="hccs-management-heading"><div><h3>' . esc_html($pool['pool_name']) . '</h3><p class="hccs-muted">' . esc_html($pool_key) . ' · ' . sprintf(esc_html__('%d members', 'helpcenter-communication-suite'), (int) $pool['member_count']) . ' · ' . esc_html(ucfirst((string) $pool['status'])) . '</p></div>';
            echo '<form method="post" class="hccs-team-edit">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="update_pool"><input type="hidden" name="pool_key" value="' . esc_attr($pool_key) . '"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required value="' . esc_attr((string) $pool['pool_name']) . '"></label><label>' . esc_html__('Status', 'helpcenter-communication-suite') . '<select name="status"><option value="active" ' . selected($pool['status'], 'active', false) . '>' . esc_html__('Active', 'helpcenter-communication-suite') . '</option><option value="inactive" ' . selected($pool['status'], 'inactive', false) . '>' . esc_html__('Inactive', 'helpcenter-communication-suite') . '</option></select></label><button class="hccs-button" type="submit">' . esc_html__('Save pool', 'helpcenter-communication-suite') . '</button></form></div>';
            if (!empty($pool['members'])) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Automatic assignment', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Actions', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
                foreach ($pool['members'] as $member) {
                    echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><form method="post" class="hccs-member-inline">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool_key) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><label><input type="checkbox" name="is_eligible" value="1" ' . checked(!empty($member['is_eligible']), true, false) . '> ' . esc_html__('Eligible', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Save', 'helpcenter-communication-suite') . '</button></form></td><td><form method="post">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="remove_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool_key) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
                }
                echo '</tbody></table></div>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('No agents are in this pool.', 'helpcenter-communication-suite') . '</p>';
            }
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool_key) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><label class="hccs-checks"><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Add / update pool member', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('The pool key is stable so existing inbox routes keep working when you rename the pool.', 'helpcenter-communication-suite') . '</p></section>';
        }

        echo '<section class="hccs-panel"><h2>' . esc_html__('Agent directory · email availability & capacity', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('These are existing HelpCenter support-agent accounts. Availability and the global open-email-thread limit are independent from HCK ticket assignments. Only Available agents with remaining capacity receive new automatic email assignments.', 'helpcenter-communication-suite') . '</p>';
        $agent_rows = HCCS_Teams::agent_presence();
        if (!$agent_rows) echo '<p class="hccs-muted">' . esc_html__('No HelpCenter support-agent accounts were found. Create or authorize agent accounts in HelpCenter first; their identity and roles are not changed here.', 'helpcenter-communication-suite') . '</p>';
        foreach ($agent_rows as $agent_presence) {
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_agent_presence"><input type="hidden" name="user_id" value="' . esc_attr((string) $agent_presence['user_id']) . '"><div><strong>' . esc_html($agent_presence['display_name']) . '</strong><small>' . esc_html($agent_presence['user_email']) . ' · ' . (!empty($agent_presence['online']) ? esc_html__('Online', 'helpcenter-communication-suite') : esc_html__('Offline', 'helpcenter-communication-suite')) . '</small></div><select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select><label class="hccs-capacity-label">' . esc_html__('Max open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<h2>' . esc_html__('Email teams', 'helpcenter-communication-suite') . '</h2>';
        if (!$teams) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No email teams have been created yet.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($teams as $team) {
            $team_id = (int) $team['team_id'];
            echo '<section class="hccs-panel"><div class="hccs-management-heading"><div><h3>' . esc_html($team['team_name']) . '</h3><p class="hccs-muted">' . sprintf(esc_html__('%1$d agents · %2$d team managers', 'helpcenter-communication-suite'), (int) $team['member_count'], (int) $team['manager_count']) . ' · ' . esc_html(ucfirst((string) $team['status'])) . '</p></div>';
            echo '<form method="post" class="hccs-team-edit">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="update_team"><input type="hidden" name="team_id" value="' . esc_attr((string) $team_id) . '"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" required value="' . esc_attr((string) $team['team_name']) . '"></label><label>' . esc_html__('Status', 'helpcenter-communication-suite') . '<select name="status"><option value="active" ' . selected($team['status'], 'active', false) . '>' . esc_html__('Active', 'helpcenter-communication-suite') . '</option><option value="inactive" ' . selected($team['status'], 'inactive', false) . '>' . esc_html__('Inactive', 'helpcenter-communication-suite') . '</option></select></label><button class="hccs-button" type="submit">' . esc_html__('Save team', 'helpcenter-communication-suite') . '</button></form></div>';
            echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Workspace presence', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Team membership controls', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Action', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
            foreach ($team['members'] as $member) {
                $agent_presence = $presence_by_user[(int) $member['user_id']] ?? array('online' => false, 'availability_status' => 'unavailable', 'last_seen_at' => null);
                $workspace_state = !empty($agent_presence['online']) ? __('Online', 'helpcenter-communication-suite') : __('Offline', 'helpcenter-communication-suite');
                echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><span class="hccs-presence-pill ' . (!empty($agent_presence['online']) ? 'online' : 'offline') . '">' . esc_html($workspace_state) . '</span>' . (!empty($agent_presence['last_seen_at']) ? '<small>' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $agent_presence['last_seen_at'], true)) . '</small>' : '') . '</td><td>' . esc_html(ucfirst((string) $agent_presence['availability_status'])) . '</td>';
                echo '<td><form method="post" class="hccs-member-inline">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team_id) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><label><input type="checkbox" name="is_manager" value="1" ' . checked(!empty($member['is_manager']), true, false) . '> ' . esc_html__('Manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" ' . checked(!empty($member['is_eligible']), true, false) . '> ' . esc_html__('Eligible', 'helpcenter-communication-suite') . '</label><label class="hccs-capacity-label">' . esc_html__('Team cap', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="0" max="10000" value="' . esc_attr((string) ($member['max_open_threads'] ?? 0)) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save', 'helpcenter-communication-suite') . '</button></form></td><td><form method="post">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="remove_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team_id) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
            }
            if (!$team['members']) echo '<tr><td colspan="6">' . esc_html__('No agents have been added to this team.', 'helpcenter-communication-suite') . '</td></tr>';
            echo '</tbody></table></div>';
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team_id) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="is_manager" value="1"> ' . esc_html__('Team manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label></div><label>' . esc_html__('Team open-thread cap (0 = agent limit)', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="0" max="10000" value="0"></label><button class="hccs-button" type="submit">' . esc_html__('Add / update agent', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        if (!$agents) echo '<p class="hccs-muted">' . esc_html__('No existing HelpCenter support-agent accounts were found. Create or authorize agents in HelpCenter first; the Communication Suite does not change WordPress roles.', 'helpcenter-communication-suite') . '</p>';
    }

    private static function admin_inboxes_screen(): void {
        $rows = HCCS_Inboxes::all();
        $pools = HCCS_Teams::all_pools();
        echo '<h1>' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Register each company address that the team will monitor. Sender-only addresses such as noreply cannot receive customer messages.', 'helpcenter-communication-suite') . '</p>';
        if (HCCS_Authorization::can_manage_suite()) {
            echo '<section class="hccs-panel"><h2>' . esc_html__('Add a company inbox', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
            wp_nonce_field('hccs_portal_inbox', 'hccs_portal_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="create_inbox"><label>' . esc_html__('Email address', 'helpcenter-communication-suite') . '<input type="email" name="email_address" placeholder="contact@example.com" required maxlength="254"></label><label>' . esc_html__('Display name', 'helpcenter-communication-suite') . '<input type="text" name="display_name" placeholder="Customer Support" maxlength="120"></label><label>' . esc_html__('Routing mode', 'helpcenter-communication-suite') . '<select name="routing_mode"><option value="team">' . esc_html__('Team-specific', 'helpcenter-communication-suite') . '</option><option value="pool">' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool">' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual">' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '<select name="pool_key"><option value="">' . esc_html__('Select a pool when using named-pool routing', 'helpcenter-communication-suite') . '</option>'; 
            foreach ($pools as $pool) echo '<option value="' . esc_attr($pool['pool_key']) . '">' . esc_html($pool['pool_name']) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="receiving_enabled" value="1" checked> ' . esc_html__('Receive incoming messages', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="sending_enabled" value="1" checked> ' . esc_html__('Allow customer replies', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add inbox', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        echo '<section class="hccs-panel"><h2>' . esc_html__('Registered addresses', 'helpcenter-communication-suite') . '</h2><div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Address', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Receive', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Send', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Status', 'helpcenter-communication-suite') . '</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="5">' . esc_html__('No inboxes have been registered.', 'helpcenter-communication-suite') . '</td></tr>';
        foreach ($rows as $row) {
            echo '<tr><td><strong>' . esc_html($row['email_address']) . '</strong><small>' . esc_html($row['display_name']) . '</small></td><td>' . (!empty($row['receiving_enabled']) ? 'Yes' : 'No') . '</td><td>' . (!empty($row['sending_enabled']) ? 'Yes' : 'No') . '</td><td>' . esc_html($row['routing_mode']) . '</td><td>' . esc_html($row['status']) . '</td></tr>';
        }
        echo '</tbody></table></div><p class="hccs-muted">' . esc_html__('Inbox registration is local configuration only; it does not update DNS, MX records or provider routing.', 'helpcenter-communication-suite') . '</p></section>';
    }

    private static function agent_workspace(string $workspace = 'mail'): void {
        $user_id = get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if ($workspace === 'team') {
            self::internal_chat_workspace($user_id);
            return;
        }
        if ($tab === 'internal') {
            $team_args = array();
            $legacy_conversation_id = absint($_GET['conversation'] ?? 0);
            if ($legacy_conversation_id) $team_args['conversation'] = $legacy_conversation_id;
            wp_safe_redirect(add_query_arg($team_args, home_url('/workspace/team/')));
            exit;
        }
        if (!in_array($tab, array('assigned', 'closed', 'sent'), true)) $tab = 'assigned';
        $thread_id = absint($_GET['thread'] ?? 0);
        $compose_error = '';
        $compose_inboxes = HCCS_Teams::sending_inboxes_for_agent($user_id);
        $compose_client_id = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_agent_compose_email'])) {
            $compose_nonce = sanitize_text_field(wp_unslash($_POST['hccs_compose_nonce'] ?? ''));
            if (!wp_verify_nonce($compose_nonce, 'hccs_agent_compose_' . $user_id)) {
                $compose_error = __('The compose form expired. Refresh and try again.', 'helpcenter-communication-suite');
            } else {
                $parse_recipients = static function ($value): array {
                    $value = is_scalar($value) ? trim((string) wp_unslash($value)) : '';
                    return $value === '' ? array() : (preg_split('/[\\r\\n,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array());
                };
                $compose_client_id = is_scalar($_POST['compose_client_message_id'] ?? null)
                    ? sanitize_text_field(wp_unslash((string) $_POST['compose_client_message_id']))
                    : '';
                $result = HCCS_Threads::create_outbound(
                    $user_id,
                    absint($_POST['compose_inbox_id'] ?? 0),
                    $parse_recipients($_POST['compose_to'] ?? ''),
                    $parse_recipients($_POST['compose_cc'] ?? ''),
                    is_scalar($_POST['compose_subject'] ?? null) ? (string) wp_unslash($_POST['compose_subject']) : '',
                    is_scalar($_POST['compose_body'] ?? null) ? (string) wp_unslash($_POST['compose_body']) : '',
                    $compose_client_id
                );
                if (is_wp_error($result)) {
                    $compose_error = $result->get_error_message();
                } else {
                    wp_safe_redirect(add_query_arg(array('tab' => 'sent', 'thread' => (int) $result['thread_id'], 'compose' => 'queued'), home_url('/workspace/mail/')));
                    exit;
                }
            }
        }
        if ($compose_client_id === '') $compose_client_id = wp_generate_uuid4();

        $presence_notice = '';
        $presence_error = '';
        $saved_view_error = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_agent_saved_view_action'])) {
            $nonce = isset($_POST['hccs_agent_saved_view_nonce']) && is_scalar($_POST['hccs_agent_saved_view_nonce'])
                ? sanitize_text_field(wp_unslash($_POST['hccs_agent_saved_view_nonce']))
                : '';
            if (!wp_verify_nonce($nonce, 'hccs_agent_saved_views_' . $user_id)) {
                wp_die(esc_html__('The saved-view form expired. Refresh the inbox and try again.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $saved_action = sanitize_key(wp_unslash($_POST['hccs_agent_saved_view_action']));
            if ($saved_action === 'save') {
                $view_filters = array();
                foreach (array('q', 'priority', 'sort', 'date_from', 'date_to') as $filter_key) {
                    $value = $_POST[$filter_key] ?? '';
                    $view_filters[$filter_key] = is_scalar($value) ? sanitize_text_field(wp_unslash((string) $value)) : '';
                }
                $result = HCCS_Threads::save_thread_view(
                    $user_id,
                    'agent',
                    is_scalar($_POST['saved_view_name'] ?? null) ? (string) wp_unslash($_POST['saved_view_name']) : '',
                    $view_filters
                );
                if (is_wp_error($result)) {
                    $saved_view_error = $result->get_error_message();
                } else {
                    wp_safe_redirect(add_query_arg(array_merge(array('tab' => $tab, 'saved_view' => 'saved', 'page' => 1), $result['filters']), home_url('/workspace/')));
                    exit;
                }
            } elseif ($saved_action === 'delete') {
                $result = HCCS_Threads::delete_thread_view(
                    $user_id,
                    'agent',
                    is_scalar($_POST['saved_view_id'] ?? null) ? sanitize_key(wp_unslash($_POST['saved_view_id'])) : ''
                );
                if (is_wp_error($result)) {
                    $saved_view_error = $result->get_error_message();
                } else {
                    wp_safe_redirect(add_query_arg('tab', $tab, home_url('/workspace/')));
                    exit;
                }
            }
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_agent_presence'])) {
            $nonce = sanitize_text_field(wp_unslash($_POST['hccs_presence_nonce'] ?? ''));
            if (!wp_verify_nonce($nonce, 'hccs_agent_presence_' . $user_id)) {
                $presence_error = __('The availability form expired. Refresh and try again.', 'helpcenter-communication-suite');
            } else {
                $saved = HCCS_Teams::set_agent_presence(
                    $user_id,
                    sanitize_key(wp_unslash($_POST['availability_status'] ?? 'unavailable')),
                    absint($_POST['max_open_threads'] ?? 10)
                );
                if (is_wp_error($saved)) $presence_error = $saved->get_error_message();
                else {
                    wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'presence' => 'saved'), home_url('/workspace/')));
                    exit;
                }
            }
        }
        $agent_presence = HCCS_Teams::get_agent_presence($user_id);
        $list_filters = array(
            'q' => isset($_GET['q']) && is_scalar($_GET['q']) ? sanitize_text_field(wp_unslash($_GET['q'])) : '',
            'priority' => isset($_GET['priority']) && is_scalar($_GET['priority']) ? sanitize_key(wp_unslash($_GET['priority'])) : 'all',
            'sort' => isset($_GET['sort']) && is_scalar($_GET['sort']) ? sanitize_key(wp_unslash($_GET['sort'])) : 'recent',
            'date_from' => isset($_GET['date_from']) && is_scalar($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '',
            'date_to' => isset($_GET['date_to']) && is_scalar($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '',
        );
        $page = isset($_GET['page']) && is_scalar($_GET['page']) ? absint($_GET['page']) : 1;
        $per_page = isset($_GET['per_page']) && is_scalar($_GET['per_page']) ? absint($_GET['per_page']) : 25;
        $page_data = HCCS_Threads::for_agent_page($user_id, $tab, $list_filters, $page, $per_page);
        $rows = $page_data['items'];
        // Keep the current inbox search, filters and page when opening a thread
        // or returning from its detail view.
        $queue_context = array_merge(
            array('tab' => $tab),
            $list_filters,
            array('page' => $page_data['page'], 'per_page' => $page_data['per_page'])
        );
        $queue_url = add_query_arg($queue_context, home_url('/workspace/'));
        $saved_views = HCCS_Threads::saved_thread_views($user_id, 'agent');
        $email_notifications = HCCS_Thread_Notifications::unread_for_user($user_id, 12);
        $email_notification_count = HCCS_Thread_Notifications::unread_count($user_id);
        $email_notification_latest = HCCS_Thread_Notifications::latest_id($user_id);
        $thread = null;
        $thread_messages = array();
        $thread_error = '';
        $reply_draft = '';

        if ($thread_id) {
            $detail = HCCS_Threads::get_for_agent($thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = $detail['thread'];
                $thread_messages = $detail['messages'];
                $reply_draft = HCCS_Threads::get_reply_draft($thread_id, $user_id);
            }
            if ($thread && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_agent_follow_up'])) {
                $nonce = sanitize_text_field(wp_unslash($_POST['hccs_follow_up_nonce'] ?? ''));
                if (!wp_verify_nonce($nonce, 'hccs_follow_up_' . $thread_id)) {
                    $thread_error = __('The follow-up form expired. Refresh the conversation and try again.', 'helpcenter-communication-suite');
                } else {
                    $due_value = $_POST['follow_up_due_at'] ?? '';
                    $due_at = is_scalar($due_value) ? sanitize_text_field(wp_unslash((string) $due_value)) : '';
                    $note_value = $_POST['follow_up_note'] ?? '';
                    $follow_up_note = is_scalar($note_value) ? sanitize_textarea_field(wp_unslash((string) $note_value)) : '';
                    $result = HCCS_Threads::schedule_follow_up($thread_id, $user_id, $due_at, $follow_up_note);
                    if (is_wp_error($result)) {
                        $thread_error = $result->get_error_message();
                    } else {
                        wp_safe_redirect(add_query_arg(array_merge($queue_context, array('thread' => $thread_id, 'follow_up' => 'scheduled')), home_url('/workspace/')));
                        exit;
                    }
                }
            }
            if ($thread && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_agent_follow_up_action'])) {
                $nonce = sanitize_text_field(wp_unslash($_POST['hccs_follow_up_nonce'] ?? ''));
                if (!wp_verify_nonce($nonce, 'hccs_follow_up_' . $thread_id)) {
                    $thread_error = __('The follow-up action expired. Refresh the conversation and try again.', 'helpcenter-communication-suite');
                } else {
                    $action_value = $_POST['follow_up_action'] ?? '';
                    $follow_up_action = is_scalar($action_value) ? sanitize_key(wp_unslash((string) $action_value)) : '';
                    $follow_up_id = absint($_POST['follow_up_id'] ?? 0);
                    $result = HCCS_Threads::update_follow_up($follow_up_id, $user_id, $follow_up_action);
                    if (is_wp_error($result)) {
                        $thread_error = $result->get_error_message();
                    } else {
                        wp_safe_redirect(add_query_arg(array_merge($queue_context, array('thread' => $thread_id, 'follow_up' => $follow_up_action)), home_url('/workspace/')));
                        exit;
                    }
                }
            }
            if ($thread && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_agent_close'])) {
                $nonce = sanitize_text_field(wp_unslash($_POST['hccs_close_nonce'] ?? ''));
                if (!wp_verify_nonce($nonce, 'hccs_close_' . $thread_id)) {
                    $thread_error = __('The close form expired. Refresh the conversation and try again.', 'helpcenter-communication-suite');
                } else {
                    $result = HCCS_Threads::close_for_agent($thread_id, $user_id);
                    if (is_wp_error($result)) {
                        $thread_error = $result->get_error_message();
                    } else {
                        wp_safe_redirect(add_query_arg(array_merge($queue_context, array('tab' => 'closed', 'thread' => $thread_id, 'closed' => '1')), home_url('/workspace/')));
                        exit;
                    }
                }
            }
            if ($thread && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_agent_reply'])) {
                $nonce = sanitize_text_field(wp_unslash($_POST['hccs_reply_nonce'] ?? ''));
                if (!wp_verify_nonce($nonce, 'hccs_reply_' . $thread_id)) {
                    $thread_error = __('The reply form expired. Refresh the conversation and try again.', 'helpcenter-communication-suite');
                } else {
                    $reply_text = sanitize_textarea_field(wp_unslash($_POST['reply_text'] ?? ''));
                    $reply_file = isset($_FILES['reply_attachment']) && is_array($_FILES['reply_attachment']) ? $_FILES['reply_attachment'] : array();
                    $result = HCCS_Threads::queue_reply($thread_id, $user_id, $reply_text, $reply_file);
                    if (is_wp_error($result)) {
                        $thread_error = $result->get_error_message();
                        $reply_draft = $reply_text;
                    } else {
                        wp_safe_redirect(add_query_arg(array_merge($queue_context, array('thread' => $thread_id, 'reply' => 'queued')), home_url('/workspace/')));
                        exit;
                    }
                }
            }
            if ($thread && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_agent_note'])) {
                $nonce = sanitize_text_field(wp_unslash($_POST['hccs_note_nonce'] ?? ''));
                if (!wp_verify_nonce($nonce, 'hccs_note_' . $thread_id)) {
                    $thread_error = __('The internal-note form expired. Refresh the conversation and try again.', 'helpcenter-communication-suite');
                } else {
                    $note_text = sanitize_textarea_field(wp_unslash($_POST['note_text'] ?? ''));
                    $result = HCCS_Threads::add_internal_note($thread_id, $user_id, $note_text);
                    if (is_wp_error($result)) {
                        $thread_error = $result->get_error_message();
                    } else {
                        wp_safe_redirect(add_query_arg(array_merge($queue_context, array('thread' => $thread_id, 'note' => 'added')), home_url('/workspace/')));
                        exit;
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace' . ($thread ? ' hccs-agent-thread-open' : '') . '"><nav class="hccs-nav">'
            . '<a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/workspace/mail/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a>'
            . '<a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/workspace/mail/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a>'
            . '<a class="' . ($tab === 'sent' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'sent', home_url('/workspace/mail/'))) . '">' . esc_html__('Sent', 'helpcenter-communication-suite') . '</a>'
            . '<a href="' . esc_url(add_query_arg('compose', '1', home_url('/workspace/mail/'))) . '">' . esc_html__('Compose', 'helpcenter-communication-suite') . '</a>'
            . '<a href="' . esc_url(home_url('/workspace/team/')) . '">' . esc_html__('Team', 'helpcenter-communication-suite') . '</a></nav>';
        if (isset($_GET['compose']) && sanitize_key(wp_unslash($_GET['compose'])) === 'queued') {
            echo '<div class="hccs-notice">' . esc_html__('Your email was queued for delivery and is available in Sent.', 'helpcenter-communication-suite') . '</div>';
        }
        if (isset($_GET['compose']) && sanitize_key(wp_unslash($_GET['compose'])) === '1') {
            echo '<section class="hccs-panel hccs-compose-panel"><h2>' . esc_html__('Compose new email', 'helpcenter-communication-suite') . '</h2>';
            if ($compose_error !== '') echo '<div class="hccs-notice error" role="alert">' . esc_html($compose_error) . '</div>';
            if (!$compose_inboxes) {
                echo '<p class="hccs-muted">' . esc_html__('No active company inbox is assigned to your account for sending. Ask a supervisor to review inbox routing and team membership.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<form method="post" class="hccs-form hccs-compose-form">';
                wp_nonce_field('hccs_agent_compose_' . $user_id, 'hccs_compose_nonce');
                echo '<label>' . esc_html__('From company inbox', 'helpcenter-communication-suite') . '<select name="compose_inbox_id" required>';
                foreach ($compose_inboxes as $compose_inbox) {
                    $compose_label = (string) $compose_inbox['email_address'];
                    if (!empty($compose_inbox['display_name'])) $compose_label .= ' — ' . (string) $compose_inbox['display_name'];
                    echo '<option value="' . esc_attr((string) $compose_inbox['inbox_id']) . '">' . esc_html($compose_label) . '</option>';
                }
                echo '</select></label>';
                echo '<label>' . esc_html__('To', 'helpcenter-communication-suite') . '<input type="text" name="compose_to" required autocomplete="off" placeholder="' . esc_attr__('customer@example.com, another@example.com', 'helpcenter-communication-suite') . '"><small class="hccs-muted">' . esc_html__('Separate multiple addresses with commas, semicolons or new lines.', 'helpcenter-communication-suite') . '</small></label>';
                echo '<label>' . esc_html__('Cc (optional)', 'helpcenter-communication-suite') . '<input type="text" name="compose_cc" autocomplete="off"></label>';
                echo '<label>' . esc_html__('Subject', 'helpcenter-communication-suite') . '<input type="text" name="compose_subject" maxlength="998" required></label>';
                echo '<label>' . esc_html__('Message', 'helpcenter-communication-suite') . '<textarea name="compose_body" rows="8" maxlength="200000" required></textarea></label>';
                echo '<input type="hidden" name="compose_client_message_id" value="' . esc_attr($compose_client_id) . '"><input type="hidden" name="hccs_agent_compose_email" value="1">';
                echo '<button type="submit" class="hccs-button">' . esc_html__('Queue email', 'helpcenter-communication-suite') . '</button></form>';
                echo '<p class="hccs-muted">' . esc_html__('Email is stored in WordPress and sent by the configured Communication Suite mail transport. Delivery status is tracked in the existing outbox.', 'helpcenter-communication-suite') . '</p>';
            }
            echo '</section>';
        }

        if (isset($_GET['presence']) && sanitize_key(wp_unslash($_GET['presence'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('Your email availability has been updated.', 'helpcenter-communication-suite') . '</div>';
        if ($presence_error !== '') echo '<div class="hccs-notice error">' . esc_html($presence_error) . '</div>';
        if (isset($_GET['saved_view']) && sanitize_key(wp_unslash($_GET['saved_view'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('The inbox filter view has been saved.', 'helpcenter-communication-suite') . '</div>';
        if ($saved_view_error !== '') echo '<div class="hccs-notice error">' . esc_html($saved_view_error) . '</div>';
        echo '<section class="hccs-panel hccs-presence-panel"><form method="post" class="hccs-form"><input type="hidden" name="hccs_agent_presence" value="1">';
        wp_nonce_field('hccs_agent_presence_' . $user_id, 'hccs_presence_nonce');
        echo '<label>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '<select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available for email', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Maximum open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('This setting controls new Communication Suite email assignments only. It does not change your HCK ticket availability or existing assignments.', 'helpcenter-communication-suite') . '</p></section>';
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'queued') echo '<div class="hccs-notice">' . esc_html__('Your reply was saved in the WordPress delivery queue.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['note']) && sanitize_key(wp_unslash($_GET['note'])) === 'added') echo '<div class="hccs-notice">' . esc_html__('Your internal note was saved for staff only.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['follow_up']) && sanitize_key(wp_unslash($_GET['follow_up'])) === 'scheduled') echo '<div class="hccs-notice">' . esc_html__('The follow-up reminder has been scheduled.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['follow_up']) && sanitize_key(wp_unslash($_GET['follow_up'])) === 'complete') echo '<div class="hccs-notice">' . esc_html__('The follow-up has been marked complete.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['follow_up']) && sanitize_key(wp_unslash($_GET['follow_up'])) === 'cancel') echo '<div class="hccs-notice">' . esc_html__('The follow-up has been cancelled.', 'helpcenter-communication-suite') . '</div>';
        if ($tab === 'assigned') {
            echo '<section id="hccs-email-notifications" class="hccs-panel hccs-internal-notifications">';
            echo '<h2>' . esc_html__('Email notifications', 'helpcenter-communication-suite') . ' <span id="hccs-email-notification-count" class="hccs-unread-total">' . esc_html((string) $email_notification_count) . '</span>';
            echo '<button type="button" id="hccs-email-enable-desktop" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
            echo '<button type="button" id="hccs-email-mark-all" class="hccs-link-button">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></h2>';
            if (!$email_notifications) echo '<p class="hccs-muted" id="hccs-email-notification-empty">' . esc_html__('No unread email notifications.', 'helpcenter-communication-suite') . '</p>';
            echo '<ul id="hccs-email-notification-list">';
            foreach ($email_notifications as $email_notification) {
                $event_type = (string) $email_notification['event_type'];
                $customer_label = (string) $email_notification['customer_label'];
                $preview = $customer_label . ' · ' . (string) ($email_notification['subject'] ?: __('(No subject)', 'helpcenter-communication-suite'));
                if ($event_type === 'assignment_removed') {
                    echo '<li><div><strong>' . esc_html((string) $email_notification['notification_label']) . '</strong><span>' . esc_html($preview) . '</span><small>' . esc_html((string) $email_notification['created_at']) . '</small></div></li>';
                } else {
                    $notification_url = add_query_arg(array('thread'=>(int)$email_notification['thread_id']),home_url('/workspace/'));
                    echo '<li><a href="' . esc_url($notification_url) . '"><strong>' . esc_html((string) $email_notification['notification_label']) . '</strong><span>' . esc_html($preview) . '</span><small>' . esc_html((string) $email_notification['created_at']) . '</small></a></li>';
                }
            }
            echo '</ul><p class="hccs-muted" id="hccs-email-notification-status" aria-live="polite"></p></section>';
        }
        if (isset($_GET['closed']) && sanitize_key(wp_unslash($_GET['closed'])) === '1') echo '<div class="hccs-notice">' . esc_html__('The conversation has been closed.', 'helpcenter-communication-suite') . '</div>';
        echo '<div class="hccs-agent-layout' . ($thread ? ' has-selected-thread' : '') . '"><section class="hccs-panel hccs-inbox-list"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        echo '<form method="get" action="' . esc_url(home_url('/workspace/')) . '" class="hccs-form" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;margin:12px 0 18px">';
        echo '<input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
        echo '<label>' . esc_html__('Search', 'helpcenter-communication-suite') . '<input type="search" name="q" maxlength="120" placeholder="' . esc_attr__('Customer, email or subject', 'helpcenter-communication-suite') . '" value="' . esc_attr($list_filters['q']) . '"></label>';
        echo '<label>' . esc_html__('Priority', 'helpcenter-communication-suite') . '<select name="priority">';
        foreach (array('all' => __('All priorities', 'helpcenter-communication-suite'), 'urgent' => __('Urgent', 'helpcenter-communication-suite'), 'high' => __('High', 'helpcenter-communication-suite'), 'normal' => __('Normal', 'helpcenter-communication-suite'), 'low' => __('Low', 'helpcenter-communication-suite')) as $priority_key => $priority_label) {
            echo '<option value="' . esc_attr($priority_key) . '" ' . selected($list_filters['priority'], $priority_key, false) . '>' . esc_html($priority_label) . '</option>';
        }
        echo '</select></label><label>' . esc_html__('Sort by', 'helpcenter-communication-suite') . '<select name="sort">';
        foreach (array('recent' => __('Newest activity', 'helpcenter-communication-suite'), 'oldest' => __('Oldest activity', 'helpcenter-communication-suite'), 'priority' => __('Priority', 'helpcenter-communication-suite'), 'customer' => __('Customer name', 'helpcenter-communication-suite')) as $sort_key => $sort_label) {
            echo '<option value="' . esc_attr($sort_key) . '" ' . selected($list_filters['sort'], $sort_key, false) . '>' . esc_html($sort_label) . '</option>';
        }
        echo '</select></label><label>' . esc_html__('From date', 'helpcenter-communication-suite') . '<input type="date" name="date_from" value="' . esc_attr($list_filters['date_from']) . '"></label>';
        echo '<label>' . esc_html__('To date', 'helpcenter-communication-suite') . '<input type="date" name="date_to" value="' . esc_attr($list_filters['date_to']) . '"></label>';
        echo '<label>' . esc_html__('Rows per page', 'helpcenter-communication-suite') . '<select name="per_page">';
        foreach (array(10, 25, 50) as $size) echo '<option value="' . esc_attr((string) $size) . '" ' . selected($page_data['per_page'], $size, false) . '>' . esc_html((string) $size) . '</option>';
        echo '</select></label>';
        echo '<div style="display:flex;gap:8px;align-items:end"><button class="hccs-button" type="submit">' . esc_html__('Apply filters', 'helpcenter-communication-suite') . '</button><a class="hccs-back" href="' . esc_url(add_query_arg('tab', $tab, home_url('/workspace/'))) . '">' . esc_html__('Clear', 'helpcenter-communication-suite') . '</a></div></form>';
        echo '<section class="hccs-saved-thread-views" style="margin:10px 0 18px"><form method="post" class="hccs-form" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap">';
        echo '<input type="hidden" name="hccs_agent_saved_view_action" value="save">';
        foreach ($list_filters as $key => $value) echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '">';
        wp_nonce_field('hccs_agent_saved_views_' . $user_id, 'hccs_agent_saved_view_nonce');
        echo '<label>' . esc_html__('Save current filters as', 'helpcenter-communication-suite') . '<input type="text" name="saved_view_name" maxlength="48" required placeholder="' . esc_attr__('e.g. High priority replies', 'helpcenter-communication-suite') . '"></label>';
        echo '<button class="hccs-button" type="submit">' . esc_html__('Save view', 'helpcenter-communication-suite') . '</button></form>';
        if ($saved_views) {
            echo '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:8px"><strong>' . esc_html__('Saved views:', 'helpcenter-communication-suite') . '</strong>';
            foreach ($saved_views as $saved_view) {
                $saved_url = add_query_arg(array_merge(array('tab'=>$tab,'page'=>1), $saved_view['filters']), home_url('/workspace/'));
                echo '<div class="hccs-saved-view-item"><a class="hccs-back" href="' . esc_url($saved_url) . '">' . esc_html($saved_view['name']) . '</a> <form method="post" style="display:inline">';
                echo '<input type="hidden" name="hccs_agent_saved_view_action" value="delete"><input type="hidden" name="saved_view_id" value="' . esc_attr($saved_view['id']) . '">';
                wp_nonce_field('hccs_agent_saved_views_' . $user_id, 'hccs_agent_saved_view_nonce');
                echo '<button type="submit" class="hccs-link-button" aria-label="' . esc_attr(sprintf(__('Delete saved view %s', 'helpcenter-communication-suite'), $saved_view['name'])) . '">×</button></form></div>';
            }
            echo '</div>';
        }
        echo '</section>';
        if (!$rows) echo '<p class="hccs-muted">' . esc_html__('No conversations match these filters.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['thread_id']);
            $url = add_query_arg(array_merge($queue_context, array('thread' => $id)), home_url('/workspace/'));
            $customer = $row['customer_name'] ?: $row['customer_email'];
            $unread_badge = !empty($row['unread_count']) ? ' <em class="hccs-unread">' . esc_html((string) $row['unread_count']) . '</em>' : '';
            echo '<a class="hccs-thread-row' . ($thread && $thread_id === $id ? ' is-selected' : '') . '" href="' . esc_url($url) . '"' . ($thread && $thread_id === $id ? ' aria-current="page"' : '') . '><strong>' . esc_html($customer) . $unread_badge . '</strong><span>' . esc_html($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html($row['priority']) . ' · ' . esc_html($row['status']) . '</small></a>';
        }
        self::render_thread_pagination($page_data, home_url('/workspace/'), array_merge(array('tab'=>$tab), $list_filters, array('per_page'=>$page_data['per_page'])));
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($queue_url) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html($thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</h2><p class="hccs-muted">' . esc_html($thread['customer_name'] ?: $thread['customer_email']) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html($thread['inbox_email']) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                $is_internal_note = (string) ($message['visibility'] ?? '') === 'internal' || (string) ($message['direction'] ?? '') === 'internal';
                if ($is_internal_note) {
                    $note_author = (string) ($message['actor_name'] ?? '');
                    if ($note_author === '') $note_author = (string) ($message['sender_email'] ?? __('Staff member', 'helpcenter-communication-suite'));
                    echo '<article class="hccs-message hccs-internal-note"><small>' . esc_html__('INTERNAL NOTE · Visible only to staff', 'helpcenter-communication-suite') . ' · ' . esc_html($note_author) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div></article>';
                    continue;
                }
                echo '<article class="hccs-message"><small>' . esc_html($message['sender_email']) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div>';
                if (!empty($message['attachments'])) {
                    echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                    foreach ($message['attachments'] as $attachment) {
                        $attachment_id = absint($attachment['attachment_id']);
                        $file_name = (string) $attachment['file_name'];
                        $file_mime = strtolower((string) $attachment['mime_type']);
                        $file_size = size_format((int) $attachment['file_size']);
                        if ($attachment['scan_status'] === 'clean') {
                            $base_url = rest_url('hccs/v1/agent/attachments/' . $attachment_id);
                            $nonce = HCCS_Session_Auth::create_rest_nonce();
                            $download_url = add_query_arg('_wpnonce', $nonce, $base_url);
                            $preview_url = add_query_arg(array('_wpnonce' => $nonce, 'view' => 'preview'), $base_url);
                            echo '<li class="hccs-attachment-file"><div class="hccs-attachment-file-meta"><strong>' . esc_html($file_name) . '</strong> <small>' . esc_html($file_size) . ' · ' . esc_html($file_mime) . '</small><span class="hccs-attachment-actions">';
                            if (HCCS_Attachments::can_preview_mime($file_mime)) {
                                echo '<a href="' . esc_url($preview_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($file_mime === 'application/pdf' ? __('Preview PDF', 'helpcenter-communication-suite') : __('Open preview', 'helpcenter-communication-suite')) . '</a>';
                            }
                            echo '<a href="' . esc_url($download_url) . '">' . esc_html__('Download', 'helpcenter-communication-suite') . '</a></span></div>';
                            if (strpos($file_mime, 'image/') === 0 && HCCS_Attachments::can_preview_mime($file_mime)) {
                                echo '<a class="hccs-attachment-image-link" href="' . esc_url($preview_url) . '" target="_blank" rel="noopener noreferrer"><img class="hccs-attachment-image-preview" src="' . esc_url($preview_url) . '" alt="' . esc_attr($file_name) . '" loading="lazy" decoding="async"></a>';
                            }
                            echo '</li>';
                        } elseif ($attachment['scan_status'] === 'quarantined') {
                            echo '<li class="hccs-attachment-blocked">' . esc_html($file_name) . ' <small>' . esc_html__('Quarantined — preview and download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        } else {
                            echo '<li class="hccs-attachment-blocked">' . esc_html($file_name) . ' <small>' . esc_html__('Security scan pending — preview and download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        }
                    }
                    echo '</ul></div>';
                }
                echo '</article>';
            }
            echo '</div>';
            $current_agent = get_user_by('id', $user_id);
            $can_add_internal_note = $current_agent && (HCCS_Authorization::is_supervisor($current_agent) || user_can($current_agent, 'hck_reply_tickets'));
            $follow_ups = isset($detail['follow_ups']) && is_array($detail['follow_ups']) ? $detail['follow_ups'] : array();
            echo '<section class="hccs-panel hccs-follow-up-panel"><h3>' . esc_html__('Follow-up reminders', 'helpcenter-communication-suite') . '</h3>';
            if (!$follow_ups) {
                echo '<p class="hccs-muted">' . esc_html__('No follow-up reminders have been scheduled for this conversation.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<div class="hccs-follow-up-list">';
                foreach ($follow_ups as $follow_up) {
                    $follow_up_status = (string) $follow_up['status'];
                    $due_label = get_date_from_gmt((string) $follow_up['due_at'], get_option('date_format') . ' ' . get_option('time_format'));
                    $creator_label = (string) ($follow_up['creator_name'] ?: __('Former user', 'helpcenter-communication-suite'));
                    echo '<article class="hccs-follow-up-item"><div><strong>' . esc_html($due_label) . '</strong> <span class="hccs-muted">· ' . esc_html(ucfirst($follow_up_status)) . '</span>';
                    if ((string) $follow_up['note'] !== '') echo '<p>' . esc_html($follow_up['note']) . '</p>';
                    echo '<small class="hccs-muted">' . esc_html(sprintf(__('Scheduled by %s', 'helpcenter-communication-suite'), $creator_label)) . '</small></div>';
                    if ($follow_up_status === 'pending' && $can_add_internal_note) {
                        echo '<form method="post" class="hccs-follow-up-actions">';
                        wp_nonce_field('hccs_follow_up_' . $thread_id, 'hccs_follow_up_nonce');
                        echo '<input type="hidden" name="hccs_agent_follow_up_action" value="1"><input type="hidden" name="follow_up_id" value="' . esc_attr((string) $follow_up['follow_up_id']) . '"><button class="hccs-button" type="submit" name="follow_up_action" value="complete">' . esc_html__('Complete', 'helpcenter-communication-suite') . '</button><button class="hccs-link-button" type="submit" name="follow_up_action" value="cancel">' . esc_html__('Cancel', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</article>';
                }
                echo '</div>';
            }
            if ($can_add_internal_note && $tab !== 'closed' && !in_array((string) $thread['status'], array('closed', 'archived'), true)) {
                echo '<form id="hccs-follow-up-form" class="hccs-form" method="post" style="margin-top:14px">';
                wp_nonce_field('hccs_follow_up_' . $thread_id, 'hccs_follow_up_nonce');
                echo '<input type="hidden" name="hccs_agent_follow_up" value="1"><input type="hidden" id="hccs-follow-up-due-utc" name="follow_up_due_at" value="">';
                echo '<label>' . esc_html__('Reminder date and time', 'helpcenter-communication-suite') . '<input id="hccs-follow-up-due-local" type="datetime-local" required></label>';
                echo '<label>' . esc_html__('Reminder note (optional)', 'helpcenter-communication-suite') . '<input type="text" name="follow_up_note" maxlength="500" placeholder="' . esc_attr__('e.g. Check whether the customer received the replacement', 'helpcenter-communication-suite') . '"></label>';
                echo '<button class="hccs-button" type="submit">' . esc_html__('Schedule follow-up', 'helpcenter-communication-suite') . '</button></form>';
                echo <<<'HCCSFOLLOWUPJS'
<script>
(function(){
 const form=document.getElementById("hccs-follow-up-form");
 const local=document.getElementById("hccs-follow-up-due-local");
 const utc=document.getElementById("hccs-follow-up-due-utc");
 if(!form||!local||!utc)return;
 const min=new Date(Date.now()+120000);min.setSeconds(0,0);
 const pad=n=>String(n).padStart(2,"0");
 local.min=min.getFullYear()+"-"+pad(min.getMonth()+1)+"-"+pad(min.getDate())+"T"+pad(min.getHours())+":"+pad(min.getMinutes());
 form.addEventListener("submit",function(event){
  const value=local.value;
  const instant=value?new Date(value):null;
  if(!instant||Number.isNaN(instant.getTime())||instant.getTime()<Date.now()+60000){
   event.preventDefault();
   local.setCustomValidity("Choose a date and time at least one minute from now.");
   local.reportValidity();
   return;
  }
  local.setCustomValidity("");
  utc.value=instant.toISOString();
 });
})();
</script>
HCCSFOLLOWUPJS;
            }
            echo '</section>';
            if ($tab !== 'closed' && !in_array((string) $thread['status'], array('closed', 'archived'), true) && $can_add_internal_note) {
                echo '<form class="hccs-internal-note-form" method="post">';
                wp_nonce_field('hccs_note_' . $thread_id, 'hccs_note_nonce');
                echo '<label>' . esc_html__('Internal note · visible only to staff', 'helpcenter-communication-suite') . '<textarea name="note_text" rows="3" maxlength="20000" required placeholder="' . esc_attr__('Add context for another agent. This will not be sent to the customer.', 'helpcenter-communication-suite') . '"></textarea></label><button class="hccs-button" type="submit" name="hccs_agent_note" value="1">' . esc_html__('Add internal note', 'helpcenter-communication-suite') . '</button></form>';
            }
            if ($tab !== 'closed' && !in_array((string) $thread['status'], array('closed', 'archived'), true) && !empty($thread['sending_enabled']) && $thread['reply_policy'] === 'allowed') {
                echo '<form id="hccs-reply-form" class="hccs-reply-form" method="post" enctype="multipart/form-data">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<input type="hidden" name="hccs_agent_reply" value="1">';
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea id="hccs-reply-text" name="reply_text" rows="5" maxlength="200000">' . esc_textarea($reply_draft) . '</textarea></label><label>' . esc_html__('Attach a file (PDF, image, TXT, CSV, DOC/DOCX, XLS/XLSX; max 10 MB)', 'helpcenter-communication-suite') . '<input type="file" name="reply_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button type="submit" class="hccs-button">' . esc_html__('Queue reply', 'helpcenter-communication-suite') . '</button><p id="hccs-reply-draft-status" class="hccs-muted" role="status" aria-live="polite">' . esc_html__('Drafts save automatically as you type.', 'helpcenter-communication-suite') . '</p></form><p class="hccs-muted">' . esc_html__('Replies and attachments are stored in WordPress. Attachments are sent only after a trusted scanner marks them clean and SMTP2GO is configured.', 'helpcenter-communication-suite') . '</p>';
                $draft_config = array(
                    'endpoint' => rest_url('hccs/v1/agent/threads/' . $thread_id . '/draft'),
                    'nonce' => HCCS_Session_Auth::create_rest_nonce(),
                    'labels' => array(
                        'saving' => __('Saving draft…', 'helpcenter-communication-suite'),
                        'saved' => __('Draft saved automatically.', 'helpcenter-communication-suite'),
                        'unsaved' => __('Unsaved draft changes.', 'helpcenter-communication-suite'),
                        'failed' => __('Draft could not be saved. Keep this page open and retry.', 'helpcenter-communication-suite'),
                    ),
                );
                echo '<script type="application/json" id="hccs-reply-draft-config">' . wp_json_encode($draft_config) . '</script>';
                echo <<<'HCCSREPLYDRAFTJS'
<script>
(function(){
 const configNode=document.getElementById("hccs-reply-draft-config");
 const form=document.getElementById("hccs-reply-form");
 if(!configNode||!form)return;
 let config;try{config=JSON.parse(configNode.textContent)}catch(e){return}
 const textarea=form.querySelector('textarea[name="reply_text"]');
 const status=document.getElementById("hccs-reply-draft-status");
 const submitButton=form.querySelector('button[type="submit"]');
 if(!textarea||!status||!submitButton)return;
 let timer=null,saveChain=Promise.resolve(true),lastSaved=textarea.value,allowSubmit=false,paused=false;
 const headers={"X-WP-Nonce":config.nonce,"Content-Type":"application/json","Accept":"application/json"};
 function message(key){return (config.labels&&config.labels[key])||key}
 async function persistUntilStable(){
  const snapshot=textarea.value;
  if(snapshot===lastSaved)return true;
  status.textContent=message("saving");
  try{
   const response=await fetch(config.endpoint,{method:"POST",credentials:"same-origin",headers:headers,body:JSON.stringify({body:snapshot})});
   if(!response.ok)throw new Error("draft_save_failed");
   const data=await response.json();
   lastSaved=data.saved?snapshot:"";
   if(textarea.value!==snapshot)return await persistUntilStable();
   status.textContent=message("saved");
   return true;
  }catch(error){
   status.textContent=message("failed");
   return false;
  }
 }
 function saveNow(){
  saveChain=saveChain.catch(function(){return false}).then(function(){return persistUntilStable()});
  return saveChain;
 }
 function scheduleSave(){
  if(paused)return;
  window.clearTimeout(timer);
  status.textContent=message("unsaved");
  timer=window.setTimeout(function(){saveNow()},700);
 }
 textarea.addEventListener("input",scheduleSave);
 form.addEventListener("submit",async function(event){
  if(allowSubmit)return;
  event.preventDefault();
  if(paused)return;
  paused=true;
  window.clearTimeout(timer);
  submitButton.disabled=true;
  const ok=await saveNow();
  if(!ok){
   paused=false;
   submitButton.disabled=false;
   return;
  }
  allowSubmit=true;
  form.submit();
 });
})();
</script>
HCCSREPLYDRAFTJS;
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
            if ($tab !== 'closed' && !in_array((string) $thread['status'], array('closed', 'archived'), true)) {
                echo '<form method="post" class="hccs-form" style="margin-top:14px">';
                echo '<input type="hidden" name="hccs_agent_close" value="1">';
                wp_nonce_field('hccs_close_' . $thread_id, 'hccs_close_nonce');
                echo '<button class="hccs-button" type="submit">' . esc_html__('Close conversation', 'helpcenter-communication-suite') . '</button></form>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($tab === 'assigned') {
            $notification_config = array(
                'endpoint' => rest_url('hccs/v1/agent/thread-notifications'),
                'readEndpoint' => rest_url('hccs/v1/agent/thread-notifications/read'),
                'nonce' => HCCS_Session_Auth::create_rest_nonce(),
                'latestId' => $email_notification_latest,
                'desktopEnabled' => !empty(HCCS_Internal_Messaging::notification_preferences($user_id)['desktop']),
                'labels' => array('empty'=>__('No unread email notifications.','helpcenter-communication-suite'),'markFailed'=>__('Could not mark notifications as read.','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-email-notification-config">' . wp_json_encode($notification_config) . '</script>';
            echo <<<'HCCSEMAILJS'
<script>
(function(){const node=document.getElementById("hccs-email-notification-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}
const list=document.getElementById("hccs-email-notification-list"),count=document.getElementById("hccs-email-notification-count"),status=document.getElementById("hccs-email-notification-status"),enable=document.getElementById("hccs-email-enable-desktop"),markAll=document.getElementById("hccs-email-mark-all");let lastId=Number(cfg.latestId||0),busy=false;
const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};const esc=v=>String(v==null?"":v);
function render(items){if(!list)return;list.replaceChildren();const empty=document.getElementById("hccs-email-notification-empty");if(!items.length){const p=document.createElement("p");p.className="hccs-muted";p.id="hccs-email-notification-empty";p.textContent=cfg.labels.empty;list.parentNode.insertBefore(p,list);if(count)count.textContent="0";return}if(empty)empty.remove();items.forEach(n=>{const li=document.createElement("li"),event=esc(n.notification_label||"Email conversation updated"),preview=esc(n.customer_label||n.customer_email)+" · "+esc(n.subject||"(No subject)"),small=document.createElement("small"),strong=document.createElement("strong"),span=document.createElement("span");strong.textContent=event;span.textContent=preview;small.textContent=esc(n.created_at);if(n.event_type!=="assignment_removed"){const a=document.createElement("a");a.href=location.pathname+"?thread="+Number(n.thread_id);a.append(strong,span,small);li.appendChild(a)}else{const div=document.createElement("div");div.append(strong,span,small);li.appendChild(div)}list.appendChild(li)});if(count)count.textContent=String(items.length)}
async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("after_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers});if(!response.ok)return;const data=await response.json();(data.new_items||[]).forEach(n=>{if(cfg.desktopEnabled&&"Notification"in window&&Notification.permission==="granted"){const notice=new Notification(esc(n.notification_label),{body:esc(n.customer_label||n.customer_email)+" · "+esc(n.subject||"(No subject)")});if(n.event_type!=="assignment_removed")notice.onclick=()=>{window.location.href=location.pathname+"?thread="+Number(n.thread_id)}}});lastId=Math.max(lastId,Number(data.latest_id)||0);render(data.items||[]);if(count)count.textContent=String(data.unread_total||0)}catch(e){}finally{busy=false}}
if(enable)enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const result=await Notification.requestPermission();enable.textContent=result==="granted"?"Desktop alerts enabled":"Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});
if(markAll)markAll.addEventListener("click",async()=>{markAll.disabled=true;try{const response=await fetch(cfg.readEndpoint,{method:"POST",credentials:"same-origin",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!response.ok)throw new Error();const data=await response.json();if(count)count.textContent=String(data.unread_total||0);if(list)list.replaceChildren();const empty=document.createElement("p");empty.className="hccs-muted";empty.textContent=cfg.labels.empty;if(list)list.parentNode.insertBefore(empty,list);if(status)status.textContent="All email notifications marked as read."}catch(e){if(status)status.textContent=cfg.labels.markFailed}finally{markAll.disabled=false}});
if(enable&&window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled";document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,8000)})();
</script>
HCCSEMAILJS;
        }
        self::html_end();
    }


    private static function internal_chat_workspace(int $user_id): void {
        $notice = '';
        $error = '';
        $conversation_id = absint($_GET['conversation'] ?? 0);
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_internal_action'])) {
            $nonce = sanitize_text_field(wp_unslash($_POST['hccs_internal_nonce'] ?? ''));
            if (!wp_verify_nonce($nonce, 'hccs_internal_chat_' . $user_id)) {
                $error = __('The internal chat form expired. Refresh and try again.', 'helpcenter-communication-suite');
            } else {
                $action = sanitize_key(wp_unslash($_POST['hccs_internal_action']));
                if ($action === 'send') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::send($conversation_id, $user_id, (string) wp_unslash($_POST['message_body'] ?? ''), isset($_FILES['internal_attachment']) ? $_FILES['internal_attachment'] : array(), absint($_POST['parent_message_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('conversation'=>$conversation_id,'sent'=>'1'), home_url('/workspace/team/')));
                        exit;
                    }
                } elseif ($action === 'direct') {
                    $result = HCCS_Internal_Messaging::create_direct($user_id, absint($_POST['other_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('conversation'=>(int)$result), home_url('/workspace/team/')));
                        exit;
                    }
                } elseif ($action === 'group') {
                    $ids = array_map('absint', (array) ($_POST['participant_ids'] ?? array()));
                    $result = HCCS_Internal_Messaging::create_group($user_id, sanitize_text_field(wp_unslash($_POST['group_title'] ?? '')), $ids);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('conversation'=>(int)$result), home_url('/workspace/team/')));
                        exit;
                    }
                } elseif ($action === 'group_add') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::add_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0), $user_id);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/workspace/team/'))); exit; }
                } elseif ($action === 'group_remove') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::remove_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0), $user_id);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/workspace/team/'))); exit; }
                } elseif ($action === 'group_leave') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::leave_group($conversation_id, $user_id);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg('left_group','1',home_url('/workspace/team/'))); exit; }
                } elseif ($action === 'group_transfer') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::transfer_group_ownership($conversation_id, absint($_POST['new_owner_id'] ?? 0), $user_id);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('conversation'=>$conversation_id,'members_updated'=>'1'),home_url('/workspace/team/'))); exit; }
                } elseif ($action === 'group_moderator') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::set_group_moderator($conversation_id, absint($_POST['member_user_id'] ?? 0), !empty($_POST['make_moderator']), $user_id);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('conversation'=>$conversation_id,'members_updated'=>'1'),home_url('/workspace/team/'))); exit; }
                } else {
                    $error = __('Unknown internal chat action.', 'helpcenter-communication-suite');
                }
            }
        }

        $conversations = HCCS_Internal_Messaging::conversations_for_user($user_id);
        $messages = array();
        $conversation_error = '';
        if ($conversation_id) {
            $messages = HCCS_Internal_Messaging::messages_for_user($conversation_id, $user_id);
            if (is_wp_error($messages)) {
                $conversation_error = $messages->get_error_message();
                $messages = array();
            }
        }
        $agents = HCCS_Internal_Messaging::eligible_agents();
        $notifications = HCCS_Internal_Messaging::notifications_for_user($user_id, 12);
        self::html_start(__('Internal team chat', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a href="' . esc_url(home_url('/workspace/mail/')) . '">' . esc_html__('Mail inbox', 'helpcenter-communication-suite') . '</a><a class="active" href="' . esc_url(home_url('/workspace/team/')) . '">' . esc_html__('Team', 'helpcenter-communication-suite') . '</a></nav>';
        if ($error !== '') echo '<div class="hccs-notice error">' . esc_html($error) . '</div>';
        if (isset($_GET['sent'])) echo '<div class="hccs-notice">' . esc_html__('Internal message sent.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['members_updated'])) echo '<div class="hccs-notice">' . esc_html__('Group membership updated.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['left_group'])) echo '<div class="hccs-notice">' . esc_html__('You left the group.', 'helpcenter-communication-suite') . '</div>';
        echo '<section id="hccs-internal-notifications" class="hccs-panel hccs-internal-notifications"><h2>' . esc_html__('Unread internal notifications', 'helpcenter-communication-suite') . ' <span id="hccs-unread-total" class="hccs-unread-total">' . esc_html((string)count($notifications)) . '</span> <button type="button" id="hccs-enable-desktop-notifications" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button></h2>';
        if (!$notifications) echo '<p class="hccs-muted" id="hccs-notification-empty">' . esc_html__('You are all caught up.', 'helpcenter-communication-suite') . '</p>';
        echo '<ul id="hccs-notification-list">';
        foreach ($notifications as $notification) {
            $target_id = (int)$notification['conversation_id'];
            $label = $notification['conversation_type'] === 'group' ? $notification['title'] : self::direct_conversation_title($target_id, $user_id);
            $target_url = add_query_arg(array('conversation'=>$target_id), home_url('/workspace/team/'));
            $preview = wp_trim_words((string)$notification['message_body'], 14);
            echo '<li><a href="' . esc_url($target_url) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($notification['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html($preview) . '</span><small>' . esc_html($notification['created_at']) . '</small></a></li>';
        }
        echo '</ul>';
        echo '</section>';
        $notification_api = array('history'=>rest_url('hccs/v1/agent/notification-history'),'read'=>rest_url('hccs/v1/agent/notification-read'),'preferences'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>HCCS_Session_Auth::create_rest_nonce());
        echo '<section class="hccs-panel hccs-notification-center" id="hccs-notification-center"><div class="hccs-notification-center-head"><div><h2>' . esc_html__('Notification settings & history', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Manage your internal alerts and review previous notifications.', 'helpcenter-communication-suite') . '</p></div><button type="button" class="hccs-button" id="hccs-notification-mark-all">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></div><div class="hccs-notification-preferences"><label><input type="checkbox" id="hccs-pref-in-app" checked> ' . esc_html__('Show in-app internal notifications', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" id="hccs-pref-desktop" checked> ' . esc_html__('Allow desktop notifications', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-pref-save">' . esc_html__('Save preferences', 'helpcenter-communication-suite') . '</button><span id="hccs-pref-status" role="status" aria-live="polite"></span></div><div class="hccs-notification-history-head"><h3>' . esc_html__('Notification history', 'helpcenter-communication-suite') . '</h3><span id="hccs-history-count" class="hccs-muted"></span></div><ol id="hccs-notification-history" class="hccs-history-list"><li class="hccs-muted">' . esc_html__('Loading notification history…', 'helpcenter-communication-suite') . '</li></ol><div class="hccs-history-pagination"><button type="button" class="hccs-button" id="hccs-history-prev" disabled>' . esc_html__('Previous', 'helpcenter-communication-suite') . '</button><span id="hccs-history-page" class="hccs-muted">1</span><button type="button" class="hccs-button" id="hccs-history-next" disabled>' . esc_html__('Next', 'helpcenter-communication-suite') . '</button></div></section>';
        echo '<script type="application/json" id="hccs-notification-center-config">' . wp_json_encode($notification_api) . '</script>';
        echo '<div class="hccs-internal-layout"><aside class="hccs-panel"><h2>' . esc_html__('Team conversations', 'helpcenter-communication-suite') . '</h2>';
        if (!$conversations) echo '<p class="hccs-muted">' . esc_html__('No internal conversations yet. Start a direct message below.', 'helpcenter-communication-suite') . '</p>';
        foreach ($conversations as $conversation) {
            $id = (int) $conversation['conversation_id'];
            $label = $conversation['conversation_type'] === 'group' ? $conversation['title'] : self::direct_conversation_title($id, $user_id);
            $url = add_query_arg(array('conversation'=>$id), home_url('/workspace/team/'));
            $unread = (int) ($conversation['unread_count'] ?? 0);
            echo '<a class="hccs-internal-row ' . ($id === $conversation_id ? 'active' : '') . '" href="' . esc_url($url) . '"><strong>' . esc_html($label) . ($unread ? ' <em class="hccs-unread">' . esc_html((string)$unread) . '</em>' : '') . '</strong><span>' . esc_html(wp_trim_words((string) $conversation['last_message'], 12)) . '</span><small>' . esc_html($conversation['last_message_at'] ?: $conversation['updated_at']) . '</small></a>';
        }
        echo '<h3>' . esc_html__('Start a direct message', 'helpcenter-communication-suite') . '</h3><form method="post" class="hccs-internal-form">';
        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
        echo '<input type="hidden" name="hccs_internal_action" value="direct"><select name="other_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
        foreach ($agents as $agent) {
            if ((int)$agent->ID === $user_id) continue;
            echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
        }
        echo '</select><button class="hccs-button" type="submit">' . esc_html__('Open direct message', 'helpcenter-communication-suite') . '</button></form>';
        if (HCCS_Authorization::can_manage_suite()) {
            echo '<h3>' . esc_html__('Create a group', 'helpcenter-communication-suite') . '</h3><form method="post" class="hccs-internal-form">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<input type="hidden" name="hccs_internal_action" value="group"><label>' . esc_html__('Group name', 'helpcenter-communication-suite') . '<input name="group_title" maxlength="120" required></label><label>' . esc_html__('Add agents', 'helpcenter-communication-suite') . '<select name="participant_ids[]" multiple size="5">';
            foreach ($agents as $agent) {
                if ((int)$agent->ID === $user_id) continue;
                echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
            }
            echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Create group', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</aside><section class="hccs-panel hccs-internal-detail">';
        if ($conversation_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($conversation_error) . '</div>';
        } elseif ($conversation_id && $conversation_error === '') {
            $selected = null;
            foreach ($conversations as $item) if ((int)$item['conversation_id'] === $conversation_id) $selected = $item;
            $heading = $selected && $selected['conversation_type'] === 'group' ? $selected['title'] : self::direct_conversation_title($conversation_id, $user_id);
            echo '<h2>' . esc_html($heading) . '</h2>';
            if ($selected && $selected['conversation_type'] === 'group') {
                $members = HCCS_Internal_Messaging::group_participants($conversation_id, $user_id);
                $my_group_role = 'member';
                foreach ($members as $member) {
                    if ((int)$member['user_id'] === $user_id) { $my_group_role = (string)$member['role']; break; }
                }
                $is_group_supervisor = HCCS_Authorization::can_manage_suite();
                $can_manage_group = $is_group_supervisor || in_array($my_group_role, array('owner','moderator'), true);
                $can_manage_roles = $is_group_supervisor || $my_group_role === 'owner';
                echo '<section class="hccs-group-members"><div class="hccs-group-members-heading"><strong>' . esc_html__('Group members', 'helpcenter-communication-suite') . '</strong><span class="hccs-role-chip">' . esc_html(ucfirst($my_group_role)) . '</span></div><ul>';
                foreach ($members as $member) {
                    $member_role = (string)$member['role'];
                    $member_id = (int)$member['user_id'];
                    $role_label = $member_role === 'owner' ? __('Owner', 'helpcenter-communication-suite') : ($member_role === 'moderator' ? __('Moderator', 'helpcenter-communication-suite') : __('Member', 'helpcenter-communication-suite'));
                    echo '<li><span>' . esc_html($member['display_name'] ?: $member['user_email']) . ' <small class="hccs-group-role-label">' . esc_html($role_label) . '</small></span>';
                    $can_remove = $can_manage_group && $member_role !== 'owner'
                        && ($is_group_supervisor || $my_group_role === 'owner' || ($my_group_role === 'moderator' && $member_role === 'member'));
                    if ($can_remove) {
                        echo '<form method="post" class="hccs-group-inline-form">';
                        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                        echo '<input type="hidden" name="hccs_internal_action" value="group_remove"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="member_user_id" value="' . esc_attr((string)$member_id) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</li>';
                }
                echo '</ul>';
                if ($can_manage_group) {
                    $member_ids = array_map(static function($member) { return (int)$member['user_id']; }, $members);
                    echo '<form method="post" class="hccs-internal-form hccs-group-management-form"><input type="hidden" name="hccs_internal_action" value="group_add"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<label>' . esc_html__('Add an agent', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
                    foreach ($agents as $agent) {
                        if (in_array((int)$agent->ID, $member_ids, true)) continue;
                        echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Add to group', 'helpcenter-communication-suite') . '</button></form>';
                }
                if ($can_manage_roles) {
                    echo '<div class="hccs-group-owner-controls"><h4>' . esc_html__('Group ownership', 'helpcenter-communication-suite') . '</h4><form method="post" class="hccs-internal-form">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<input type="hidden" name="hccs_internal_action" value="group_transfer"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><label>' . esc_html__('Transfer ownership to', 'helpcenter-communication-suite') . '<select name="new_owner_id" required><option value="">' . esc_html__('Choose a group member', 'helpcenter-communication-suite') . '</option>';
                    foreach ($members as $member) {
                        if ((int)$member['user_id'] === $user_id) continue;
                        echo '<option value="' . esc_attr((string)$member['user_id']) . '">' . esc_html(($member['display_name'] ?: $member['user_email']) . ' · ' . ucfirst((string)$member['role'])) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Transfer ownership', 'helpcenter-communication-suite') . '</button></form>';
                    echo '<h4>' . esc_html__('Moderator roles', 'helpcenter-communication-suite') . '</h4><form method="post" class="hccs-internal-form">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<input type="hidden" name="hccs_internal_action" value="group_moderator"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><label>' . esc_html__('Participant', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose a member', 'helpcenter-communication-suite') . '</option>';
                    foreach ($members as $member) {
                        if ((int)$member['user_id'] === $user_id || $member['role'] === 'owner') continue;
                        echo '<option value="' . esc_attr((string)$member['user_id']) . '">' . esc_html($member['display_name'] ?: $member['user_email']) . '</option>';
                    }
                    echo '</select></label><label>' . esc_html__('Role action', 'helpcenter-communication-suite') . '<select name="make_moderator"><option value="1">' . esc_html__('Make moderator', 'helpcenter-communication-suite') . '</option><option value="0">' . esc_html__('Set as member', 'helpcenter-communication-suite') . '</option></select></label><button class="hccs-button" type="submit">' . esc_html__('Update role', 'helpcenter-communication-suite') . '</button></form></div>';
                }
                if ($my_group_role !== 'owner') {
                    echo '<form method="post" class="hccs-group-leave-form">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<input type="hidden" name="hccs_internal_action" value="group_leave"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Leave group', 'helpcenter-communication-suite') . '</button></form>';
                } else {
                    echo '<p class="hccs-muted">' . esc_html__('As the owner, transfer ownership before leaving this group.', 'helpcenter-communication-suite') . '</p>';
                }
                echo '</section>';
            }
            $message_lookup = array();
            foreach ($messages as $message_row) $message_lookup[(int)$message_row['message_id']] = $message_row;
            $last_message_id = $messages ? (int) end($messages)['message_id'] : 0;
            echo '<section class="hccs-panel hccs-team-conversation-tools" id="hccs-team-conversation-tools">';
            echo '<div class="hccs-team-tools-top"><strong>' . esc_html__('Conversation tools', 'helpcenter-communication-suite') . '</strong><span id="hccs-team-live-status" aria-live="polite">' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span></div>';
            echo '<div class="hccs-team-tools-actions"><button type="button" class="hccs-button" id="hccs-team-save-conversation">' . esc_html__('Save conversation', 'helpcenter-communication-suite') . '</button><button type="button" class="hccs-button" id="hccs-team-show-pins">' . esc_html__('Pinned messages', 'helpcenter-communication-suite') . '</button><button type="button" class="hccs-button" id="hccs-team-show-saved">' . esc_html__('My saved conversations', 'helpcenter-communication-suite') . '</button></div>';
            echo '<div class="hccs-team-search-tools"><label for="hccs-team-search-query">' . esc_html__('Search messages', 'helpcenter-communication-suite') . '</label><div><input id="hccs-team-search-query" type="search" minlength="2" maxlength="100" placeholder="' . esc_attr__('Search this conversation…', 'helpcenter-communication-suite') . '"><button type="button" class="hccs-button" id="hccs-team-search-submit">' . esc_html__('Search', 'helpcenter-communication-suite') . '</button></div><div id="hccs-team-search-results" aria-live="polite"></div></div>';
            echo '<div class="hccs-team-preference-tools"><label>' . esc_html__('Notifications', 'helpcenter-communication-suite') . '<select id="hccs-team-notification-mode"><option value="all">' . esc_html__('All messages', 'helpcenter-communication-suite') . '</option><option value="mentions">' . esc_html__('Mentions only', 'helpcenter-communication-suite') . '</option><option value="off">' . esc_html__('Off', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Mute', 'helpcenter-communication-suite') . '<select id="hccs-team-mute"><option value="0">' . esc_html__('Not muted', 'helpcenter-communication-suite') . '</option><option value="3600">' . esc_html__('1 hour', 'helpcenter-communication-suite') . '</option><option value="28800">' . esc_html__('8 hours', 'helpcenter-communication-suite') . '</option><option value="86400">' . esc_html__('24 hours', 'helpcenter-communication-suite') . '</option><option value="604800">' . esc_html__('7 days', 'helpcenter-communication-suite') . '</option><option value="forever">' . esc_html__('Until turned on', 'helpcenter-communication-suite') . '</option></select></label><label class="hccs-team-toggle"><input id="hccs-team-sound" type="checkbox" checked> ' . esc_html__('Sound', 'helpcenter-communication-suite') . '</label><label class="hccs-team-toggle"><input id="hccs-team-desktop" type="checkbox" checked> ' . esc_html__('Desktop alerts', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-team-save-preferences">' . esc_html__('Save settings', 'helpcenter-communication-suite') . '</button></div>';
            echo '<div id="hccs-team-tool-results" aria-live="polite"></div></section>';
            echo '<div class="hccs-message-list" id="hccs-message-list" data-last-message-id="' . esc_attr((string)$last_message_id) . '">';
            if (!$messages) echo '<p class="hccs-muted">' . esc_html__('No messages yet. Send the first message.', 'helpcenter-communication-suite') . '</p>';
            foreach ($messages as $message) {
                $mine = (int)$message['sender_user_id'] === $user_id;
                $message_id = (int)$message['message_id'];
                $parent_id = absint($message['parent_message_id'] ?? 0);
                $deleted = !empty($message['deleted_at']);
                $read_by = is_array($message['read_by'] ?? null) ? $message['read_by'] : array();
                $reactions = is_array($message['reactions'] ?? null) ? $message['reactions'] : array();
                echo '<article id="hccs-message-' . esc_attr((string)$message_id) . '" data-message-id="' . esc_attr((string)$message_id) . '" data-sender-id="' . esc_attr((string)$message['sender_user_id']) . '" data-message-body="' . esc_attr($message['message_body']) . '" data-parent-message-id="' . esc_attr((string)$parent_id) . '" data-reply-count="' . esc_attr((string)absint($message['reply_count'] ?? 0)) . '" data-is-pinned="' . (!empty($message['is_pinned']) ? '1' : '0') . '" data-reactions="' . esc_attr(wp_json_encode($reactions)) . '" data-created-at="' . esc_attr((string)$message['created_at']) . '" data-deleted="' . ($deleted ? '1' : '0') . '" class="hccs-message ' . ($mine ? 'mine' : '') . ($deleted ? ' deleted' : '') . '">';
                echo '<small class="hccs-message-meta">' . esc_html($message['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ' · ' . esc_html($message['created_at']) . ($deleted ? '' : (!empty($message['edited_at']) ? ' · ' . esc_html__('Edited', 'helpcenter-communication-suite') : '')) . '</small>';
                if ($parent_id && isset($message_lookup[$parent_id])) {
                    $parent = $message_lookup[$parent_id];
                    echo '<div class="hccs-reply-context">' . esc_html__('Replying to', 'helpcenter-communication-suite') . ' ' . esc_html($parent['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html(wp_trim_words((string)$parent['message_body'], 18)) . '</div>';
                }
                echo '<div class="hccs-message-body">' . nl2br(esc_html($message['message_body'])) . '</div>';
                if ($mine && $read_by) {
                    echo '<small class="hccs-message-read-receipt">' . esc_html__('Seen by', 'helpcenter-communication-suite') . ' ' . esc_html(implode(', ', $read_by)) . '</small>';
                }
                foreach (($message['attachments'] ?? array()) as $attachment) {
                    if ($attachment['scan_status'] === 'clean') {
                        $download = add_query_arg('_wpnonce', HCCS_Session_Auth::create_rest_nonce(), rest_url('hccs/v1/agent/internal-attachments/' . (int)$attachment['attachment_id']));
                        echo '<p class="hccs-internal-attachment"><a href="' . esc_url($download) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int)$attachment['file_size'])) . '</small></p>';
                    } else {
                        echo '<p class="hccs-internal-attachment hccs-attachment-pending">' . esc_html($attachment['file_name']) . ' · ' . esc_html($attachment['scan_status'] === 'quarantined' ? __('Quarantined — download blocked', 'helpcenter-communication-suite') : __('Security scan pending — download blocked', 'helpcenter-communication-suite')) . '</p>';
                    }
                }
                echo '</article>';
            }
            echo '</div><form method="post" enctype="multipart/form-data" class="hccs-internal-compose" id="hccs-internal-compose">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<div id="hccs-reply-banner" class="hccs-reply-banner" hidden><span id="hccs-reply-banner-text"></span><button type="button" id="hccs-reply-cancel" class="hccs-link-button">' . esc_html__('Cancel reply', 'helpcenter-communication-suite') . '</button></div>';
            echo '<input type="hidden" name="hccs_internal_action" value="send"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="parent_message_id" id="hccs-parent-message-id" value="0"><textarea name="message_body" rows="4" maxlength="20000" placeholder="' . esc_attr__('Write an internal message…', 'helpcenter-communication-suite') . '"></textarea><label class="hccs-internal-file-label">' . esc_html__('Attach a file (maximum 5 MB)', 'helpcenter-communication-suite') . '<input type="file" name="internal_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button class="hccs-button" type="submit">' . esc_html__('Send message', 'helpcenter-communication-suite') . '</button></form>';
        } else {
            echo '<h2>' . esc_html__('Internal messages', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select a conversation or start a direct message with another HelpCenter agent. Internal messages are visible only to conversation participants.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($conversation_error === '') {
            $config = array(
                'endpoint'=>rest_url('hccs/v1/agent/internal-updates'),
                'actionsUrl'=>rest_url('hccs/v1/agent/internal-actions'),
                'stateUrl'=>rest_url('hccs/v1/agent/internal-state'),
                'searchUrl'=>rest_url('hccs/v1/agent/internal-search'),
                'savedUrl'=>rest_url('hccs/v1/agent/internal-saved'),
                'teamUrl'=>home_url('/workspace/team/'),
                'nonce'=>HCCS_Session_Auth::create_rest_nonce(),
                'conversationId'=>$conversation_id,
                'userId'=>$user_id,
                'lastMessageId'=>isset($last_message_id)?$last_message_id:0,
                'lastNotificationId'=>$notifications ? max(array_map(static function($item){return (int)$item['notification_id'];},$notifications)) : 0,
                'labels'=>array('former'=>__('Former user','helpcenter-communication-suite'),'pending'=>__('Security scan pending — download blocked','helpcenter-communication-suite'),'quarantined'=>__('Quarantined — download blocked','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-internal-live-config">' . wp_json_encode($config) . '</script>';
            $live_script = <<<'HCCSJS'
(function(){const cfgNode=document.getElementById("hccs-internal-live-config");if(!cfgNode)return;let cfg;try{cfg=JSON.parse(cfgNode.textContent)}catch(e){return}const list=document.getElementById("hccs-message-list"),noticeList=document.getElementById("hccs-notification-list"),total=document.getElementById("hccs-unread-total"),enable=document.getElementById("hccs-enable-desktop-notifications");let lastId=Number((list&&list.dataset.lastMessageId)||cfg.lastMessageId||0),lastNotice=Number(cfg.lastNotificationId||0),busy=false;const esc=(v)=>String(v==null?"":v);function appendMessage(m){const article=document.createElement("article");article.className="hccs-message"+(Number(m.sender_user_id)===Number(cfg.userId)?" mine":"");article.id="hccs-message-"+Number(m.message_id);article.dataset.messageId=String(m.message_id);article.dataset.senderId=String(m.sender_user_id);article.dataset.messageBody=String(m.message_body||"");article.dataset.parentMessageId=String(m.parent_message_id||0);article.dataset.replyCount=String(m.reply_count||0);article.dataset.isPinned=m.is_pinned?"1":"0";article.dataset.reactions=JSON.stringify(m.reactions||[]);article.dataset.createdAt=String(m.created_at||"");article.dataset.deleted=m.deleted_at?"1":"0";const meta=document.createElement("small");meta.className="hccs-message-meta";meta.textContent=esc(m.display_name||cfg.labels.former)+" · "+esc(m.created_at);article.appendChild(meta);if(m.parent_message_id){const parent=document.createElement("div");parent.className="hccs-reply-context";parent.textContent="Reply to message #"+Number(m.parent_message_id);article.appendChild(parent)}const body=document.createElement("div");body.className="hccs-message-body";body.textContent=esc(m.message_body);article.appendChild(body);(m.attachments||[]).forEach(a=>{const p=document.createElement("p");p.className="hccs-internal-attachment";if(a.scan_status==="clean"){const link=document.createElement("a");link.textContent=esc(a.file_name);link.href=cfg.endpoint.replace(/agent\/internal-updates.*/,"agent/internal-attachments/"+Number(a.attachment_id))+"?_wpnonce="+encodeURIComponent(cfg.nonce);p.appendChild(link)}else{p.textContent=esc(a.file_name)+" · "+(a.scan_status==="quarantined"?cfg.labels.quarantined:cfg.labels.pending)}article.appendChild(p)});if(list)list.appendChild(article);}function renderNotices(items){if(!noticeList)return;noticeList.replaceChildren();const emptyNotice=document.getElementById("hccs-notification-empty");if(emptyNotice)emptyNotice.remove();items.forEach(n=>{const li=document.createElement("li"),a=document.createElement("a"),strong=document.createElement("strong"),span=document.createElement("span"),small=document.createElement("small");a.href=location.pathname+"?conversation="+Number(n.conversation_id);strong.textContent=esc(n.conversation_label||n.title||"Internal conversation");span.textContent=esc(n.display_name||cfg.labels.former)+": "+esc(n.message_body).slice(0,120);small.textContent=esc(n.created_at);a.append(strong,span,small);li.appendChild(a);noticeList.appendChild(li);const id=Number(n.notification_id);lastNotice=Math.max(lastNotice,id)})}async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("conversation_id",String(cfg.conversationId));url.searchParams.set("after_message_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(response.status===401||response.status===403)return;if(!response.ok)return;const data=await response.json();const wasAtBottom=list?list.scrollHeight-list.scrollTop-list.clientHeight<80:false;(data.messages||[]).forEach(m=>{appendMessage(m);lastId=Math.max(lastId,Number(m.message_id)||0)});if(list)list.dataset.lastMessageId=String(lastId);renderNotices(data.notifications||[]);if(total)total.textContent=String(data.unread_total||0);if(list&&(data.messages||[]).length){const empty=list.querySelector(".hccs-muted");if(empty)empty.remove();if(wasAtBottom)list.scrollTop=list.scrollHeight}}catch(e){}finally{busy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled": "Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,7000)})();
HCCSJS;
            echo '<script>' . $live_script . '</script>';
            $team_interaction_script = <<<'HCCSTEAM'
(function(){
    const node=document.getElementById("hccs-internal-live-config");
    if(!node)return;
    let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}
    const list=document.getElementById("hccs-message-list");
    if(!list||!Number(cfg.conversationId))return;
    const id=name=>document.getElementById(name);
    const status=id("hccs-team-live-status"),toolResults=id("hccs-team-tool-results");
    const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};
    const sessionKey=(()=>{
        try{let value=sessionStorage.getItem("hccs-team-session");if(!value){value=window.crypto&&crypto.randomUUID?crypto.randomUUID():String(Date.now())+"-"+Math.random().toString(36).slice(2);sessionStorage.setItem("hccs-team-session",value)}return value}
        catch(e){return String(Date.now())+"-"+Math.random().toString(36).slice(2)}
    })();
    const setStatus=value=>{if(status)status.textContent=String(value||"")};
    async function post(action,extra){
        const response=await fetch(cfg.actionsUrl,{method:"POST",credentials:"same-origin",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify(Object.assign({action,conversation_id:Number(cfg.conversationId)},extra||{}))});
        const data=await response.json();if(!response.ok)throw new Error(data.message||"Team action failed");return data.result;
    }
    async function get(url){
        const response=await fetch(url,{credentials:"same-origin",headers});
        const data=await response.json();if(!response.ok)throw new Error(data.message||"Team data could not be loaded");return data;
    }
    function parseReactions(article){try{return JSON.parse(article.dataset.reactions||"[]")}catch(e){return []}}
    function renderReactions(article,box){
        box.replaceChildren();
        const rows=parseReactions(article);
        const choices=["👍","❤️","😂","🎉","👀","✅","🙏","😮"];
        choices.forEach(emoji=>{
            const item=rows.find(row=>row.emoji===emoji);
            const button=document.createElement("button");button.type="button";button.className="hccs-team-reaction";
            button.textContent=emoji+(item?" "+Number(item.reaction_count):"");
            button.setAttribute("aria-label","React "+emoji);
            button.setAttribute("aria-pressed",item&&Number(item.reacted_by_me)>0?"true":"false");
            button.addEventListener("click",async()=>{
                try{
                    const next=await post("react",{message_id:Number(article.dataset.messageId),emoji});
                    article.dataset.reactions=JSON.stringify(next||[]);
                    renderReactions(article,box);
                }catch(e){setStatus(e.message)}
            });
            box.appendChild(button);
        });
    }
    function enhanceMessage(article){
        if(article.dataset.teamEnhanced==="1")return;
        const messageId=Number(article.dataset.messageId||0);
        if(!messageId)return;
        article.dataset.teamEnhanced="1";
        const body=article.querySelector(".hccs-message-body")||article.querySelector("div");
        const reactions=document.createElement("div");reactions.className="hccs-message-reactions";
        renderReactions(article,reactions);
        const actions=document.createElement("div");actions.className="hccs-message-actions";
        const addButton=(label,callback,extraClass)=>{
            const button=document.createElement("button");button.type="button";button.className="hccs-link-button"+(extraClass?" "+extraClass:"");button.textContent=label;button.addEventListener("click",callback);actions.appendChild(button);return button;
        };
        addButton("Reply ("+Number(article.dataset.replyCount||0)+")",()=>{
            const parent=id("hccs-parent-message-id"),banner=id("hccs-reply-banner"),label=id("hccs-reply-banner-text"),composer=id("hccs-internal-compose");
            if(parent)parent.value=String(messageId);
            if(label)label.textContent="Replying to "+(article.querySelector(".hccs-message-meta")?.textContent||"message");
            if(banner)banner.hidden=false;
            if(composer)composer.querySelector("textarea")?.focus();
        });
        const pinButton=addButton(article.dataset.isPinned==="1"?"Unpin":"Pin",async()=>{
            try{
                const next=await post("pin",{message_id:messageId,pinned:article.dataset.isPinned!=="1"});
                article.dataset.isPinned=article.dataset.isPinned==="1"?"0":"1";
                pinButton.textContent=article.dataset.isPinned==="1"?"Unpin":"Pin";
                renderPins(next||[]);
            }catch(e){setStatus(e.message)}
        });
        pinButton.classList.add("hccs-message-pin-action");
        if(article.dataset.deleted!=="1"&&Number(article.dataset.senderId)===Number(cfg.userId)){
            addButton("Edit",async()=>{
                const current=article.dataset.messageBody||"";
                const updated=window.prompt("Edit your message:",current);
                if(updated===null||!updated.trim())return;
                try{
                    await post("edit",{message_id:messageId,body:updated.trim()});
                    article.dataset.messageBody=updated.trim();if(body)body.textContent=updated.trim();
                    setStatus("Message updated.");
                }catch(e){setStatus(e.message)}
            });
            addButton("Delete",async()=>{
                if(!window.confirm("Delete this message?"))return;
                try{
                    await post("delete",{message_id:messageId});
                    article.dataset.deleted="1";article.dataset.messageBody="This message was deleted.";
                    if(body)body.textContent=article.dataset.messageBody;
                    article.querySelectorAll(".hccs-internal-attachment").forEach(item=>item.remove());
                    reactions.replaceChildren();actions.replaceChildren();
                    setStatus("Message deleted.");
                }catch(e){setStatus(e.message)}
            });
        }
        article.append(reactions,actions);
    }
    list.querySelectorAll(".hccs-message").forEach(enhanceMessage);
    const observer=new MutationObserver(records=>records.forEach(record=>record.addedNodes.forEach(item=>{
        if(item.nodeType!==1)return;
        if(item.matches&&item.matches(".hccs-message"))enhanceMessage(item);
        if(item.querySelectorAll)item.querySelectorAll(".hccs-message").forEach(enhanceMessage);
    })));
    observer.observe(list,{childList:true});
    const cancelReply=id("hccs-reply-cancel");
    if(cancelReply)cancelReply.addEventListener("click",()=>{
        const parent=id("hccs-parent-message-id"),banner=id("hccs-reply-banner");
        if(parent)parent.value="0";if(banner)banner.hidden=true;
    });
    const composer=id("hccs-internal-compose");
    const typingInput=composer?composer.querySelector("textarea[name='message_body']"):null;
    let typingTimer=0;
    if(typingInput){
        typingInput.addEventListener("input",()=>{
            post("typing",{session_key:sessionKey,typing:true}).catch(()=>{});
            if(typingTimer)window.clearTimeout(typingTimer);
            typingTimer=window.setTimeout(()=>post("typing",{session_key:sessionKey,typing:false}).catch(()=>{}),3500);
        });
        typingInput.addEventListener("blur",()=>post("typing",{session_key:sessionKey,typing:false}).catch(()=>{}));
    }
    async function heartbeat(){
        try{await post("presence",{session_key:sessionKey,status:document.hidden?"away":"online"})}catch(e){}
    }
    heartbeat();window.setInterval(heartbeat,25000);
    document.addEventListener("visibilitychange",heartbeat);
    function renderPins(pins){
        if(!toolResults)return;
        let panel=toolResults.querySelector(".hccs-team-pins");
        if(!panel){panel=document.createElement("div");panel.className="hccs-team-pins";toolResults.appendChild(panel)}
        panel.replaceChildren();
        const pinnedIds=new Set((pins||[]).map(pin=>Number(pin.message_id)));
        list.querySelectorAll(".hccs-message").forEach(article=>{
            const pinned=pinnedIds.has(Number(article.dataset.messageId));article.dataset.isPinned=pinned?"1":"0";
            const button=article.querySelector(".hccs-message-pin-action");if(button)button.textContent=pinned?"Unpin":"Pin";
        });
        if(!pins||!pins.length){panel.textContent="No pinned messages.";return}
        const heading=document.createElement("strong");heading.textContent="Pinned messages";panel.appendChild(heading);
        pins.forEach(pin=>{
            const link=document.createElement("a");link.href="#hccs-message-"+Number(pin.message_id);
            link.className="hccs-team-tool-result";link.textContent=(pin.display_name||"Team member")+": "+String(pin.message_body||"");
            panel.appendChild(link);
        });
    }
    function renderReadReceipts(rows){
        (rows||[]).forEach(row=>{
            const article=id("hccs-message-"+Number(row.message_id));if(!article||Number(article.dataset.senderId)!==Number(cfg.userId))return;
            let receipt=article.querySelector(".hccs-message-read-receipt");
            if(!receipt){receipt=document.createElement("small");receipt.className="hccs-message-read-receipt";article.appendChild(receipt)}
            receipt.textContent="Seen by "+String(row.read_by||"");
        });
    }
    async function refreshState(){
        try{
            const state=await get(cfg.stateUrl+"?conversation_id="+Number(cfg.conversationId));
            const people=(state.presence||[]).filter(item=>Number(item.user_id)!==Number(cfg.userId)).map(item=>item.display_name||"Team member");
            const typing=(state.typing||[]).map(item=>item.display_name||"A team member");
            setStatus((people.length?people.length+" online":"No other members online")+(typing.length?" · "+typing.join(", ")+" typing":""));
            renderPins(state.pins||[]);renderReadReceipts(state.read_receipts||[]);
            const save=id("hccs-team-save-conversation");
            if(save){save.dataset.saved=state.saved?"1":"0";save.textContent=state.saved?"Saved conversation":"Save conversation"}
            if(state.preferences){
                const mode=id("hccs-team-notification-mode"),mute=id("hccs-team-mute"),sound=id("hccs-team-sound"),desktop=id("hccs-team-desktop");
                if(mode)mode.value=state.preferences.notifications_mode||"all";
                if(mute){
                    if(state.preferences.mute_forever)mute.value="forever";
                    else if(state.preferences.mute_until){
                        const remaining=Math.max(0,Math.floor((Date.parse(state.preferences.mute_until+"Z")-Date.now())/1000));
                        mute.value=String([3600,28800,86400,604800].find(value=>value>=remaining)||604800);
                    }else mute.value="0";
                }
                if(sound)sound.checked=!!state.preferences.sound_enabled;
                if(desktop)desktop.checked=!!state.preferences.desktop_enabled;
            }
        }catch(e){setStatus(e.message)}
    }
    const save=id("hccs-team-save-conversation");
    if(save)save.addEventListener("click",async()=>{
        try{const next=save.dataset.saved!=="1";await post("save",{saved:next});save.dataset.saved=next?"1":"0";save.textContent=next?"Saved conversation":"Save conversation";setStatus("Saved conversations updated.")}
        catch(e){setStatus(e.message)}
    });
    const pins=id("hccs-team-show-pins");
    if(pins)pins.addEventListener("click",refreshState);
    const saved=id("hccs-team-show-saved");
    if(saved)saved.addEventListener("click",async()=>{
        try{
            const data=await get(cfg.savedUrl),panel=document.createElement("div");panel.className="hccs-team-saved-list";
            const heading=document.createElement("strong");heading.textContent="My saved conversations";panel.appendChild(heading);
            (data.items||[]).forEach(item=>{
                const link=document.createElement("a");link.className="hccs-team-tool-result";
                link.href=cfg.teamUrl+"?conversation="+Number(item.conversation_id);
                link.textContent=(item.title||"Conversation")+" · "+String(item.last_message||"");
                panel.appendChild(link);
            });
            if(!data.items||!data.items.length){const empty=document.createElement("p");empty.textContent="You have no saved conversations.";panel.appendChild(empty)}
            toolResults.replaceChildren(panel);
        }catch(e){setStatus(e.message)}
    });
    const search=id("hccs-team-search-submit");
    if(search)search.addEventListener("click",async()=>{
        const input=id("hccs-team-search-query"),query=input?input.value.trim():"";
        if(query.length<2){setStatus("Enter at least two characters to search.");return}
        try{
            const data=await get(cfg.searchUrl+"?q="+encodeURIComponent(query)+"&conversation_id="+Number(cfg.conversationId));
            const box=id("hccs-team-search-results");box.replaceChildren();
            (data.items||[]).forEach(item=>{
                const link=document.createElement("a");link.className="hccs-team-tool-result";
                link.href="#hccs-message-"+Number(item.message_id);
                link.textContent=(item.display_name||"Team member")+": "+String(item.message_body||"");
                box.appendChild(link);
            });
            if(!data.items||!data.items.length)box.textContent="No matching messages.";
        }catch(e){setStatus(e.message)}
    });
    const searchInput=id("hccs-team-search-query");
    if(searchInput)searchInput.addEventListener("keydown",event=>{if(event.key==="Enter"){event.preventDefault();search.click()}});
    const savePrefs=id("hccs-team-save-preferences");
    if(savePrefs)savePrefs.addEventListener("click",async()=>{
        try{
            await post("preferences",{
                notifications_mode:id("hccs-team-notification-mode").value,
                mute_for:id("hccs-team-mute").value,
                sound_enabled:id("hccs-team-sound").checked,
                desktop_enabled:id("hccs-team-desktop").checked
            });
            setStatus("Conversation preferences saved.");
        }catch(e){setStatus(e.message)}
    });
    refreshState();window.setInterval(refreshState,12000);
})();
HCCSTEAM;
            echo '<script>' . $team_interaction_script . '</script>';
        }
        $notification_center_script = <<<'HCCSNOTICES'
(function(){const node=document.getElementById("hccs-notification-center-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}const byId=id=>document.getElementById(id),historyList=byId("hccs-notification-history"),count=byId("hccs-history-count"),pageLabel=byId("hccs-history-page"),prev=byId("hccs-history-prev"),next=byId("hccs-history-next"),inApp=byId("hccs-pref-in-app"),desktop=byId("hccs-pref-desktop"),status=byId("hccs-pref-status");let page=1,pages=1,busy=false;const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};function request(url,options){return fetch(url,Object.assign({credentials:"same-origin",headers},options||{}))}function setText(el,value){if(el)el.textContent=value==null?"":String(value)}async function loadPreferences(){try{const r=await request(cfg.preferences);if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app}catch(e){setText(status,"Could not load preferences.")}}async function savePreferences(){const button=byId("hccs-pref-save");button.disabled=true;setText(status,"Saving…");try{const r=await request(cfg.preferences,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({internal_in_app:inApp.checked,desktop:desktop.checked})});if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app;setText(status,"Preferences saved. Refresh the workspace for desktop alert changes to take effect.")}catch(e){setText(status,"Could not save preferences. Please retry.")}finally{button.disabled=false}}function render(items){historyList.replaceChildren();if(!items.length){const li=document.createElement("li");li.className="hccs-muted";li.textContent="No notification history yet.";historyList.appendChild(li);return}items.forEach(item=>{const li=document.createElement("li");li.className="hccs-history-item"+(Number(item.is_read)?" read":" unread");const top=document.createElement("div"),strong=document.createElement("strong"),state=document.createElement("span"),preview=document.createElement("p"),meta=document.createElement("small"),link=document.createElement("a");strong.textContent=item.conversation_label||item.title||"Internal conversation";state.textContent=Number(item.is_read)?"Read":"Unread";state.className="hccs-history-state";top.append(strong,state);preview.textContent=(item.display_name||"Teammate")+": "+String(item.message_body||"").slice(0,180);meta.textContent=item.created_at||"";link.href=location.pathname+"?conversation="+Number(item.conversation_id);link.textContent="Open conversation";li.append(top,preview,meta,link);historyList.appendChild(li)})}async function loadHistory(target){if(busy)return;busy=true;historyList.textContent="Loading…";try{const url=new URL(cfg.history,location.href);url.searchParams.set("page",String(target));url.searchParams.set("per_page","20");const r=await request(url.toString());if(!r.ok)throw new Error();const data=await r.json();page=Number(data.page)||target;pages=Number(data.pages)||1;render(data.items||[]);setText(count,(Number(data.total)||0)+" notifications");setText(pageLabel,"Page "+page+" of "+Math.max(1,pages));prev.disabled=page<=1;next.disabled=page>=pages}catch(e){historyList.textContent="Notification history could not be loaded. Refresh to retry."}finally{busy=false}}async function markAll(){const button=byId("hccs-notification-mark-all");button.disabled=true;try{const r=await request(cfg.read,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!r.ok)throw new Error();await loadHistory(page);const badge=byId("hccs-unread-total");if(badge)badge.textContent="0";const list=byId("hccs-notification-list");if(list)list.textContent="You are all caught up.";setText(status,"All notifications marked as read.")}catch(e){setText(status,"Could not mark notifications as read.")}finally{button.disabled=false}}byId("hccs-pref-save").addEventListener("click",savePreferences);byId("hccs-notification-mark-all").addEventListener("click",markAll);prev.addEventListener("click",()=>loadHistory(page-1));next.addEventListener("click",()=>loadHistory(page+1));loadPreferences();loadHistory(1)})();
HCCSNOTICES;
        echo '<script>' . $notification_center_script . '</script>';
        self::html_end();
    }

    private static function direct_conversation_title(int $conversation_id, int $user_id): string {
        global $wpdb;
        $other = $wpdb->get_var($wpdb->prepare(
            "SELECT u.display_name FROM {$wpdb->prefix}hccs_internal_participants p
             INNER JOIN {$wpdb->users} u ON u.ID=p.user_id
             WHERE p.conversation_id=%d AND p.user_id<>%d AND p.status='active' LIMIT 1",
            $conversation_id, $user_id
        ));
        return $other ? (string)$other : __('Direct message', 'helpcenter-communication-suite');
    }

    private static function render_thread_pagination(array $page_data, string $base_url, array $query_args): void {
        $total = max(0, (int) ($page_data['total'] ?? 0));
        $page = max(1, (int) ($page_data['page'] ?? 1));
        $per_page = max(1, (int) ($page_data['per_page'] ?? 25));
        $total_pages = max(0, (int) ($page_data['total_pages'] ?? 0));
        $first = $total > 0 ? (($page - 1) * $per_page) + 1 : 0;
        $last = min($total, $page * $per_page);
        echo '<nav class="hccs-pagination" aria-label="' . esc_attr__('Conversation pages', 'helpcenter-communication-suite') . '" style="display:flex;gap:8px;align-items:center;justify-content:space-between;flex-wrap:wrap;margin:14px 0">';
        echo '<span class="hccs-muted">' . esc_html(sprintf(__('Showing %1$d–%2$d of %3$d conversations', 'helpcenter-communication-suite'), $first, $last, $total)) . '</span>';
        if ($total_pages > 1) {
            echo '<div style="display:flex;gap:6px;align-items:center">';
            if ($page > 1) {
                $url = add_query_arg(array_merge($query_args, array('page'=>$page-1)), $base_url);
                echo '<a class="hccs-button" href="' . esc_url($url) . '">' . esc_html__('Previous', 'helpcenter-communication-suite') . '</a>';
            }
            $start = max(1, $page - 2);
            $end = min($total_pages, $page + 2);
            for ($number = $start; $number <= $end; $number++) {
                $url = add_query_arg(array_merge($query_args, array('page'=>$number)), $base_url);
                if ($number === $page) {
                    echo '<strong aria-current="page" class="hccs-button">' . esc_html((string) $number) . '</strong>';
                } else {
                    echo '<a class="hccs-button" href="' . esc_url($url) . '">' . esc_html((string) $number) . '</a>';
                }
            }
            if ($page < $total_pages) {
                $url = add_query_arg(array_merge($query_args, array('page'=>$page+1)), $base_url);
                echo '<a class="hccs-button" href="' . esc_url($url) . '">' . esc_html__('Next', 'helpcenter-communication-suite') . '</a>';
            }
            echo '</div>';
        }
        echo '</nav>';
    }

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span>';
        if ($area === 'agent') {
            echo '<span id="hccs-live-presence" class="hccs-live-presence" aria-live="polite"><i></i>' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span><a class="hccs-header-alerts" href="' . esc_url(add_query_arg('tab','internal',home_url('/workspace/'))) . '">' . esc_html__('Internal alerts', 'helpcenter-communication-suite') . ' <b id="hccs-header-unread">0</b></a><button type="button" id="hccs-header-enable-alerts" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
        }
        echo '<form class="hccs-signout" method="post">';
        wp_nonce_field('hccs_' . $area . '_logout', 'hccs_logout_nonce');
        echo '<button type="submit" name="hccs_portal_logout" value="1">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</button></form></header>';
        if ($area === 'agent') {
            $config = array('presenceEndpoint'=>rest_url('hccs/v1/agent/presence-heartbeat'),'updatesEndpoint'=>rest_url('hccs/v1/agent/internal-updates'),'preferencesEndpoint'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>HCCS_Session_Auth::create_rest_nonce());
            echo '<script type="application/json" id="hccs-presence-config">' . wp_json_encode($config) . '</script>';
            $script = <<<'HCCSPRESENCE'
(function(){const node=document.getElementById("hccs-presence-config"),presence=document.getElementById("hccs-live-presence"),count=document.getElementById("hccs-header-unread"),enable=document.getElementById("hccs-header-enable-alerts");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}let beatBusy=false,pollBusy=false,lastNotice=0,initialized=false,desktopAllowed=false;fetch(cfg.preferencesEndpoint,{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}}).then(r=>r.ok?r.json():null).then(p=>{if(p)desktopAllowed=!!p.desktop}).catch(()=>{});async function beat(){if(beatBusy||document.hidden)return;beatBusy=true;try{const r=await fetch(cfg.presenceEndpoint,{method:"POST",credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(!r.ok)throw new Error("heartbeat failed");if(presence){presence.classList.add("online");presence.classList.remove("offline");presence.lastChild.textContent="Online"}}catch(e){if(presence){presence.classList.remove("online");presence.classList.add("offline");presence.lastChild.textContent="Connection unavailable"}}finally{beatBusy=false}}async function pollAlerts(){if(pollBusy)return;pollBusy=true;try{const url=new URL(cfg.updatesEndpoint,location.href);url.searchParams.set("conversation_id","0");url.searchParams.set("after_message_id","0");const r=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(!r.ok)return;const data=await r.json();if(count)count.textContent=String(data.unread_total||0);const notices=data.notifications||[];const newest=notices.reduce((max,n)=>Math.max(max,Number(n.notification_id)||0),0);if(initialized&&desktopAllowed&&window.Notification&&Notification.permission==="granted"){notices.forEach(n=>{const id=Number(n.notification_id)||0;if(id>lastNotice){const who=n.display_name||"A teammate",where=n.conversation_label||n.title||"Internal conversation";try{new Notification(where,{body:who+": "+String(n.message_body||"").slice(0,120),tag:"hccs-internal-"+id})}catch(e){}}})}lastNotice=Math.max(lastNotice,newest);initialized=true}catch(e){}finally{pollBusy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled":"Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}beat();pollAlerts();window.setInterval(beat,30000);window.setInterval(pollAlerts,15000);document.addEventListener("visibilitychange",()=>{if(!document.hidden){beat();pollAlerts()}})})();
HCCSPRESENCE;
            echo '<script>' . $script . '</script>';
        }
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
            .hccs-presence-pill{display:inline-block;padding:4px 8px;border-radius:999px;font-size:12px;font-weight:700;background:#f1f5f9;color:#64748b}.hccs-presence-pill.online{background:#dcfce7;color:#166534}.hccs-presence-pill.offline{background:#f1f5f9;color:#64748b}
            .hccs-top strong{margin-right:auto}.hccs-top a{color:#175cd3;text-decoration:none}.hccs-live-presence{display:inline-flex;align-items:center;gap:7px;font-size:12px;color:#64748b;white-space:nowrap}.hccs-live-presence i{width:8px;height:8px;border-radius:50%;background:#94a3b8;display:inline-block}.hccs-live-presence.online{color:#15803d}.hccs-live-presence.online i{background:#16a34a}.hccs-live-presence.offline{color:#b45309}.hccs-live-presence.offline i{background:#d97706}.hccs-header-alerts{font-size:12px;white-space:nowrap}.hccs-header-alerts b{display:inline-block;min-width:20px;text-align:center;border-radius:999px;background:#dbeafe;color:#1d4ed8;padding:2px 6px}.hccs-top .hccs-link-button{white-space:nowrap}.hccs-workspace{max-width:1180px;margin:48px auto;padding:0 24px}
            .hccs-panel{background:#fff;border:1px solid #e1e8f2;border-radius:14px;padding:24px;margin-top:24px;box-shadow:0 8px 28px #19365a0a}
            .hccs-nav{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:0 0 30px}.hccs-nav a{padding:10px 14px;border-radius:9px;text-decoration:none;color:#40516b;background:#fff;border:1px solid #e1e8f2}.hccs-nav a.active{background:#175cd3;color:#fff;border-color:#175cd3}.hccs-nav span{margin-left:auto;color:#718096;font-size:12px}
            .hccs-presence-panel{margin-top:0}.hccs-presence-panel .hccs-form{grid-template-columns:minmax(200px,1fr) minmax(200px,1fr) auto;align-items:end}.hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-route-form{display:grid;grid-template-columns:minmax(180px,1.4fr) minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;padding:12px 0;border-bottom:1px solid #edf1f6}.hccs-route-form select,.hccs-member-form select,.hccs-capacity-label input{height:42px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;background:#fff;font:inherit;min-width:0}.hccs-capacity-label{display:flex;align-items:center;gap:8px;font-size:13px}.hccs-capacity-label input{width:76px;height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 8px}.hccs-route-form small{display:block;color:#64748b;margin-top:3px}.hccs-member-form{margin-top:18px;padding-top:16px;border-top:1px solid #edf1f6}.hccs-management-heading{display:grid;grid-template-columns:minmax(180px,1fr) minmax(320px,2fr);gap:18px;align-items:center}.hccs-management-heading h3{margin:0}.hccs-team-edit{display:flex;align-items:end;gap:10px;flex-wrap:wrap}.hccs-team-edit label{display:grid;gap:5px;font-size:12px;font-weight:650;min-width:130px;flex:1}.hccs-team-edit input,.hccs-team-edit select{height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 9px;font:inherit;min-width:0}.hccs-member-inline{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.hccs-member-inline label{display:inline-flex;align-items:center;gap:4px;font-size:12px;white-space:nowrap}.hccs-member-inline .hccs-capacity-label{white-space:nowrap}.hccs-member-inline .hccs-button{padding:8px 10px;font-size:12px}@media(max-width:760px){.hccs-management-heading{grid-template-columns:1fr}.hccs-team-edit{display:grid;grid-template-columns:1fr}.hccs-member-inline{min-width:220px}}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer}@media(max-width:760px){.hccs-route-form{grid-template-columns:1fr}.hccs-route-form button{justify-self:start}}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-notification-center{margin-top:18px}.hccs-notification-center-head,.hccs-notification-history-head,.hccs-history-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px}.hccs-notification-center-head h2,.hccs-notification-history-head h3{margin:0}.hccs-notification-preferences{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 0;border-top:1px solid #edf1f6;border-bottom:1px solid #edf1f6;margin:16px 0}.hccs-notification-preferences label{display:flex;align-items:center;gap:7px;font-size:13px;color:#40516b}.hccs-notification-preferences input{accent-color:#175cd3}.hccs-notification-preferences #hccs-pref-status{font-size:12px;color:#64748b}.hccs-notification-history-head{margin:8px 0}.hccs-history-list{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-history-item{padding:13px;border:1px solid #e5ebf3;border-radius:9px}.hccs-history-item>div{display:flex;justify-content:space-between;gap:12px}.hccs-history-item p{margin:7px 0;color:#53647a;overflow-wrap:anywhere}.hccs-history-item small{display:block;color:#7a8798;margin-bottom:5px}.hccs-history-item a{font-size:12px;color:#175cd3;text-decoration:none}.hccs-history-state{font-size:11px;color:#64748b}.hccs-history-item.unread{border-left:3px solid #175cd3}.hccs-history-pagination{justify-content:flex-end;margin-top:14px}.hccs-history-pagination .hccs-button{padding:8px 12px;font-size:12px}.hccs-history-pagination button:disabled{opacity:.45;cursor:not-allowed}.hccs-internal-notifications{margin-top:0;margin-bottom:20px;padding:18px 22px}.hccs-internal-notifications h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}.hccs-unread-total{display:inline-flex;align-items:center;justify-content:center;min-width:23px;height:23px;padding:0 7px;border-radius:20px;background:#eaf2ff;color:#175cd3;font-size:12px}.hccs-internal-notifications ul{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-internal-notifications li a{display:grid;gap:3px;padding:10px 12px;border:1px solid #e6edf6;border-radius:9px;text-decoration:none;color:#26364d}.hccs-internal-notifications li a:hover{background:#f7faff}.hccs-internal-notifications li span,.hccs-internal-notifications li small{color:#64748b;font-size:12px}.hccs-internal-layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:18px;align-items:start}.hccs-internal-row{display:block;padding:12px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-internal-row.active{background:#eef4ff;border-radius:8px;padding-left:10px}.hccs-internal-row strong,.hccs-internal-row span,.hccs-internal-row small{display:block}.hccs-internal-row span{margin:5px 0;color:#65748a;font-size:13px}.hccs-internal-row small{font-size:11px;color:#7a8798}.hccs-unread{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;border-radius:12px;background:#175cd3;color:#fff;font-size:11px;font-style:normal;margin-left:6px}.hccs-internal-form{display:grid;gap:9px;margin:10px 0 20px}.hccs-internal-form input,.hccs-internal-form select,.hccs-internal-compose textarea,.hccs-internal-file-label input{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit}.hccs-internal-file-label{display:grid;gap:6px;color:#65748a;font-size:12px}.hccs-internal-attachment{margin:8px 0 0;padding:8px 10px;border:1px solid #e1e8f2;border-radius:8px;background:#fff;font-size:13px}.hccs-internal-attachment a{color:#175cd3;text-decoration:none}.hccs-attachment-pending{color:#8a4b08}.hccs-internal-detail{min-height:460px}.hccs-team-conversation-tools{display:grid;gap:12px;margin:0 0 16px;padding:14px;border:1px solid #e2e8f0;border-radius:12px}.hccs-team-tools-top,.hccs-team-tools-actions,.hccs-team-search-tools>div,.hccs-team-preference-tools{display:flex;align-items:center;gap:9px;flex-wrap:wrap}.hccs-team-tools-top{justify-content:space-between}.hccs-team-tools-actions button{flex:0 0 auto}.hccs-team-search-tools,.hccs-team-preference-tools{display:flex;gap:10px;align-items:end;flex-wrap:wrap}.hccs-team-search-tools label,.hccs-team-preference-tools label{display:grid;gap:5px;font-size:12px}.hccs-team-search-tools input,.hccs-team-preference-tools select{min-height:36px;max-width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:8px}.hccs-team-preference-tools .hccs-team-toggle{display:flex;align-items:center;gap:5px}.hccs-team-tool-results,.hccs-team-search-tools>div:last-child{display:grid;gap:7px}.hccs-team-tool-result{display:block;padding:8px 10px;border:1px solid #e5eaf1;border-radius:8px;background:#fff;color:inherit;text-decoration:none;font-size:13px;overflow-wrap:anywhere}.hccs-message-body{overflow-wrap:anywhere;white-space:pre-wrap}.hccs-message-reactions,.hccs-message-actions{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:10px}.hccs-team-reaction{border:1px solid #e1e8f0;border-radius:999px;background:#fff;padding:4px 8px;cursor:pointer}.hccs-team-reaction[aria-pressed=true]{background:#eaf2ff;border-color:#90b7f5}.hccs-message-actions .hccs-link-button{color:#475467}.hccs-reply-context{margin:8px 0;padding:7px 10px;border-left:3px solid #8ba6ca;border-radius:4px;background:#f7f9fc;color:#526175;font-size:12px}.hccs-message-read-receipt{display:block;margin-top:7px;color:#667085;font-size:11px}.hccs-reply-banner{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 10px;border:1px solid #d7e5ff;border-radius:8px;background:#f2f7ff;color:#344b6b;font-size:12px}.hccs-group-members{padding:14px;margin:0 0 16px;border:1px solid #e1e8f2;border-radius:10px;background:#fafcff}.hccs-group-members ul{list-style:none;padding:0;margin:8px 0}.hccs-group-members-heading{display:flex;align-items:center;justify-content:space-between;gap:10px}.hccs-role-chip,.hccs-group-role-label{display:inline-flex;align-items:center;border:1px solid #d7e0ec;border-radius:999px;padding:2px 8px;color:#475467;background:#fff;font-size:11px;font-weight:650}.hccs-group-owner-controls{display:grid;gap:12px;margin-top:14px;padding-top:12px;border-top:1px solid #e6ebf2}.hccs-group-owner-controls h4{margin:4px 0}.hccs-group-owner-controls .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-inline-form,.hccs-group-leave-form{margin:0}.hccs-group-leave-form{margin-top:12px;padding-top:10px;border-top:1px solid #e6ebf2}.hccs-group-members li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf1f6}.hccs-group-members li:last-child{border-bottom:0}.hccs-group-members .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-members label{display:grid;gap:6px;font-size:13px}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer;font:inherit;font-size:13px}.hccs-internal-compose{display:grid;gap:10px}.hccs-internal-compose button{justify-self:end}.hccs-message.mine{background:#f0f6ff;border-color:#d7e5ff}@media(max-width:760px){.hccs-internal-layout{grid-template-columns:1fr}.hccs-group-owner-controls .hccs-internal-form,.hccs-group-members .hccs-internal-form{grid-template-columns:1fr}.hccs-team-search-tools>div,.hccs-team-preference-tools{display:grid;grid-template-columns:1fr}.hccs-group-owner-controls .hccs-button,.hccs-group-members .hccs-button,.hccs-team-tools-actions button{width:100%}.hccs-group-members li{align-items:flex-start}.hccs-team-conversation-tools{padding:10px}.hccs-team-tools-actions{display:grid;grid-template-columns:1fr 1fr}.hccs-team-tools-actions button:last-child{grid-column:1/-1}}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message.hccs-internal-note{background:#fff8e8;border-color:#edcf83}.hccs-message.hccs-internal-note small{display:block;color:#8a5a05;font-weight:750;letter-spacing:.02em}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-attachments{margin-top:12px;padding-top:10px;border-top:1px solid #edf1f6}.hccs-attachments ul{margin:7px 0 0;padding-left:20px}.hccs-attachments li{margin:5px 0}.hccs-attachments a{color:#175cd3;text-decoration:none}.hccs-attachments small{color:#7a8798}.hccs-attachment-file{list-style:none;margin:10px 0!important;padding:10px;border:1px solid #e4eaf2;border-radius:9px;background:#fbfcfe}.hccs-attachment-file-meta{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}.hccs-attachment-file-meta>strong{overflow-wrap:anywhere}.hccs-attachment-file-meta small{display:block;color:#758398;font-size:11px}.hccs-attachment-actions{display:inline-flex;gap:12px;flex-wrap:wrap;font-size:12px}.hccs-attachment-image-link{display:inline-block;margin-top:10px;max-width:100%}.hccs-attachment-image-preview{display:block;max-width:min(320px,100%);max-height:220px;object-fit:contain;border:1px solid #e1e8f0;border-radius:8px;background:#fff}.hccs-attachment-blocked{color:#81500a}.hccs-attachment-blocked small{color:#8a5b17}.hccs-internal-note-form{display:grid;gap:10px;margin:16px 0;padding:14px;border:1px solid #edcf83;border-radius:10px;background:#fffaf0}.hccs-internal-note-form label{display:grid;gap:7px;font-size:13px;font-weight:700;color:#80530a}.hccs-internal-note-form textarea{width:100%;min-height:78px;padding:10px;border:1px solid #e5c777;border-radius:8px;font:inherit;resize:vertical;background:#fff}.hccs-internal-note-form button{justify-self:start}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-presence-panel .hccs-form{grid-template-columns:1fr}.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}



            /* Agent inbox and conversation layout refinements. */
            .hccs-agent-layout>.hccs-panel{min-width:0}
            .hccs-agent-layout .hccs-thread-row{min-width:0;overflow-wrap:anywhere}
            .hccs-agent-layout .hccs-thread-row.is-selected{background:#eef4ff;border-left:3px solid #175cd3;padding-left:10px}
            .hccs-thread-detail{min-width:0;overflow-wrap:anywhere}
            .hccs-message-list,.hccs-message{min-width:0}
            .hccs-message{overflow-wrap:anywhere}
            .hccs-message-list img,.hccs-message-list iframe{max-width:100%}
            @media(max-width:760px){
                .hccs-agent-layout.has-selected-thread .hccs-inbox-list{display:none}
                .hccs-agent-layout.has-selected-thread .hccs-thread-detail{display:block}
                .hccs-thread-detail{padding:18px}
                .hccs-thread-detail .hccs-back{display:inline-flex;align-items:center;min-height:44px;padding:9px 12px;margin:0 0 14px;border:1px solid #d8e2ef;border-radius:9px;background:#f8faff}
                .hccs-thread-row{padding:15px 10px}
                .hccs-nav a{min-height:42px;display:inline-flex;align-items:center;justify-content:center}
                .hccs-reply-form button,.hccs-internal-note-form button{min-height:46px}
            }
            @media(max-width:480px){
                .hccs-workspace{padding:0 12px}
                .hccs-panel{padding:17px}
                .hccs-thread-detail{padding:16px}
                .hccs-message{padding:11px}
                .hccs-attachment-file-meta{align-items:flex-start;flex-direction:column}
                .hccs-attachment-actions{gap:16px}
            }


            @media(max-width:760px){
                .hccs-workspace.hccs-agent-thread-open .hccs-presence-panel,
                .hccs-workspace.hccs-agent-thread-open #hccs-email-notifications{display:none}
            }
            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}

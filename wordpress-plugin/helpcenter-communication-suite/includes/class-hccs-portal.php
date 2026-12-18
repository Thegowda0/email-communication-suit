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
        $is_admin = $area === 'admin';
        $title = $is_admin ? __('Communication Suite administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        self::html_start($title);
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html(wp_get_current_user()->display_name) . '</span><a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
        echo '<main class="hccs-workspace"><h1>' . esc_html($title) . '</h1>';
        if ($is_admin) {
            echo '<p>' . esc_html__('This is the isolated management entry point. Inbox configuration, teams, routing, sender verification and service settings will be surfaced here as their dedicated screens are completed.', 'helpcenter-communication-suite') . '</p>';
            echo '<section class="hccs-panel"><h2>' . esc_html__('Administration workspace', 'helpcenter-communication-suite') . '</h2><p>' . esc_html__('Administrative controls are not exposed in the main WordPress dashboard.', 'helpcenter-communication-suite') . '</p></section>';
        } else {
            echo '<p>' . esc_html__('Your agent account is restricted to the agent workspace. Site administration and suite settings are not available to agents.', 'helpcenter-communication-suite') . '</p>';
            echo '<section class="hccs-panel"><h2>' . esc_html__('My email inbox', 'helpcenter-communication-suite') . '</h2><p>' . esc_html__('The assigned-thread inbox and reply interface will be connected in the agent workspace milestone.', 'helpcenter-communication-suite') . '</p></section>';
        }
        echo '</main>';
        self::html_end();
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
            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}

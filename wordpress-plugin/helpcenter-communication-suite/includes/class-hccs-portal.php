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
        // Canonical standalone workspace URLs. The older /communication URLs
        // remain supported as backwards-compatible aliases.
        add_rewrite_rule('^control/login/?

    /**
     * Persist newly registered standalone routes once after a plugin update.
     * This avoids requiring an administrator to visit WordPress Permalinks.
     */
    public static function maybe_flush_routes(): void {
        $route_version = 'workspace-control-aliases-v1';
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
                wp_safe_redirect(home_url('/communication/agent/'));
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
            if (HCCS_Authorization::can_manage_suite($user)) return home_url('/communication/admin/');
            if (HCCS_Authorization::can_access_agent_workspace($user)) return home_url('/communication/agent/');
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
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $login = home_url('/communication/' . $area . '/login/');
        if (!is_user_logged_in()) {
            wp_safe_redirect($login);
            exit;
        }
        if (!$authorized) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area);
        exit;
    }

    private static function login_page(string $area): void {
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && $authorized) {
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
            } elseif (!($area === 'admin' ? HCCS_Authorization::can_manage_suite($user) : HCCS_Authorization::can_access_agent_workspace($user))) {
                wp_logout();
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                wp_safe_redirect(home_url('/communication/' . $area . '/'));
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
        if (!in_array($view, array('overview', 'inboxes', 'teams'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!HCCS_Authorization::can_manage_suite()) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $action = sanitize_key(wp_unslash($_POST['hccs_portal_action']));
            if ($action === 'create_inbox') {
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
                    $result = HCCS_Teams::save_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0), !empty($_POST['is_manager']), !empty($_POST['is_eligible']));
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
                } elseif ($action === 'create_pool') {
                    $result = HCCS_Teams::create_pool(array('pool_name' => wp_unslash($_POST['pool_name'] ?? ''), 'pool_key' => wp_unslash($_POST['pool_key'] ?? '')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The named agent pool has been created.', 'helpcenter-communication-suite');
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/admin/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'teams' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'teams', home_url('/communication/admin/'))) . '">' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</a></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } elseif ($view === 'teams') {
            self::admin_teams_screen();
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

    private static function admin_teams_screen(): void {
        $teams = HCCS_Teams::all();
        $pools = HCCS_Teams::all_pools();
        $agents = HCCS_Teams::eligible_agents();
        $presence_by_user = array();
        foreach (HCCS_Teams::agent_presence() as $presence_row) $presence_by_user[(int)$presence_row['user_id']] = $presence_row;
        $inboxes = HCCS_Inboxes::all();
        $routes = array();
        foreach (HCCS_Teams::routes() as $route) $routes[(int) $route['inbox_id']] = $route;

        echo '<h1>' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Build email-handling teams from existing HelpCenter support-agent accounts. These memberships and inbox routes affect Communication Suite email only; HCK ticket assignments and roles are not changed.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Create an email team', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" placeholder="Customer Support" required></label><button class="hccs-button" type="submit">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox routing', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Choose which email team receives each inbox, use a shared agent pool, or keep assignment manual. Saving a route changes only future routing configuration; it does not move existing threads.', 'helpcenter-communication-suite') . '</p>';
        if (!$inboxes) echo '<p class="hccs-muted">' . esc_html__('Register an inbox before configuring its route.', 'helpcenter-communication-suite') . '</p>';
        foreach ($inboxes as $inbox) {
            $iid = (int) $inbox['inbox_id'];
            $route = $routes[$iid] ?? array('route_mode' => $inbox['routing_mode'], 'team_id' => 0, 'pool_key' => '');
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_inbox_route"><input type="hidden" name="inbox_id" value="' . esc_attr((string) $iid) . '"><strong>' . esc_html($inbox['email_address']) . '</strong><select name="route_mode"><option value="team" ' . selected($route['route_mode'], 'team', false) . '>' . esc_html__('Specific team', 'helpcenter-communication-suite') . '</option><option value="pool" ' . selected($route['route_mode'], 'pool', false) . '>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool" ' . selected($route['route_mode'], 'shared_pool', false) . '>' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual" ' . selected($route['route_mode'], 'manual', false) . '>' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select><select name="team_id"><option value="0">' . esc_html__('Select team', 'helpcenter-communication-suite') . '</option>';
            foreach ($teams as $team) echo '<option value="' . esc_attr((string) $team['team_id']) . '" ' . selected((int) ($route['team_id'] ?? 0), (int) $team['team_id'], false) . '>' . esc_html($team['team_name']) . '</option>';
            echo '</select><select name="pool_key"><option value="">' . esc_html__('Select named pool', 'helpcenter-communication-suite') . '</option>';
            foreach ($pools as $pool) echo '<option value="' . esc_attr($pool['pool_key']) . '" ' . selected((string) ($route['pool_key'] ?? ''), (string) $pool['pool_key'], false) . '>' . esc_html($pool['pool_name']) . '</option>';
            echo '</select><button class="hccs-button" type="submit">' . esc_html__('Save route', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create a named agent pool', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_pool"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required placeholder="General Support"></label><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '<input name="pool_key" type="text" maxlength="90" placeholder="general-support"></label><button class="hccs-button" type="submit">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<h2>' . esc_html__('Named agent pools', 'helpcenter-communication-suite') . '</h2>';
        if (!$pools) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No named pools have been created.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($pools as $pool) {
            echo '<section class="hccs-panel"><h3>' . esc_html($pool['pool_name']) . '</h3><p class="hccs-muted">' . esc_html($pool['pool_key']) . ' · ' . sprintf(esc_html__('%d members', 'helpcenter-communication-suite'), (int) $pool['member_count']) . '</p>';
            if (!empty($pool['members'])) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
                foreach ($pool['members'] as $member) {
                    echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="remove_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><label class="hccs-checks"><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Add / update pool member', 'helpcenter-communication-suite') . '</button></form></section>';
        }

        echo '<section class="hccs-panel"><h2>' . esc_html__('Agent email availability & capacity', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Only agents marked Available can receive automatic email assignments. Away and Unavailable agents are excluded. Capacity counts open and pending email threads across all inboxes; HCK ticket workload is not included.', 'helpcenter-communication-suite') . '</p>';
        foreach (HCCS_Teams::agent_presence() as $agent_presence) {
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_agent_presence"><input type="hidden" name="user_id" value="' . esc_attr((string) $agent_presence['user_id']) . '"><div><strong>' . esc_html($agent_presence['display_name']) . '</strong><small>' . esc_html($agent_presence['user_email']) . '</small></div><select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select><label class="hccs-capacity-label">' . esc_html__('Max open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<h2>' . esc_html__('Email teams', 'helpcenter-communication-suite') . '</h2>';
        if (!$teams) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No email teams have been created yet.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($teams as $team) {
            echo '<section class="hccs-panel"><h3>' . esc_html($team['team_name']) . '</h3><p class="hccs-muted">' . sprintf(esc_html__('%1$d agents · %2$d team managers', 'helpcenter-communication-suite'), (int) $team['member_count'], (int) $team['manager_count']) . '</p>';
            echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Workspace presence', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Team role', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
            foreach ($team['members'] as $member) {
                        $agent_presence = $presence_by_user[(int)$member['user_id']] ?? array('online'=>false,'availability_status'=>'unavailable','last_seen_at'=>null);
                $workspace_state = !empty($agent_presence['online']) ? __('Online', 'helpcenter-communication-suite') : __('Offline', 'helpcenter-communication-suite');
                $availability_label = ucfirst((string)$agent_presence['availability_status']);
                echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><span class="hccs-presence-pill ' . (!empty($agent_presence['online']) ? 'online' : 'offline') . '">' . esc_html($workspace_state) . '</span>' . (!empty($agent_presence['last_seen_at']) ? '<small> · ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $agent_presence['last_seen_at'], true)) . '</small>' : '') . '</td><td>' . esc_html($availability_label) . '</td><td>' . (!empty($member['is_manager']) ? esc_html__('Manager', 'helpcenter-communication-suite') : esc_html__('Agent', 'helpcenter-communication-suite')) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="remove_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
            }
            if (!$team['members']) echo '<tr><td colspan="7">' . esc_html__('No agents have been added to this team.', 'helpcenter-communication-suite') . '</td></tr>';
            echo '</tbody></table></div>';
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="is_manager" value="1"> ' . esc_html__('Team manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add / update agent', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        if (!$agents) echo '<p class="hccs-muted">' . esc_html__('No existing HelpCenter support-agent accounts were found. Create or authorize agents in HelpCenter first; this plugin will not create WordPress users or roles.', 'helpcenter-communication-suite') . '</p>';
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

    private static function agent_workspace(): void {
        $user_id = get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if (!in_array($tab, array('assigned', 'closed', 'internal'), true)) $tab = 'assigned';
        if ($tab === 'internal') {
            self::internal_chat_workspace($user_id);
            return;
        }
        $thread_id = absint($_GET['thread'] ?? 0);
        $presence_notice = '';
        $presence_error = '';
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
                    wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'presence' => 'saved'), home_url('/communication/agent/')));
                    exit;
                }
            }
        }
        $agent_presence = HCCS_Teams::get_agent_presence($user_id);
        $rows = HCCS_Threads::for_agent($user_id, $tab);
        $thread = null;
        $thread_messages = array();
        $thread_error = '';

        if ($thread_id) {
            $detail = HCCS_Threads::get_for_agent($thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = $detail['thread'];
                $thread_messages = $detail['messages'];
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
                    } else {
                        wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'reply' => 'queued'), home_url('/communication/agent/')));
                        exit;
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab', 'internal', home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if (isset($_GET['presence']) && sanitize_key(wp_unslash($_GET['presence'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('Your email availability has been updated.', 'helpcenter-communication-suite') . '</div>';
        if ($presence_error !== '') echo '<div class="hccs-notice error">' . esc_html($presence_error) . '</div>';
        echo '<section class="hccs-panel hccs-presence-panel"><form method="post" class="hccs-form"><input type="hidden" name="hccs_agent_presence" value="1">';
        wp_nonce_field('hccs_agent_presence_' . $user_id, 'hccs_presence_nonce');
        echo '<label>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '<select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available for email', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Maximum open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('This setting controls new Communication Suite email assignments only. It does not change your HCK ticket availability or existing assignments.', 'helpcenter-communication-suite') . '</p></section>';
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'queued') echo '<div class="hccs-notice">' . esc_html__('Your reply was saved in the WordPress delivery queue.', 'helpcenter-communication-suite') . '</div>';
        echo '<div class="hccs-agent-layout"><section class="hccs-panel"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        if (!$rows) echo '<p class="hccs-muted">' . esc_html__('No conversations are currently listed in this view.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['thread_id']);
            $url = add_query_arg(array('tab' => $tab, 'thread' => $id), home_url('/communication/agent/'));
            $customer = $row['customer_name'] ?: $row['customer_email'];
            echo '<a class="hccs-thread-row" href="' . esc_url($url) . '"><strong>' . esc_html($customer) . '</strong><span>' . esc_html($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html($row['priority']) . ' · ' . esc_html($row['status']) . '</small></a>';
        }
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($tab === 'closed' ? add_query_arg('tab', 'closed', home_url('/communication/agent/')) : home_url('/communication/agent/')) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html($thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</h2><p class="hccs-muted">' . esc_html($thread['customer_name'] ?: $thread['customer_email']) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html($thread['inbox_email']) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                echo '<article class="hccs-message"><small>' . esc_html($message['sender_email']) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div>';
                if (!empty($message['attachments'])) {
                    echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                    foreach ($message['attachments'] as $attachment) {
                        $attachment_id = absint($attachment['attachment_id']);
                        if ($attachment['scan_status'] === 'clean') {
                            $download_url = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/attachments/' . $attachment_id));
                            echo '<li><a href="' . esc_url($download_url) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int) $attachment['file_size'])) . '</small></li>';
                        } elseif ($attachment['scan_status'] === 'quarantined') {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Quarantined — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        } else {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Security scan pending — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        }
                    }
                    echo '</ul></div>';
                }
                echo '</article>';
            }
            echo '</div>';
            if ($tab !== 'closed' && !empty($thread['sending_enabled']) && $thread['reply_policy'] === 'allowed') {
                echo '<form class="hccs-reply-form" method="post" enctype="multipart/form-data">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea name="reply_text" rows="5" maxlength="200000"></textarea></label><label>' . esc_html__('Attach a file (PDF, image, TXT, CSV, DOC/DOCX, XLS/XLSX; max 10 MB)', 'helpcenter-communication-suite') . '<input type="file" name="reply_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button type="submit" name="hccs_agent_reply" value="1">' . esc_html__('Queue reply', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('Replies and attachments are stored in WordPress. Attachments are sent only after a trusted scanner marks them clean and SMTP2GO is configured.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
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
                    $result = HCCS_Internal_Messaging::send($conversation_id, $user_id, (string) wp_unslash($_POST['message_body'] ?? ''), isset($_FILES['internal_attachment']) ? $_FILES['internal_attachment'] : array());
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'sent'=>'1'), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'direct') {
                    $result = HCCS_Internal_Messaging::create_direct($user_id, absint($_POST['other_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group') {
                    $ids = array_map('absint', (array) ($_POST['participant_ids'] ?? array()));
                    $result = HCCS_Internal_Messaging::create_group($user_id, sanitize_text_field(wp_unslash($_POST['group_title'] ?? '')), $ids);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group_add') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::add_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
                } elseif ($action === 'group_remove') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::remove_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab','closed',home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a class="active" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if ($error !== '') echo '<div class="hccs-notice error">' . esc_html($error) . '</div>';
        if (isset($_GET['sent'])) echo '<div class="hccs-notice">' . esc_html__('Internal message sent.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['members_updated'])) echo '<div class="hccs-notice">' . esc_html__('Group membership updated.', 'helpcenter-communication-suite') . '</div>';
        echo '<section id="hccs-internal-notifications" class="hccs-panel hccs-internal-notifications"><h2>' . esc_html__('Unread internal notifications', 'helpcenter-communication-suite') . ' <span id="hccs-unread-total" class="hccs-unread-total">' . esc_html((string)count($notifications)) . '</span> <button type="button" id="hccs-enable-desktop-notifications" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button></h2>';
        if (!$notifications) echo '<p class="hccs-muted" id="hccs-notification-empty">' . esc_html__('You are all caught up.', 'helpcenter-communication-suite') . '</p>';
        echo '<ul id="hccs-notification-list">';
        foreach ($notifications as $notification) {
            $target_id = (int)$notification['conversation_id'];
            $label = $notification['conversation_type'] === 'group' ? $notification['title'] : self::direct_conversation_title($target_id, $user_id);
            $target_url = add_query_arg(array('tab'=>'internal','conversation'=>$target_id), home_url('/communication/agent/'));
            $preview = wp_trim_words((string)$notification['message_body'], 14);
            echo '<li><a href="' . esc_url($target_url) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($notification['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html($preview) . '</span><small>' . esc_html($notification['created_at']) . '</small></a></li>';
        }
        echo '</ul>';
        echo '</section>';
        $notification_api = array('history'=>rest_url('hccs/v1/agent/notification-history'),'read'=>rest_url('hccs/v1/agent/notification-read'),'preferences'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
        echo '<section class="hccs-panel hccs-notification-center" id="hccs-notification-center"><div class="hccs-notification-center-head"><div><h2>' . esc_html__('Notification settings & history', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Manage your internal alerts and review previous notifications.', 'helpcenter-communication-suite') . '</p></div><button type="button" class="hccs-button" id="hccs-notification-mark-all">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></div><div class="hccs-notification-preferences"><label><input type="checkbox" id="hccs-pref-in-app" checked> ' . esc_html__('Show in-app internal notifications', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" id="hccs-pref-desktop" checked> ' . esc_html__('Allow desktop notifications', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-pref-save">' . esc_html__('Save preferences', 'helpcenter-communication-suite') . '</button><span id="hccs-pref-status" role="status" aria-live="polite"></span></div><div class="hccs-notification-history-head"><h3>' . esc_html__('Notification history', 'helpcenter-communication-suite') . '</h3><span id="hccs-history-count" class="hccs-muted"></span></div><ol id="hccs-notification-history" class="hccs-history-list"><li class="hccs-muted">' . esc_html__('Loading notification history…', 'helpcenter-communication-suite') . '</li></ol><div class="hccs-history-pagination"><button type="button" class="hccs-button" id="hccs-history-prev" disabled>' . esc_html__('Previous', 'helpcenter-communication-suite') . '</button><span id="hccs-history-page" class="hccs-muted">1</span><button type="button" class="hccs-button" id="hccs-history-next" disabled>' . esc_html__('Next', 'helpcenter-communication-suite') . '</button></div></section>';
        echo '<script type="application/json" id="hccs-notification-center-config">' . wp_json_encode($notification_api) . '</script>';
        echo '<div class="hccs-internal-layout"><aside class="hccs-panel"><h2>' . esc_html__('Team conversations', 'helpcenter-communication-suite') . '</h2>';
        if (!$conversations) echo '<p class="hccs-muted">' . esc_html__('No internal conversations yet. Start a direct message below.', 'helpcenter-communication-suite') . '</p>';
        foreach ($conversations as $conversation) {
            $id = (int) $conversation['conversation_id'];
            $label = $conversation['conversation_type'] === 'group' ? $conversation['title'] : self::direct_conversation_title($id, $user_id);
            $url = add_query_arg(array('tab'=>'internal','conversation'=>$id), home_url('/communication/agent/'));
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
                echo '<section class="hccs-group-members"><strong>' . esc_html__('Group members', 'helpcenter-communication-suite') . '</strong><ul>';
                foreach ($members as $member) {
                    echo '<li><span>' . esc_html($member['display_name'] ?: $member['user_email']) . ($member['role'] === 'owner' ? ' · ' . esc_html__('Creator', 'helpcenter-communication-suite') : '') . '</span>';
                    if (HCCS_Authorization::can_manage_suite() && $member['role'] !== 'owner') {
                        echo '<form method="post">';
                        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                        echo '<input type="hidden" name="hccs_internal_action" value="group_remove"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="member_user_id" value="' . esc_attr((string)$member['user_id']) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</li>';
                }
                echo '</ul>';
                if (HCCS_Authorization::can_manage_suite()) {
                    $member_ids = array_map(static function($member) { return (int)$member['user_id']; }, $members);
                    echo '<form method="post" class="hccs-internal-form"><input type="hidden" name="hccs_internal_action" value="group_add"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<label>' . esc_html__('Add an agent', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
                    foreach ($agents as $agent) {
                        if (in_array((int)$agent->ID, $member_ids, true)) continue;
                        echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Add to group', 'helpcenter-communication-suite') . '</button></form>';
                }
                echo '</section>';
            }
            $last_message_id = $messages ? (int) end($messages)['message_id'] : 0;
            echo '<div class="hccs-message-list" id="hccs-message-list" data-last-message-id="' . esc_attr((string)$last_message_id) . '">';
            if (!$messages) echo '<p class="hccs-muted">' . esc_html__('No messages yet. Send the first message.', 'helpcenter-communication-suite') . '</p>';
            foreach ($messages as $message) {
                $mine = (int)$message['sender_user_id'] === $user_id;
                echo '<article class="hccs-message ' . ($mine ? 'mine' : '') . '"><small>' . esc_html($message['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['message_body'])) . '</div>';
                foreach (($message['attachments'] ?? array()) as $attachment) {
                    if ($attachment['scan_status'] === 'clean') {
                        $download = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/internal-attachments/' . (int)$attachment['attachment_id']));
                        echo '<p class="hccs-internal-attachment"><a href="' . esc_url($download) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int)$attachment['file_size'])) . '</small></p>';
                    } else {
                        echo '<p class="hccs-internal-attachment hccs-attachment-pending">' . esc_html($attachment['file_name']) . ' · ' . esc_html($attachment['scan_status'] === 'quarantined' ? __('Quarantined — download blocked', 'helpcenter-communication-suite') : __('Security scan pending — download blocked', 'helpcenter-communication-suite')) . '</p>';
                    }
                }
                echo '</article>';
            }
            echo '</div><form method="post" enctype="multipart/form-data" class="hccs-internal-compose">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<input type="hidden" name="hccs_internal_action" value="send"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><textarea name="message_body" rows="4" maxlength="20000" placeholder="' . esc_attr__('Write an internal message…', 'helpcenter-communication-suite') . '"></textarea><label class="hccs-internal-file-label">' . esc_html__('Attach a file (maximum 5 MB)', 'helpcenter-communication-suite') . '<input type="file" name="internal_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button class="hccs-button" type="submit">' . esc_html__('Send message', 'helpcenter-communication-suite') . '</button></form>';
        } else {
            echo '<h2>' . esc_html__('Internal messages', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select a conversation or start a direct message with another HelpCenter agent. Internal messages are visible only to conversation participants.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($conversation_error === '') {
            $config = array(
                'endpoint'=>rest_url('hccs/v1/agent/internal-updates'),
                'nonce'=>wp_create_nonce('wp_rest'),
                'conversationId'=>$conversation_id,
                'userId'=>$user_id,
                'lastMessageId'=>isset($last_message_id)?$last_message_id:0,
                'lastNotificationId'=>$notifications ? max(array_map(static function($item){return (int)$item['notification_id'];},$notifications)) : 0,
                'labels'=>array('former'=>__('Former user','helpcenter-communication-suite'),'pending'=>__('Security scan pending — download blocked','helpcenter-communication-suite'),'quarantined'=>__('Quarantined — download blocked','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-internal-live-config">' . wp_json_encode($config) . '</script>';
            $live_script = <<<'HCCSJS'
(function(){const cfgNode=document.getElementById("hccs-internal-live-config");if(!cfgNode)return;let cfg;try{cfg=JSON.parse(cfgNode.textContent)}catch(e){return}const list=document.getElementById("hccs-message-list"),noticeList=document.getElementById("hccs-notification-list"),total=document.getElementById("hccs-unread-total"),enable=document.getElementById("hccs-enable-desktop-notifications");let lastId=Number((list&&list.dataset.lastMessageId)||cfg.lastMessageId||0),lastNotice=Number(cfg.lastNotificationId||0),busy=false;const esc=(v)=>String(v==null?"":v);function appendMessage(m){const article=document.createElement("article");article.className="hccs-message"+(Number(m.sender_user_id)===Number(cfg.userId)?" mine":"");const meta=document.createElement("small");meta.textContent=esc(m.display_name||cfg.labels.former)+" · "+esc(m.created_at);article.appendChild(meta);const body=document.createElement("div");body.textContent=esc(m.message_body);article.appendChild(body);(m.attachments||[]).forEach(a=>{const p=document.createElement("p");p.className="hccs-internal-attachment";if(a.scan_status==="clean"){const link=document.createElement("a");link.textContent=esc(a.file_name);link.href=cfg.endpoint.replace(/agent\/internal-updates.*/,"agent/internal-attachments/"+Number(a.attachment_id))+"?_wpnonce="+encodeURIComponent(cfg.nonce);p.appendChild(link)}else{p.textContent=esc(a.file_name)+" · "+(a.scan_status==="quarantined"?cfg.labels.quarantined:cfg.labels.pending)}article.appendChild(p)});if(list)list.appendChild(article);}function renderNotices(items){if(!noticeList)return;noticeList.replaceChildren();const emptyNotice=document.getElementById("hccs-notification-empty");if(emptyNotice)emptyNotice.remove();items.forEach(n=>{const li=document.createElement("li"),a=document.createElement("a"),strong=document.createElement("strong"),span=document.createElement("span"),small=document.createElement("small");a.href=location.pathname+"?tab=internal&conversation="+Number(n.conversation_id);strong.textContent=esc(n.conversation_label||n.title||"Internal conversation");span.textContent=esc(n.display_name||cfg.labels.former)+": "+esc(n.message_body).slice(0,120);small.textContent=esc(n.created_at);a.append(strong,span,small);li.appendChild(a);noticeList.appendChild(li);const id=Number(n.notification_id);lastNotice=Math.max(lastNotice,id)})}async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("conversation_id",String(cfg.conversationId));url.searchParams.set("after_message_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(response.status===401||response.status===403)return;if(!response.ok)return;const data=await response.json();const wasAtBottom=list?list.scrollHeight-list.scrollTop-list.clientHeight<80:false;(data.messages||[]).forEach(m=>{appendMessage(m);lastId=Math.max(lastId,Number(m.message_id)||0)});if(list)list.dataset.lastMessageId=String(lastId);renderNotices(data.notifications||[]);if(total)total.textContent=String(data.unread_total||0);if(list&&(data.messages||[]).length){const empty=list.querySelector(".hccs-muted");if(empty)empty.remove();if(wasAtBottom)list.scrollTop=list.scrollHeight}}catch(e){}finally{busy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled": "Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,7000)})();
HCCSJS;
            echo '<script>' . $live_script . '</script>';
        }
        $notification_center_script = <<<'HCCSNOTICES'
(function(){const node=document.getElementById("hccs-notification-center-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}const byId=id=>document.getElementById(id),historyList=byId("hccs-notification-history"),count=byId("hccs-history-count"),pageLabel=byId("hccs-history-page"),prev=byId("hccs-history-prev"),next=byId("hccs-history-next"),inApp=byId("hccs-pref-in-app"),desktop=byId("hccs-pref-desktop"),status=byId("hccs-pref-status");let page=1,pages=1,busy=false;const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};function request(url,options){return fetch(url,Object.assign({credentials:"same-origin",headers},options||{}))}function setText(el,value){if(el)el.textContent=value==null?"":String(value)}async function loadPreferences(){try{const r=await request(cfg.preferences);if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app}catch(e){setText(status,"Could not load preferences.")}}async function savePreferences(){const button=byId("hccs-pref-save");button.disabled=true;setText(status,"Saving…");try{const r=await request(cfg.preferences,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({internal_in_app:inApp.checked,desktop:desktop.checked})});if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app;setText(status,"Preferences saved. Refresh the workspace for desktop alert changes to take effect.")}catch(e){setText(status,"Could not save preferences. Please retry.")}finally{button.disabled=false}}function render(items){historyList.replaceChildren();if(!items.length){const li=document.createElement("li");li.className="hccs-muted";li.textContent="No notification history yet.";historyList.appendChild(li);return}items.forEach(item=>{const li=document.createElement("li");li.className="hccs-history-item"+(Number(item.is_read)?" read":" unread");const top=document.createElement("div"),strong=document.createElement("strong"),state=document.createElement("span"),preview=document.createElement("p"),meta=document.createElement("small"),link=document.createElement("a");strong.textContent=item.conversation_label||item.title||"Internal conversation";state.textContent=Number(item.is_read)?"Read":"Unread";state.className="hccs-history-state";top.append(strong,state);preview.textContent=(item.display_name||"Teammate")+": "+String(item.message_body||"").slice(0,180);meta.textContent=item.created_at||"";link.href=location.pathname+"?tab=internal&conversation="+Number(item.conversation_id);link.textContent="Open conversation";li.append(top,preview,meta,link);historyList.appendChild(li)})}async function loadHistory(target){if(busy)return;busy=true;historyList.textContent="Loading…";try{const url=new URL(cfg.history,location.href);url.searchParams.set("page",String(target));url.searchParams.set("per_page","20");const r=await request(url.toString());if(!r.ok)throw new Error();const data=await r.json();page=Number(data.page)||target;pages=Number(data.pages)||1;render(data.items||[]);setText(count,(Number(data.total)||0)+" notifications");setText(pageLabel,"Page "+page+" of "+Math.max(1,pages));prev.disabled=page<=1;next.disabled=page>=pages}catch(e){historyList.textContent="Notification history could not be loaded. Refresh to retry."}finally{busy=false}}async function markAll(){const button=byId("hccs-notification-mark-all");button.disabled=true;try{const r=await request(cfg.read,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!r.ok)throw new Error();await loadHistory(page);const badge=byId("hccs-unread-total");if(badge)badge.textContent="0";const list=byId("hccs-notification-list");if(list)list.textContent="You are all caught up.";setText(status,"All notifications marked as read.")}catch(e){setText(status,"Could not mark notifications as read.")}finally{button.disabled=false}}byId("hccs-pref-save").addEventListener("click",savePreferences);byId("hccs-notification-mark-all").addEventListener("click",markAll);prev.addEventListener("click",()=>loadHistory(page-1));next.addEventListener("click",()=>loadHistory(page+1));loadPreferences();loadHistory(1)})();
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

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span>';
        if ($area === 'agent') {
            echo '<span id="hccs-live-presence" class="hccs-live-presence" aria-live="polite"><i></i>' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span><a class="hccs-header-alerts" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal alerts', 'helpcenter-communication-suite') . ' <b id="hccs-header-unread">0</b></a><button type="button" id="hccs-header-enable-alerts" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
        }
        echo '<a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
        if ($area === 'agent') {
            $config = array('presenceEndpoint'=>rest_url('hccs/v1/agent/presence-heartbeat'),'updatesEndpoint'=>rest_url('hccs/v1/agent/internal-updates'),'preferencesEndpoint'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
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
            .hccs-presence-panel{margin-top:0}.hccs-presence-panel .hccs-form{grid-template-columns:minmax(200px,1fr) minmax(200px,1fr) auto;align-items:end}.hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-route-form{display:grid;grid-template-columns:minmax(180px,1.4fr) minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;padding:12px 0;border-bottom:1px solid #edf1f6}.hccs-route-form select,.hccs-member-form select,.hccs-capacity-label input{height:42px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;background:#fff;font:inherit;min-width:0}.hccs-capacity-label{display:flex;align-items:center;gap:8px;font-size:13px}.hccs-capacity-label input{width:76px;height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 8px}.hccs-route-form small{display:block;color:#64748b;margin-top:3px}.hccs-member-form{margin-top:18px;padding-top:16px;border-top:1px solid #edf1f6}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer}@media(max-width:760px){.hccs-route-form{grid-template-columns:1fr}.hccs-route-form button{justify-self:start}}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-notification-center{margin-top:18px}.hccs-notification-center-head,.hccs-notification-history-head,.hccs-history-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px}.hccs-notification-center-head h2,.hccs-notification-history-head h3{margin:0}.hccs-notification-preferences{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 0;border-top:1px solid #edf1f6;border-bottom:1px solid #edf1f6;margin:16px 0}.hccs-notification-preferences label{display:flex;align-items:center;gap:7px;font-size:13px;color:#40516b}.hccs-notification-preferences input{accent-color:#175cd3}.hccs-notification-preferences #hccs-pref-status{font-size:12px;color:#64748b}.hccs-notification-history-head{margin:8px 0}.hccs-history-list{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-history-item{padding:13px;border:1px solid #e5ebf3;border-radius:9px}.hccs-history-item>div{display:flex;justify-content:space-between;gap:12px}.hccs-history-item p{margin:7px 0;color:#53647a;overflow-wrap:anywhere}.hccs-history-item small{display:block;color:#7a8798;margin-bottom:5px}.hccs-history-item a{font-size:12px;color:#175cd3;text-decoration:none}.hccs-history-state{font-size:11px;color:#64748b}.hccs-history-item.unread{border-left:3px solid #175cd3}.hccs-history-pagination{justify-content:flex-end;margin-top:14px}.hccs-history-pagination .hccs-button{padding:8px 12px;font-size:12px}.hccs-history-pagination button:disabled{opacity:.45;cursor:not-allowed}.hccs-internal-notifications{margin-top:0;margin-bottom:20px;padding:18px 22px}.hccs-internal-notifications h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}.hccs-unread-total{display:inline-flex;align-items:center;justify-content:center;min-width:23px;height:23px;padding:0 7px;border-radius:20px;background:#eaf2ff;color:#175cd3;font-size:12px}.hccs-internal-notifications ul{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-internal-notifications li a{display:grid;gap:3px;padding:10px 12px;border:1px solid #e6edf6;border-radius:9px;text-decoration:none;color:#26364d}.hccs-internal-notifications li a:hover{background:#f7faff}.hccs-internal-notifications li span,.hccs-internal-notifications li small{color:#64748b;font-size:12px}.hccs-internal-layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:18px;align-items:start}.hccs-internal-row{display:block;padding:12px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-internal-row.active{background:#eef4ff;border-radius:8px;padding-left:10px}.hccs-internal-row strong,.hccs-internal-row span,.hccs-internal-row small{display:block}.hccs-internal-row span{margin:5px 0;color:#65748a;font-size:13px}.hccs-internal-row small{font-size:11px;color:#7a8798}.hccs-unread{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;border-radius:12px;background:#175cd3;color:#fff;font-size:11px;font-style:normal;margin-left:6px}.hccs-internal-form{display:grid;gap:9px;margin:10px 0 20px}.hccs-internal-form input,.hccs-internal-form select,.hccs-internal-compose textarea,.hccs-internal-file-label input{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit}.hccs-internal-file-label{display:grid;gap:6px;color:#65748a;font-size:12px}.hccs-internal-attachment{margin:8px 0 0;padding:8px 10px;border:1px solid #e1e8f2;border-radius:8px;background:#fff;font-size:13px}.hccs-internal-attachment a{color:#175cd3;text-decoration:none}.hccs-attachment-pending{color:#8a4b08}.hccs-internal-detail{min-height:460px}.hccs-group-members{padding:14px;margin:0 0 16px;border:1px solid #e1e8f2;border-radius:10px;background:#fafcff}.hccs-group-members ul{list-style:none;padding:0;margin:8px 0}.hccs-group-members li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf1f6}.hccs-group-members li:last-child{border-bottom:0}.hccs-group-members .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-members label{display:grid;gap:6px;font-size:13px}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer;font:inherit;font-size:13px}.hccs-internal-compose{display:grid;gap:10px}.hccs-internal-compose button{justify-self:end}.hccs-message.mine{background:#f0f6ff;border-color:#d7e5ff}@media(max-width:760px){.hccs-internal-layout{grid-template-columns:1fr}}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-attachments{margin-top:12px;padding-top:10px;border-top:1px solid #edf1f6}.hccs-attachments ul{margin:7px 0 0;padding-left:20px}.hccs-attachments li{margin:5px 0}.hccs-attachments a{color:#175cd3;text-decoration:none}.hccs-attachments small{color:#7a8798}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-presence-panel .hccs-form{grid-template-columns:1fr}.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}


            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}
, 'index.php?hccs_portal=admin-login', 'top');
        add_rewrite_rule('^control/?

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
                wp_safe_redirect(home_url('/communication/agent/'));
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
            if (HCCS_Authorization::can_manage_suite($user)) return home_url('/communication/admin/');
            if (HCCS_Authorization::can_access_agent_workspace($user)) return home_url('/communication/agent/');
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
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $login = home_url('/communication/' . $area . '/login/');
        if (!is_user_logged_in()) {
            wp_safe_redirect($login);
            exit;
        }
        if (!$authorized) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area);
        exit;
    }

    private static function login_page(string $area): void {
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && $authorized) {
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
            } elseif (!($area === 'admin' ? HCCS_Authorization::can_manage_suite($user) : HCCS_Authorization::can_access_agent_workspace($user))) {
                wp_logout();
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                wp_safe_redirect(home_url('/communication/' . $area . '/'));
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
        if (!in_array($view, array('overview', 'inboxes', 'teams'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!HCCS_Authorization::can_manage_suite()) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $action = sanitize_key(wp_unslash($_POST['hccs_portal_action']));
            if ($action === 'create_inbox') {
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
                    $result = HCCS_Teams::save_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0), !empty($_POST['is_manager']), !empty($_POST['is_eligible']));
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
                } elseif ($action === 'create_pool') {
                    $result = HCCS_Teams::create_pool(array('pool_name' => wp_unslash($_POST['pool_name'] ?? ''), 'pool_key' => wp_unslash($_POST['pool_key'] ?? '')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The named agent pool has been created.', 'helpcenter-communication-suite');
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/admin/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'teams' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'teams', home_url('/communication/admin/'))) . '">' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</a></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } elseif ($view === 'teams') {
            self::admin_teams_screen();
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

    private static function admin_teams_screen(): void {
        $teams = HCCS_Teams::all();
        $pools = HCCS_Teams::all_pools();
        $agents = HCCS_Teams::eligible_agents();
        $presence_by_user = array();
        foreach (HCCS_Teams::agent_presence() as $presence_row) $presence_by_user[(int)$presence_row['user_id']] = $presence_row;
        $inboxes = HCCS_Inboxes::all();
        $routes = array();
        foreach (HCCS_Teams::routes() as $route) $routes[(int) $route['inbox_id']] = $route;

        echo '<h1>' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Build email-handling teams from existing HelpCenter support-agent accounts. These memberships and inbox routes affect Communication Suite email only; HCK ticket assignments and roles are not changed.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Create an email team', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" placeholder="Customer Support" required></label><button class="hccs-button" type="submit">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox routing', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Choose which email team receives each inbox, use a shared agent pool, or keep assignment manual. Saving a route changes only future routing configuration; it does not move existing threads.', 'helpcenter-communication-suite') . '</p>';
        if (!$inboxes) echo '<p class="hccs-muted">' . esc_html__('Register an inbox before configuring its route.', 'helpcenter-communication-suite') . '</p>';
        foreach ($inboxes as $inbox) {
            $iid = (int) $inbox['inbox_id'];
            $route = $routes[$iid] ?? array('route_mode' => $inbox['routing_mode'], 'team_id' => 0, 'pool_key' => '');
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_inbox_route"><input type="hidden" name="inbox_id" value="' . esc_attr((string) $iid) . '"><strong>' . esc_html($inbox['email_address']) . '</strong><select name="route_mode"><option value="team" ' . selected($route['route_mode'], 'team', false) . '>' . esc_html__('Specific team', 'helpcenter-communication-suite') . '</option><option value="pool" ' . selected($route['route_mode'], 'pool', false) . '>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool" ' . selected($route['route_mode'], 'shared_pool', false) . '>' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual" ' . selected($route['route_mode'], 'manual', false) . '>' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select><select name="team_id"><option value="0">' . esc_html__('Select team', 'helpcenter-communication-suite') . '</option>';
            foreach ($teams as $team) echo '<option value="' . esc_attr((string) $team['team_id']) . '" ' . selected((int) ($route['team_id'] ?? 0), (int) $team['team_id'], false) . '>' . esc_html($team['team_name']) . '</option>';
            echo '</select><select name="pool_key"><option value="">' . esc_html__('Select named pool', 'helpcenter-communication-suite') . '</option>';
            foreach ($pools as $pool) echo '<option value="' . esc_attr($pool['pool_key']) . '" ' . selected((string) ($route['pool_key'] ?? ''), (string) $pool['pool_key'], false) . '>' . esc_html($pool['pool_name']) . '</option>';
            echo '</select><button class="hccs-button" type="submit">' . esc_html__('Save route', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create a named agent pool', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_pool"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required placeholder="General Support"></label><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '<input name="pool_key" type="text" maxlength="90" placeholder="general-support"></label><button class="hccs-button" type="submit">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<h2>' . esc_html__('Named agent pools', 'helpcenter-communication-suite') . '</h2>';
        if (!$pools) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No named pools have been created.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($pools as $pool) {
            echo '<section class="hccs-panel"><h3>' . esc_html($pool['pool_name']) . '</h3><p class="hccs-muted">' . esc_html($pool['pool_key']) . ' · ' . sprintf(esc_html__('%d members', 'helpcenter-communication-suite'), (int) $pool['member_count']) . '</p>';
            if (!empty($pool['members'])) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
                foreach ($pool['members'] as $member) {
                    echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="remove_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><label class="hccs-checks"><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Add / update pool member', 'helpcenter-communication-suite') . '</button></form></section>';
        }

        echo '<section class="hccs-panel"><h2>' . esc_html__('Agent email availability & capacity', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Only agents marked Available can receive automatic email assignments. Away and Unavailable agents are excluded. Capacity counts open and pending email threads across all inboxes; HCK ticket workload is not included.', 'helpcenter-communication-suite') . '</p>';
        foreach (HCCS_Teams::agent_presence() as $agent_presence) {
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_agent_presence"><input type="hidden" name="user_id" value="' . esc_attr((string) $agent_presence['user_id']) . '"><div><strong>' . esc_html($agent_presence['display_name']) . '</strong><small>' . esc_html($agent_presence['user_email']) . '</small></div><select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select><label class="hccs-capacity-label">' . esc_html__('Max open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<h2>' . esc_html__('Email teams', 'helpcenter-communication-suite') . '</h2>';
        if (!$teams) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No email teams have been created yet.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($teams as $team) {
            echo '<section class="hccs-panel"><h3>' . esc_html($team['team_name']) . '</h3><p class="hccs-muted">' . sprintf(esc_html__('%1$d agents · %2$d team managers', 'helpcenter-communication-suite'), (int) $team['member_count'], (int) $team['manager_count']) . '</p>';
            echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Workspace presence', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Team role', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
            foreach ($team['members'] as $member) {
                        $agent_presence = $presence_by_user[(int)$member['user_id']] ?? array('online'=>false,'availability_status'=>'unavailable','last_seen_at'=>null);
                $workspace_state = !empty($agent_presence['online']) ? __('Online', 'helpcenter-communication-suite') : __('Offline', 'helpcenter-communication-suite');
                $availability_label = ucfirst((string)$agent_presence['availability_status']);
                echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><span class="hccs-presence-pill ' . (!empty($agent_presence['online']) ? 'online' : 'offline') . '">' . esc_html($workspace_state) . '</span>' . (!empty($agent_presence['last_seen_at']) ? '<small> · ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $agent_presence['last_seen_at'], true)) . '</small>' : '') . '</td><td>' . esc_html($availability_label) . '</td><td>' . (!empty($member['is_manager']) ? esc_html__('Manager', 'helpcenter-communication-suite') : esc_html__('Agent', 'helpcenter-communication-suite')) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="remove_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
            }
            if (!$team['members']) echo '<tr><td colspan="7">' . esc_html__('No agents have been added to this team.', 'helpcenter-communication-suite') . '</td></tr>';
            echo '</tbody></table></div>';
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="is_manager" value="1"> ' . esc_html__('Team manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add / update agent', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        if (!$agents) echo '<p class="hccs-muted">' . esc_html__('No existing HelpCenter support-agent accounts were found. Create or authorize agents in HelpCenter first; this plugin will not create WordPress users or roles.', 'helpcenter-communication-suite') . '</p>';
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

    private static function agent_workspace(): void {
        $user_id = get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if (!in_array($tab, array('assigned', 'closed', 'internal'), true)) $tab = 'assigned';
        if ($tab === 'internal') {
            self::internal_chat_workspace($user_id);
            return;
        }
        $thread_id = absint($_GET['thread'] ?? 0);
        $presence_notice = '';
        $presence_error = '';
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
                    wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'presence' => 'saved'), home_url('/communication/agent/')));
                    exit;
                }
            }
        }
        $agent_presence = HCCS_Teams::get_agent_presence($user_id);
        $rows = HCCS_Threads::for_agent($user_id, $tab);
        $thread = null;
        $thread_messages = array();
        $thread_error = '';

        if ($thread_id) {
            $detail = HCCS_Threads::get_for_agent($thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = $detail['thread'];
                $thread_messages = $detail['messages'];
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
                    } else {
                        wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'reply' => 'queued'), home_url('/communication/agent/')));
                        exit;
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab', 'internal', home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if (isset($_GET['presence']) && sanitize_key(wp_unslash($_GET['presence'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('Your email availability has been updated.', 'helpcenter-communication-suite') . '</div>';
        if ($presence_error !== '') echo '<div class="hccs-notice error">' . esc_html($presence_error) . '</div>';
        echo '<section class="hccs-panel hccs-presence-panel"><form method="post" class="hccs-form"><input type="hidden" name="hccs_agent_presence" value="1">';
        wp_nonce_field('hccs_agent_presence_' . $user_id, 'hccs_presence_nonce');
        echo '<label>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '<select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available for email', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Maximum open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('This setting controls new Communication Suite email assignments only. It does not change your HCK ticket availability or existing assignments.', 'helpcenter-communication-suite') . '</p></section>';
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'queued') echo '<div class="hccs-notice">' . esc_html__('Your reply was saved in the WordPress delivery queue.', 'helpcenter-communication-suite') . '</div>';
        echo '<div class="hccs-agent-layout"><section class="hccs-panel"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        if (!$rows) echo '<p class="hccs-muted">' . esc_html__('No conversations are currently listed in this view.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['thread_id']);
            $url = add_query_arg(array('tab' => $tab, 'thread' => $id), home_url('/communication/agent/'));
            $customer = $row['customer_name'] ?: $row['customer_email'];
            echo '<a class="hccs-thread-row" href="' . esc_url($url) . '"><strong>' . esc_html($customer) . '</strong><span>' . esc_html($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html($row['priority']) . ' · ' . esc_html($row['status']) . '</small></a>';
        }
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($tab === 'closed' ? add_query_arg('tab', 'closed', home_url('/communication/agent/')) : home_url('/communication/agent/')) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html($thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</h2><p class="hccs-muted">' . esc_html($thread['customer_name'] ?: $thread['customer_email']) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html($thread['inbox_email']) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                echo '<article class="hccs-message"><small>' . esc_html($message['sender_email']) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div>';
                if (!empty($message['attachments'])) {
                    echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                    foreach ($message['attachments'] as $attachment) {
                        $attachment_id = absint($attachment['attachment_id']);
                        if ($attachment['scan_status'] === 'clean') {
                            $download_url = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/attachments/' . $attachment_id));
                            echo '<li><a href="' . esc_url($download_url) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int) $attachment['file_size'])) . '</small></li>';
                        } elseif ($attachment['scan_status'] === 'quarantined') {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Quarantined — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        } else {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Security scan pending — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        }
                    }
                    echo '</ul></div>';
                }
                echo '</article>';
            }
            echo '</div>';
            if ($tab !== 'closed' && !empty($thread['sending_enabled']) && $thread['reply_policy'] === 'allowed') {
                echo '<form class="hccs-reply-form" method="post" enctype="multipart/form-data">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea name="reply_text" rows="5" maxlength="200000"></textarea></label><label>' . esc_html__('Attach a file (PDF, image, TXT, CSV, DOC/DOCX, XLS/XLSX; max 10 MB)', 'helpcenter-communication-suite') . '<input type="file" name="reply_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button type="submit" name="hccs_agent_reply" value="1">' . esc_html__('Queue reply', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('Replies and attachments are stored in WordPress. Attachments are sent only after a trusted scanner marks them clean and SMTP2GO is configured.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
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
                    $result = HCCS_Internal_Messaging::send($conversation_id, $user_id, (string) wp_unslash($_POST['message_body'] ?? ''), isset($_FILES['internal_attachment']) ? $_FILES['internal_attachment'] : array());
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'sent'=>'1'), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'direct') {
                    $result = HCCS_Internal_Messaging::create_direct($user_id, absint($_POST['other_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group') {
                    $ids = array_map('absint', (array) ($_POST['participant_ids'] ?? array()));
                    $result = HCCS_Internal_Messaging::create_group($user_id, sanitize_text_field(wp_unslash($_POST['group_title'] ?? '')), $ids);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group_add') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::add_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
                } elseif ($action === 'group_remove') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::remove_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab','closed',home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a class="active" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if ($error !== '') echo '<div class="hccs-notice error">' . esc_html($error) . '</div>';
        if (isset($_GET['sent'])) echo '<div class="hccs-notice">' . esc_html__('Internal message sent.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['members_updated'])) echo '<div class="hccs-notice">' . esc_html__('Group membership updated.', 'helpcenter-communication-suite') . '</div>';
        echo '<section id="hccs-internal-notifications" class="hccs-panel hccs-internal-notifications"><h2>' . esc_html__('Unread internal notifications', 'helpcenter-communication-suite') . ' <span id="hccs-unread-total" class="hccs-unread-total">' . esc_html((string)count($notifications)) . '</span> <button type="button" id="hccs-enable-desktop-notifications" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button></h2>';
        if (!$notifications) echo '<p class="hccs-muted" id="hccs-notification-empty">' . esc_html__('You are all caught up.', 'helpcenter-communication-suite') . '</p>';
        echo '<ul id="hccs-notification-list">';
        foreach ($notifications as $notification) {
            $target_id = (int)$notification['conversation_id'];
            $label = $notification['conversation_type'] === 'group' ? $notification['title'] : self::direct_conversation_title($target_id, $user_id);
            $target_url = add_query_arg(array('tab'=>'internal','conversation'=>$target_id), home_url('/communication/agent/'));
            $preview = wp_trim_words((string)$notification['message_body'], 14);
            echo '<li><a href="' . esc_url($target_url) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($notification['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html($preview) . '</span><small>' . esc_html($notification['created_at']) . '</small></a></li>';
        }
        echo '</ul>';
        echo '</section>';
        $notification_api = array('history'=>rest_url('hccs/v1/agent/notification-history'),'read'=>rest_url('hccs/v1/agent/notification-read'),'preferences'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
        echo '<section class="hccs-panel hccs-notification-center" id="hccs-notification-center"><div class="hccs-notification-center-head"><div><h2>' . esc_html__('Notification settings & history', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Manage your internal alerts and review previous notifications.', 'helpcenter-communication-suite') . '</p></div><button type="button" class="hccs-button" id="hccs-notification-mark-all">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></div><div class="hccs-notification-preferences"><label><input type="checkbox" id="hccs-pref-in-app" checked> ' . esc_html__('Show in-app internal notifications', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" id="hccs-pref-desktop" checked> ' . esc_html__('Allow desktop notifications', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-pref-save">' . esc_html__('Save preferences', 'helpcenter-communication-suite') . '</button><span id="hccs-pref-status" role="status" aria-live="polite"></span></div><div class="hccs-notification-history-head"><h3>' . esc_html__('Notification history', 'helpcenter-communication-suite') . '</h3><span id="hccs-history-count" class="hccs-muted"></span></div><ol id="hccs-notification-history" class="hccs-history-list"><li class="hccs-muted">' . esc_html__('Loading notification history…', 'helpcenter-communication-suite') . '</li></ol><div class="hccs-history-pagination"><button type="button" class="hccs-button" id="hccs-history-prev" disabled>' . esc_html__('Previous', 'helpcenter-communication-suite') . '</button><span id="hccs-history-page" class="hccs-muted">1</span><button type="button" class="hccs-button" id="hccs-history-next" disabled>' . esc_html__('Next', 'helpcenter-communication-suite') . '</button></div></section>';
        echo '<script type="application/json" id="hccs-notification-center-config">' . wp_json_encode($notification_api) . '</script>';
        echo '<div class="hccs-internal-layout"><aside class="hccs-panel"><h2>' . esc_html__('Team conversations', 'helpcenter-communication-suite') . '</h2>';
        if (!$conversations) echo '<p class="hccs-muted">' . esc_html__('No internal conversations yet. Start a direct message below.', 'helpcenter-communication-suite') . '</p>';
        foreach ($conversations as $conversation) {
            $id = (int) $conversation['conversation_id'];
            $label = $conversation['conversation_type'] === 'group' ? $conversation['title'] : self::direct_conversation_title($id, $user_id);
            $url = add_query_arg(array('tab'=>'internal','conversation'=>$id), home_url('/communication/agent/'));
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
                echo '<section class="hccs-group-members"><strong>' . esc_html__('Group members', 'helpcenter-communication-suite') . '</strong><ul>';
                foreach ($members as $member) {
                    echo '<li><span>' . esc_html($member['display_name'] ?: $member['user_email']) . ($member['role'] === 'owner' ? ' · ' . esc_html__('Creator', 'helpcenter-communication-suite') : '') . '</span>';
                    if (HCCS_Authorization::can_manage_suite() && $member['role'] !== 'owner') {
                        echo '<form method="post">';
                        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                        echo '<input type="hidden" name="hccs_internal_action" value="group_remove"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="member_user_id" value="' . esc_attr((string)$member['user_id']) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</li>';
                }
                echo '</ul>';
                if (HCCS_Authorization::can_manage_suite()) {
                    $member_ids = array_map(static function($member) { return (int)$member['user_id']; }, $members);
                    echo '<form method="post" class="hccs-internal-form"><input type="hidden" name="hccs_internal_action" value="group_add"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<label>' . esc_html__('Add an agent', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
                    foreach ($agents as $agent) {
                        if (in_array((int)$agent->ID, $member_ids, true)) continue;
                        echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Add to group', 'helpcenter-communication-suite') . '</button></form>';
                }
                echo '</section>';
            }
            $last_message_id = $messages ? (int) end($messages)['message_id'] : 0;
            echo '<div class="hccs-message-list" id="hccs-message-list" data-last-message-id="' . esc_attr((string)$last_message_id) . '">';
            if (!$messages) echo '<p class="hccs-muted">' . esc_html__('No messages yet. Send the first message.', 'helpcenter-communication-suite') . '</p>';
            foreach ($messages as $message) {
                $mine = (int)$message['sender_user_id'] === $user_id;
                echo '<article class="hccs-message ' . ($mine ? 'mine' : '') . '"><small>' . esc_html($message['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['message_body'])) . '</div>';
                foreach (($message['attachments'] ?? array()) as $attachment) {
                    if ($attachment['scan_status'] === 'clean') {
                        $download = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/internal-attachments/' . (int)$attachment['attachment_id']));
                        echo '<p class="hccs-internal-attachment"><a href="' . esc_url($download) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int)$attachment['file_size'])) . '</small></p>';
                    } else {
                        echo '<p class="hccs-internal-attachment hccs-attachment-pending">' . esc_html($attachment['file_name']) . ' · ' . esc_html($attachment['scan_status'] === 'quarantined' ? __('Quarantined — download blocked', 'helpcenter-communication-suite') : __('Security scan pending — download blocked', 'helpcenter-communication-suite')) . '</p>';
                    }
                }
                echo '</article>';
            }
            echo '</div><form method="post" enctype="multipart/form-data" class="hccs-internal-compose">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<input type="hidden" name="hccs_internal_action" value="send"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><textarea name="message_body" rows="4" maxlength="20000" placeholder="' . esc_attr__('Write an internal message…', 'helpcenter-communication-suite') . '"></textarea><label class="hccs-internal-file-label">' . esc_html__('Attach a file (maximum 5 MB)', 'helpcenter-communication-suite') . '<input type="file" name="internal_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button class="hccs-button" type="submit">' . esc_html__('Send message', 'helpcenter-communication-suite') . '</button></form>';
        } else {
            echo '<h2>' . esc_html__('Internal messages', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select a conversation or start a direct message with another HelpCenter agent. Internal messages are visible only to conversation participants.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($conversation_error === '') {
            $config = array(
                'endpoint'=>rest_url('hccs/v1/agent/internal-updates'),
                'nonce'=>wp_create_nonce('wp_rest'),
                'conversationId'=>$conversation_id,
                'userId'=>$user_id,
                'lastMessageId'=>isset($last_message_id)?$last_message_id:0,
                'lastNotificationId'=>$notifications ? max(array_map(static function($item){return (int)$item['notification_id'];},$notifications)) : 0,
                'labels'=>array('former'=>__('Former user','helpcenter-communication-suite'),'pending'=>__('Security scan pending — download blocked','helpcenter-communication-suite'),'quarantined'=>__('Quarantined — download blocked','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-internal-live-config">' . wp_json_encode($config) . '</script>';
            $live_script = <<<'HCCSJS'
(function(){const cfgNode=document.getElementById("hccs-internal-live-config");if(!cfgNode)return;let cfg;try{cfg=JSON.parse(cfgNode.textContent)}catch(e){return}const list=document.getElementById("hccs-message-list"),noticeList=document.getElementById("hccs-notification-list"),total=document.getElementById("hccs-unread-total"),enable=document.getElementById("hccs-enable-desktop-notifications");let lastId=Number((list&&list.dataset.lastMessageId)||cfg.lastMessageId||0),lastNotice=Number(cfg.lastNotificationId||0),busy=false;const esc=(v)=>String(v==null?"":v);function appendMessage(m){const article=document.createElement("article");article.className="hccs-message"+(Number(m.sender_user_id)===Number(cfg.userId)?" mine":"");const meta=document.createElement("small");meta.textContent=esc(m.display_name||cfg.labels.former)+" · "+esc(m.created_at);article.appendChild(meta);const body=document.createElement("div");body.textContent=esc(m.message_body);article.appendChild(body);(m.attachments||[]).forEach(a=>{const p=document.createElement("p");p.className="hccs-internal-attachment";if(a.scan_status==="clean"){const link=document.createElement("a");link.textContent=esc(a.file_name);link.href=cfg.endpoint.replace(/agent\/internal-updates.*/,"agent/internal-attachments/"+Number(a.attachment_id))+"?_wpnonce="+encodeURIComponent(cfg.nonce);p.appendChild(link)}else{p.textContent=esc(a.file_name)+" · "+(a.scan_status==="quarantined"?cfg.labels.quarantined:cfg.labels.pending)}article.appendChild(p)});if(list)list.appendChild(article);}function renderNotices(items){if(!noticeList)return;noticeList.replaceChildren();const emptyNotice=document.getElementById("hccs-notification-empty");if(emptyNotice)emptyNotice.remove();items.forEach(n=>{const li=document.createElement("li"),a=document.createElement("a"),strong=document.createElement("strong"),span=document.createElement("span"),small=document.createElement("small");a.href=location.pathname+"?tab=internal&conversation="+Number(n.conversation_id);strong.textContent=esc(n.conversation_label||n.title||"Internal conversation");span.textContent=esc(n.display_name||cfg.labels.former)+": "+esc(n.message_body).slice(0,120);small.textContent=esc(n.created_at);a.append(strong,span,small);li.appendChild(a);noticeList.appendChild(li);const id=Number(n.notification_id);lastNotice=Math.max(lastNotice,id)})}async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("conversation_id",String(cfg.conversationId));url.searchParams.set("after_message_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(response.status===401||response.status===403)return;if(!response.ok)return;const data=await response.json();const wasAtBottom=list?list.scrollHeight-list.scrollTop-list.clientHeight<80:false;(data.messages||[]).forEach(m=>{appendMessage(m);lastId=Math.max(lastId,Number(m.message_id)||0)});if(list)list.dataset.lastMessageId=String(lastId);renderNotices(data.notifications||[]);if(total)total.textContent=String(data.unread_total||0);if(list&&(data.messages||[]).length){const empty=list.querySelector(".hccs-muted");if(empty)empty.remove();if(wasAtBottom)list.scrollTop=list.scrollHeight}}catch(e){}finally{busy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled": "Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,7000)})();
HCCSJS;
            echo '<script>' . $live_script . '</script>';
        }
        $notification_center_script = <<<'HCCSNOTICES'
(function(){const node=document.getElementById("hccs-notification-center-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}const byId=id=>document.getElementById(id),historyList=byId("hccs-notification-history"),count=byId("hccs-history-count"),pageLabel=byId("hccs-history-page"),prev=byId("hccs-history-prev"),next=byId("hccs-history-next"),inApp=byId("hccs-pref-in-app"),desktop=byId("hccs-pref-desktop"),status=byId("hccs-pref-status");let page=1,pages=1,busy=false;const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};function request(url,options){return fetch(url,Object.assign({credentials:"same-origin",headers},options||{}))}function setText(el,value){if(el)el.textContent=value==null?"":String(value)}async function loadPreferences(){try{const r=await request(cfg.preferences);if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app}catch(e){setText(status,"Could not load preferences.")}}async function savePreferences(){const button=byId("hccs-pref-save");button.disabled=true;setText(status,"Saving…");try{const r=await request(cfg.preferences,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({internal_in_app:inApp.checked,desktop:desktop.checked})});if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app;setText(status,"Preferences saved. Refresh the workspace for desktop alert changes to take effect.")}catch(e){setText(status,"Could not save preferences. Please retry.")}finally{button.disabled=false}}function render(items){historyList.replaceChildren();if(!items.length){const li=document.createElement("li");li.className="hccs-muted";li.textContent="No notification history yet.";historyList.appendChild(li);return}items.forEach(item=>{const li=document.createElement("li");li.className="hccs-history-item"+(Number(item.is_read)?" read":" unread");const top=document.createElement("div"),strong=document.createElement("strong"),state=document.createElement("span"),preview=document.createElement("p"),meta=document.createElement("small"),link=document.createElement("a");strong.textContent=item.conversation_label||item.title||"Internal conversation";state.textContent=Number(item.is_read)?"Read":"Unread";state.className="hccs-history-state";top.append(strong,state);preview.textContent=(item.display_name||"Teammate")+": "+String(item.message_body||"").slice(0,180);meta.textContent=item.created_at||"";link.href=location.pathname+"?tab=internal&conversation="+Number(item.conversation_id);link.textContent="Open conversation";li.append(top,preview,meta,link);historyList.appendChild(li)})}async function loadHistory(target){if(busy)return;busy=true;historyList.textContent="Loading…";try{const url=new URL(cfg.history,location.href);url.searchParams.set("page",String(target));url.searchParams.set("per_page","20");const r=await request(url.toString());if(!r.ok)throw new Error();const data=await r.json();page=Number(data.page)||target;pages=Number(data.pages)||1;render(data.items||[]);setText(count,(Number(data.total)||0)+" notifications");setText(pageLabel,"Page "+page+" of "+Math.max(1,pages));prev.disabled=page<=1;next.disabled=page>=pages}catch(e){historyList.textContent="Notification history could not be loaded. Refresh to retry."}finally{busy=false}}async function markAll(){const button=byId("hccs-notification-mark-all");button.disabled=true;try{const r=await request(cfg.read,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!r.ok)throw new Error();await loadHistory(page);const badge=byId("hccs-unread-total");if(badge)badge.textContent="0";const list=byId("hccs-notification-list");if(list)list.textContent="You are all caught up.";setText(status,"All notifications marked as read.")}catch(e){setText(status,"Could not mark notifications as read.")}finally{button.disabled=false}}byId("hccs-pref-save").addEventListener("click",savePreferences);byId("hccs-notification-mark-all").addEventListener("click",markAll);prev.addEventListener("click",()=>loadHistory(page-1));next.addEventListener("click",()=>loadHistory(page+1));loadPreferences();loadHistory(1)})();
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

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span>';
        if ($area === 'agent') {
            echo '<span id="hccs-live-presence" class="hccs-live-presence" aria-live="polite"><i></i>' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span><a class="hccs-header-alerts" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal alerts', 'helpcenter-communication-suite') . ' <b id="hccs-header-unread">0</b></a><button type="button" id="hccs-header-enable-alerts" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
        }
        echo '<a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
        if ($area === 'agent') {
            $config = array('presenceEndpoint'=>rest_url('hccs/v1/agent/presence-heartbeat'),'updatesEndpoint'=>rest_url('hccs/v1/agent/internal-updates'),'preferencesEndpoint'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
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
            .hccs-presence-panel{margin-top:0}.hccs-presence-panel .hccs-form{grid-template-columns:minmax(200px,1fr) minmax(200px,1fr) auto;align-items:end}.hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-route-form{display:grid;grid-template-columns:minmax(180px,1.4fr) minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;padding:12px 0;border-bottom:1px solid #edf1f6}.hccs-route-form select,.hccs-member-form select,.hccs-capacity-label input{height:42px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;background:#fff;font:inherit;min-width:0}.hccs-capacity-label{display:flex;align-items:center;gap:8px;font-size:13px}.hccs-capacity-label input{width:76px;height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 8px}.hccs-route-form small{display:block;color:#64748b;margin-top:3px}.hccs-member-form{margin-top:18px;padding-top:16px;border-top:1px solid #edf1f6}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer}@media(max-width:760px){.hccs-route-form{grid-template-columns:1fr}.hccs-route-form button{justify-self:start}}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-notification-center{margin-top:18px}.hccs-notification-center-head,.hccs-notification-history-head,.hccs-history-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px}.hccs-notification-center-head h2,.hccs-notification-history-head h3{margin:0}.hccs-notification-preferences{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 0;border-top:1px solid #edf1f6;border-bottom:1px solid #edf1f6;margin:16px 0}.hccs-notification-preferences label{display:flex;align-items:center;gap:7px;font-size:13px;color:#40516b}.hccs-notification-preferences input{accent-color:#175cd3}.hccs-notification-preferences #hccs-pref-status{font-size:12px;color:#64748b}.hccs-notification-history-head{margin:8px 0}.hccs-history-list{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-history-item{padding:13px;border:1px solid #e5ebf3;border-radius:9px}.hccs-history-item>div{display:flex;justify-content:space-between;gap:12px}.hccs-history-item p{margin:7px 0;color:#53647a;overflow-wrap:anywhere}.hccs-history-item small{display:block;color:#7a8798;margin-bottom:5px}.hccs-history-item a{font-size:12px;color:#175cd3;text-decoration:none}.hccs-history-state{font-size:11px;color:#64748b}.hccs-history-item.unread{border-left:3px solid #175cd3}.hccs-history-pagination{justify-content:flex-end;margin-top:14px}.hccs-history-pagination .hccs-button{padding:8px 12px;font-size:12px}.hccs-history-pagination button:disabled{opacity:.45;cursor:not-allowed}.hccs-internal-notifications{margin-top:0;margin-bottom:20px;padding:18px 22px}.hccs-internal-notifications h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}.hccs-unread-total{display:inline-flex;align-items:center;justify-content:center;min-width:23px;height:23px;padding:0 7px;border-radius:20px;background:#eaf2ff;color:#175cd3;font-size:12px}.hccs-internal-notifications ul{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-internal-notifications li a{display:grid;gap:3px;padding:10px 12px;border:1px solid #e6edf6;border-radius:9px;text-decoration:none;color:#26364d}.hccs-internal-notifications li a:hover{background:#f7faff}.hccs-internal-notifications li span,.hccs-internal-notifications li small{color:#64748b;font-size:12px}.hccs-internal-layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:18px;align-items:start}.hccs-internal-row{display:block;padding:12px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-internal-row.active{background:#eef4ff;border-radius:8px;padding-left:10px}.hccs-internal-row strong,.hccs-internal-row span,.hccs-internal-row small{display:block}.hccs-internal-row span{margin:5px 0;color:#65748a;font-size:13px}.hccs-internal-row small{font-size:11px;color:#7a8798}.hccs-unread{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;border-radius:12px;background:#175cd3;color:#fff;font-size:11px;font-style:normal;margin-left:6px}.hccs-internal-form{display:grid;gap:9px;margin:10px 0 20px}.hccs-internal-form input,.hccs-internal-form select,.hccs-internal-compose textarea,.hccs-internal-file-label input{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit}.hccs-internal-file-label{display:grid;gap:6px;color:#65748a;font-size:12px}.hccs-internal-attachment{margin:8px 0 0;padding:8px 10px;border:1px solid #e1e8f2;border-radius:8px;background:#fff;font-size:13px}.hccs-internal-attachment a{color:#175cd3;text-decoration:none}.hccs-attachment-pending{color:#8a4b08}.hccs-internal-detail{min-height:460px}.hccs-group-members{padding:14px;margin:0 0 16px;border:1px solid #e1e8f2;border-radius:10px;background:#fafcff}.hccs-group-members ul{list-style:none;padding:0;margin:8px 0}.hccs-group-members li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf1f6}.hccs-group-members li:last-child{border-bottom:0}.hccs-group-members .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-members label{display:grid;gap:6px;font-size:13px}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer;font:inherit;font-size:13px}.hccs-internal-compose{display:grid;gap:10px}.hccs-internal-compose button{justify-self:end}.hccs-message.mine{background:#f0f6ff;border-color:#d7e5ff}@media(max-width:760px){.hccs-internal-layout{grid-template-columns:1fr}}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-attachments{margin-top:12px;padding-top:10px;border-top:1px solid #edf1f6}.hccs-attachments ul{margin:7px 0 0;padding-left:20px}.hccs-attachments li{margin:5px 0}.hccs-attachments a{color:#175cd3;text-decoration:none}.hccs-attachments small{color:#7a8798}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-presence-panel .hccs-form{grid-template-columns:1fr}.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}


            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}
, 'index.php?hccs_portal=admin', 'top');
        add_rewrite_rule('^workspace/login/?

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
                wp_safe_redirect(home_url('/communication/agent/'));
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
            if (HCCS_Authorization::can_manage_suite($user)) return home_url('/communication/admin/');
            if (HCCS_Authorization::can_access_agent_workspace($user)) return home_url('/communication/agent/');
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
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $login = home_url('/communication/' . $area . '/login/');
        if (!is_user_logged_in()) {
            wp_safe_redirect($login);
            exit;
        }
        if (!$authorized) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area);
        exit;
    }

    private static function login_page(string $area): void {
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && $authorized) {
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
            } elseif (!($area === 'admin' ? HCCS_Authorization::can_manage_suite($user) : HCCS_Authorization::can_access_agent_workspace($user))) {
                wp_logout();
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                wp_safe_redirect(home_url('/communication/' . $area . '/'));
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
        if (!in_array($view, array('overview', 'inboxes', 'teams'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!HCCS_Authorization::can_manage_suite()) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $action = sanitize_key(wp_unslash($_POST['hccs_portal_action']));
            if ($action === 'create_inbox') {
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
                    $result = HCCS_Teams::save_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0), !empty($_POST['is_manager']), !empty($_POST['is_eligible']));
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
                } elseif ($action === 'create_pool') {
                    $result = HCCS_Teams::create_pool(array('pool_name' => wp_unslash($_POST['pool_name'] ?? ''), 'pool_key' => wp_unslash($_POST['pool_key'] ?? '')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The named agent pool has been created.', 'helpcenter-communication-suite');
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/admin/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'teams' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'teams', home_url('/communication/admin/'))) . '">' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</a></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } elseif ($view === 'teams') {
            self::admin_teams_screen();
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

    private static function admin_teams_screen(): void {
        $teams = HCCS_Teams::all();
        $pools = HCCS_Teams::all_pools();
        $agents = HCCS_Teams::eligible_agents();
        $presence_by_user = array();
        foreach (HCCS_Teams::agent_presence() as $presence_row) $presence_by_user[(int)$presence_row['user_id']] = $presence_row;
        $inboxes = HCCS_Inboxes::all();
        $routes = array();
        foreach (HCCS_Teams::routes() as $route) $routes[(int) $route['inbox_id']] = $route;

        echo '<h1>' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Build email-handling teams from existing HelpCenter support-agent accounts. These memberships and inbox routes affect Communication Suite email only; HCK ticket assignments and roles are not changed.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Create an email team', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" placeholder="Customer Support" required></label><button class="hccs-button" type="submit">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox routing', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Choose which email team receives each inbox, use a shared agent pool, or keep assignment manual. Saving a route changes only future routing configuration; it does not move existing threads.', 'helpcenter-communication-suite') . '</p>';
        if (!$inboxes) echo '<p class="hccs-muted">' . esc_html__('Register an inbox before configuring its route.', 'helpcenter-communication-suite') . '</p>';
        foreach ($inboxes as $inbox) {
            $iid = (int) $inbox['inbox_id'];
            $route = $routes[$iid] ?? array('route_mode' => $inbox['routing_mode'], 'team_id' => 0, 'pool_key' => '');
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_inbox_route"><input type="hidden" name="inbox_id" value="' . esc_attr((string) $iid) . '"><strong>' . esc_html($inbox['email_address']) . '</strong><select name="route_mode"><option value="team" ' . selected($route['route_mode'], 'team', false) . '>' . esc_html__('Specific team', 'helpcenter-communication-suite') . '</option><option value="pool" ' . selected($route['route_mode'], 'pool', false) . '>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool" ' . selected($route['route_mode'], 'shared_pool', false) . '>' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual" ' . selected($route['route_mode'], 'manual', false) . '>' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select><select name="team_id"><option value="0">' . esc_html__('Select team', 'helpcenter-communication-suite') . '</option>';
            foreach ($teams as $team) echo '<option value="' . esc_attr((string) $team['team_id']) . '" ' . selected((int) ($route['team_id'] ?? 0), (int) $team['team_id'], false) . '>' . esc_html($team['team_name']) . '</option>';
            echo '</select><select name="pool_key"><option value="">' . esc_html__('Select named pool', 'helpcenter-communication-suite') . '</option>';
            foreach ($pools as $pool) echo '<option value="' . esc_attr($pool['pool_key']) . '" ' . selected((string) ($route['pool_key'] ?? ''), (string) $pool['pool_key'], false) . '>' . esc_html($pool['pool_name']) . '</option>';
            echo '</select><button class="hccs-button" type="submit">' . esc_html__('Save route', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create a named agent pool', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_pool"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required placeholder="General Support"></label><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '<input name="pool_key" type="text" maxlength="90" placeholder="general-support"></label><button class="hccs-button" type="submit">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<h2>' . esc_html__('Named agent pools', 'helpcenter-communication-suite') . '</h2>';
        if (!$pools) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No named pools have been created.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($pools as $pool) {
            echo '<section class="hccs-panel"><h3>' . esc_html($pool['pool_name']) . '</h3><p class="hccs-muted">' . esc_html($pool['pool_key']) . ' · ' . sprintf(esc_html__('%d members', 'helpcenter-communication-suite'), (int) $pool['member_count']) . '</p>';
            if (!empty($pool['members'])) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
                foreach ($pool['members'] as $member) {
                    echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="remove_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><label class="hccs-checks"><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Add / update pool member', 'helpcenter-communication-suite') . '</button></form></section>';
        }

        echo '<section class="hccs-panel"><h2>' . esc_html__('Agent email availability & capacity', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Only agents marked Available can receive automatic email assignments. Away and Unavailable agents are excluded. Capacity counts open and pending email threads across all inboxes; HCK ticket workload is not included.', 'helpcenter-communication-suite') . '</p>';
        foreach (HCCS_Teams::agent_presence() as $agent_presence) {
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_agent_presence"><input type="hidden" name="user_id" value="' . esc_attr((string) $agent_presence['user_id']) . '"><div><strong>' . esc_html($agent_presence['display_name']) . '</strong><small>' . esc_html($agent_presence['user_email']) . '</small></div><select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select><label class="hccs-capacity-label">' . esc_html__('Max open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<h2>' . esc_html__('Email teams', 'helpcenter-communication-suite') . '</h2>';
        if (!$teams) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No email teams have been created yet.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($teams as $team) {
            echo '<section class="hccs-panel"><h3>' . esc_html($team['team_name']) . '</h3><p class="hccs-muted">' . sprintf(esc_html__('%1$d agents · %2$d team managers', 'helpcenter-communication-suite'), (int) $team['member_count'], (int) $team['manager_count']) . '</p>';
            echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Workspace presence', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Team role', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
            foreach ($team['members'] as $member) {
                        $agent_presence = $presence_by_user[(int)$member['user_id']] ?? array('online'=>false,'availability_status'=>'unavailable','last_seen_at'=>null);
                $workspace_state = !empty($agent_presence['online']) ? __('Online', 'helpcenter-communication-suite') : __('Offline', 'helpcenter-communication-suite');
                $availability_label = ucfirst((string)$agent_presence['availability_status']);
                echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><span class="hccs-presence-pill ' . (!empty($agent_presence['online']) ? 'online' : 'offline') . '">' . esc_html($workspace_state) . '</span>' . (!empty($agent_presence['last_seen_at']) ? '<small> · ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $agent_presence['last_seen_at'], true)) . '</small>' : '') . '</td><td>' . esc_html($availability_label) . '</td><td>' . (!empty($member['is_manager']) ? esc_html__('Manager', 'helpcenter-communication-suite') : esc_html__('Agent', 'helpcenter-communication-suite')) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="remove_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
            }
            if (!$team['members']) echo '<tr><td colspan="7">' . esc_html__('No agents have been added to this team.', 'helpcenter-communication-suite') . '</td></tr>';
            echo '</tbody></table></div>';
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="is_manager" value="1"> ' . esc_html__('Team manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add / update agent', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        if (!$agents) echo '<p class="hccs-muted">' . esc_html__('No existing HelpCenter support-agent accounts were found. Create or authorize agents in HelpCenter first; this plugin will not create WordPress users or roles.', 'helpcenter-communication-suite') . '</p>';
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

    private static function agent_workspace(): void {
        $user_id = get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if (!in_array($tab, array('assigned', 'closed', 'internal'), true)) $tab = 'assigned';
        if ($tab === 'internal') {
            self::internal_chat_workspace($user_id);
            return;
        }
        $thread_id = absint($_GET['thread'] ?? 0);
        $presence_notice = '';
        $presence_error = '';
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
                    wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'presence' => 'saved'), home_url('/communication/agent/')));
                    exit;
                }
            }
        }
        $agent_presence = HCCS_Teams::get_agent_presence($user_id);
        $rows = HCCS_Threads::for_agent($user_id, $tab);
        $thread = null;
        $thread_messages = array();
        $thread_error = '';

        if ($thread_id) {
            $detail = HCCS_Threads::get_for_agent($thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = $detail['thread'];
                $thread_messages = $detail['messages'];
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
                    } else {
                        wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'reply' => 'queued'), home_url('/communication/agent/')));
                        exit;
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab', 'internal', home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if (isset($_GET['presence']) && sanitize_key(wp_unslash($_GET['presence'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('Your email availability has been updated.', 'helpcenter-communication-suite') . '</div>';
        if ($presence_error !== '') echo '<div class="hccs-notice error">' . esc_html($presence_error) . '</div>';
        echo '<section class="hccs-panel hccs-presence-panel"><form method="post" class="hccs-form"><input type="hidden" name="hccs_agent_presence" value="1">';
        wp_nonce_field('hccs_agent_presence_' . $user_id, 'hccs_presence_nonce');
        echo '<label>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '<select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available for email', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Maximum open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('This setting controls new Communication Suite email assignments only. It does not change your HCK ticket availability or existing assignments.', 'helpcenter-communication-suite') . '</p></section>';
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'queued') echo '<div class="hccs-notice">' . esc_html__('Your reply was saved in the WordPress delivery queue.', 'helpcenter-communication-suite') . '</div>';
        echo '<div class="hccs-agent-layout"><section class="hccs-panel"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        if (!$rows) echo '<p class="hccs-muted">' . esc_html__('No conversations are currently listed in this view.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['thread_id']);
            $url = add_query_arg(array('tab' => $tab, 'thread' => $id), home_url('/communication/agent/'));
            $customer = $row['customer_name'] ?: $row['customer_email'];
            echo '<a class="hccs-thread-row" href="' . esc_url($url) . '"><strong>' . esc_html($customer) . '</strong><span>' . esc_html($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html($row['priority']) . ' · ' . esc_html($row['status']) . '</small></a>';
        }
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($tab === 'closed' ? add_query_arg('tab', 'closed', home_url('/communication/agent/')) : home_url('/communication/agent/')) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html($thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</h2><p class="hccs-muted">' . esc_html($thread['customer_name'] ?: $thread['customer_email']) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html($thread['inbox_email']) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                echo '<article class="hccs-message"><small>' . esc_html($message['sender_email']) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div>';
                if (!empty($message['attachments'])) {
                    echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                    foreach ($message['attachments'] as $attachment) {
                        $attachment_id = absint($attachment['attachment_id']);
                        if ($attachment['scan_status'] === 'clean') {
                            $download_url = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/attachments/' . $attachment_id));
                            echo '<li><a href="' . esc_url($download_url) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int) $attachment['file_size'])) . '</small></li>';
                        } elseif ($attachment['scan_status'] === 'quarantined') {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Quarantined — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        } else {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Security scan pending — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        }
                    }
                    echo '</ul></div>';
                }
                echo '</article>';
            }
            echo '</div>';
            if ($tab !== 'closed' && !empty($thread['sending_enabled']) && $thread['reply_policy'] === 'allowed') {
                echo '<form class="hccs-reply-form" method="post" enctype="multipart/form-data">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea name="reply_text" rows="5" maxlength="200000"></textarea></label><label>' . esc_html__('Attach a file (PDF, image, TXT, CSV, DOC/DOCX, XLS/XLSX; max 10 MB)', 'helpcenter-communication-suite') . '<input type="file" name="reply_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button type="submit" name="hccs_agent_reply" value="1">' . esc_html__('Queue reply', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('Replies and attachments are stored in WordPress. Attachments are sent only after a trusted scanner marks them clean and SMTP2GO is configured.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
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
                    $result = HCCS_Internal_Messaging::send($conversation_id, $user_id, (string) wp_unslash($_POST['message_body'] ?? ''), isset($_FILES['internal_attachment']) ? $_FILES['internal_attachment'] : array());
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'sent'=>'1'), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'direct') {
                    $result = HCCS_Internal_Messaging::create_direct($user_id, absint($_POST['other_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group') {
                    $ids = array_map('absint', (array) ($_POST['participant_ids'] ?? array()));
                    $result = HCCS_Internal_Messaging::create_group($user_id, sanitize_text_field(wp_unslash($_POST['group_title'] ?? '')), $ids);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group_add') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::add_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
                } elseif ($action === 'group_remove') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::remove_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab','closed',home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a class="active" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if ($error !== '') echo '<div class="hccs-notice error">' . esc_html($error) . '</div>';
        if (isset($_GET['sent'])) echo '<div class="hccs-notice">' . esc_html__('Internal message sent.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['members_updated'])) echo '<div class="hccs-notice">' . esc_html__('Group membership updated.', 'helpcenter-communication-suite') . '</div>';
        echo '<section id="hccs-internal-notifications" class="hccs-panel hccs-internal-notifications"><h2>' . esc_html__('Unread internal notifications', 'helpcenter-communication-suite') . ' <span id="hccs-unread-total" class="hccs-unread-total">' . esc_html((string)count($notifications)) . '</span> <button type="button" id="hccs-enable-desktop-notifications" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button></h2>';
        if (!$notifications) echo '<p class="hccs-muted" id="hccs-notification-empty">' . esc_html__('You are all caught up.', 'helpcenter-communication-suite') . '</p>';
        echo '<ul id="hccs-notification-list">';
        foreach ($notifications as $notification) {
            $target_id = (int)$notification['conversation_id'];
            $label = $notification['conversation_type'] === 'group' ? $notification['title'] : self::direct_conversation_title($target_id, $user_id);
            $target_url = add_query_arg(array('tab'=>'internal','conversation'=>$target_id), home_url('/communication/agent/'));
            $preview = wp_trim_words((string)$notification['message_body'], 14);
            echo '<li><a href="' . esc_url($target_url) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($notification['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html($preview) . '</span><small>' . esc_html($notification['created_at']) . '</small></a></li>';
        }
        echo '</ul>';
        echo '</section>';
        $notification_api = array('history'=>rest_url('hccs/v1/agent/notification-history'),'read'=>rest_url('hccs/v1/agent/notification-read'),'preferences'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
        echo '<section class="hccs-panel hccs-notification-center" id="hccs-notification-center"><div class="hccs-notification-center-head"><div><h2>' . esc_html__('Notification settings & history', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Manage your internal alerts and review previous notifications.', 'helpcenter-communication-suite') . '</p></div><button type="button" class="hccs-button" id="hccs-notification-mark-all">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></div><div class="hccs-notification-preferences"><label><input type="checkbox" id="hccs-pref-in-app" checked> ' . esc_html__('Show in-app internal notifications', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" id="hccs-pref-desktop" checked> ' . esc_html__('Allow desktop notifications', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-pref-save">' . esc_html__('Save preferences', 'helpcenter-communication-suite') . '</button><span id="hccs-pref-status" role="status" aria-live="polite"></span></div><div class="hccs-notification-history-head"><h3>' . esc_html__('Notification history', 'helpcenter-communication-suite') . '</h3><span id="hccs-history-count" class="hccs-muted"></span></div><ol id="hccs-notification-history" class="hccs-history-list"><li class="hccs-muted">' . esc_html__('Loading notification history…', 'helpcenter-communication-suite') . '</li></ol><div class="hccs-history-pagination"><button type="button" class="hccs-button" id="hccs-history-prev" disabled>' . esc_html__('Previous', 'helpcenter-communication-suite') . '</button><span id="hccs-history-page" class="hccs-muted">1</span><button type="button" class="hccs-button" id="hccs-history-next" disabled>' . esc_html__('Next', 'helpcenter-communication-suite') . '</button></div></section>';
        echo '<script type="application/json" id="hccs-notification-center-config">' . wp_json_encode($notification_api) . '</script>';
        echo '<div class="hccs-internal-layout"><aside class="hccs-panel"><h2>' . esc_html__('Team conversations', 'helpcenter-communication-suite') . '</h2>';
        if (!$conversations) echo '<p class="hccs-muted">' . esc_html__('No internal conversations yet. Start a direct message below.', 'helpcenter-communication-suite') . '</p>';
        foreach ($conversations as $conversation) {
            $id = (int) $conversation['conversation_id'];
            $label = $conversation['conversation_type'] === 'group' ? $conversation['title'] : self::direct_conversation_title($id, $user_id);
            $url = add_query_arg(array('tab'=>'internal','conversation'=>$id), home_url('/communication/agent/'));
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
                echo '<section class="hccs-group-members"><strong>' . esc_html__('Group members', 'helpcenter-communication-suite') . '</strong><ul>';
                foreach ($members as $member) {
                    echo '<li><span>' . esc_html($member['display_name'] ?: $member['user_email']) . ($member['role'] === 'owner' ? ' · ' . esc_html__('Creator', 'helpcenter-communication-suite') : '') . '</span>';
                    if (HCCS_Authorization::can_manage_suite() && $member['role'] !== 'owner') {
                        echo '<form method="post">';
                        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                        echo '<input type="hidden" name="hccs_internal_action" value="group_remove"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="member_user_id" value="' . esc_attr((string)$member['user_id']) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</li>';
                }
                echo '</ul>';
                if (HCCS_Authorization::can_manage_suite()) {
                    $member_ids = array_map(static function($member) { return (int)$member['user_id']; }, $members);
                    echo '<form method="post" class="hccs-internal-form"><input type="hidden" name="hccs_internal_action" value="group_add"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<label>' . esc_html__('Add an agent', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
                    foreach ($agents as $agent) {
                        if (in_array((int)$agent->ID, $member_ids, true)) continue;
                        echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Add to group', 'helpcenter-communication-suite') . '</button></form>';
                }
                echo '</section>';
            }
            $last_message_id = $messages ? (int) end($messages)['message_id'] : 0;
            echo '<div class="hccs-message-list" id="hccs-message-list" data-last-message-id="' . esc_attr((string)$last_message_id) . '">';
            if (!$messages) echo '<p class="hccs-muted">' . esc_html__('No messages yet. Send the first message.', 'helpcenter-communication-suite') . '</p>';
            foreach ($messages as $message) {
                $mine = (int)$message['sender_user_id'] === $user_id;
                echo '<article class="hccs-message ' . ($mine ? 'mine' : '') . '"><small>' . esc_html($message['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['message_body'])) . '</div>';
                foreach (($message['attachments'] ?? array()) as $attachment) {
                    if ($attachment['scan_status'] === 'clean') {
                        $download = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/internal-attachments/' . (int)$attachment['attachment_id']));
                        echo '<p class="hccs-internal-attachment"><a href="' . esc_url($download) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int)$attachment['file_size'])) . '</small></p>';
                    } else {
                        echo '<p class="hccs-internal-attachment hccs-attachment-pending">' . esc_html($attachment['file_name']) . ' · ' . esc_html($attachment['scan_status'] === 'quarantined' ? __('Quarantined — download blocked', 'helpcenter-communication-suite') : __('Security scan pending — download blocked', 'helpcenter-communication-suite')) . '</p>';
                    }
                }
                echo '</article>';
            }
            echo '</div><form method="post" enctype="multipart/form-data" class="hccs-internal-compose">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<input type="hidden" name="hccs_internal_action" value="send"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><textarea name="message_body" rows="4" maxlength="20000" placeholder="' . esc_attr__('Write an internal message…', 'helpcenter-communication-suite') . '"></textarea><label class="hccs-internal-file-label">' . esc_html__('Attach a file (maximum 5 MB)', 'helpcenter-communication-suite') . '<input type="file" name="internal_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button class="hccs-button" type="submit">' . esc_html__('Send message', 'helpcenter-communication-suite') . '</button></form>';
        } else {
            echo '<h2>' . esc_html__('Internal messages', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select a conversation or start a direct message with another HelpCenter agent. Internal messages are visible only to conversation participants.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($conversation_error === '') {
            $config = array(
                'endpoint'=>rest_url('hccs/v1/agent/internal-updates'),
                'nonce'=>wp_create_nonce('wp_rest'),
                'conversationId'=>$conversation_id,
                'userId'=>$user_id,
                'lastMessageId'=>isset($last_message_id)?$last_message_id:0,
                'lastNotificationId'=>$notifications ? max(array_map(static function($item){return (int)$item['notification_id'];},$notifications)) : 0,
                'labels'=>array('former'=>__('Former user','helpcenter-communication-suite'),'pending'=>__('Security scan pending — download blocked','helpcenter-communication-suite'),'quarantined'=>__('Quarantined — download blocked','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-internal-live-config">' . wp_json_encode($config) . '</script>';
            $live_script = <<<'HCCSJS'
(function(){const cfgNode=document.getElementById("hccs-internal-live-config");if(!cfgNode)return;let cfg;try{cfg=JSON.parse(cfgNode.textContent)}catch(e){return}const list=document.getElementById("hccs-message-list"),noticeList=document.getElementById("hccs-notification-list"),total=document.getElementById("hccs-unread-total"),enable=document.getElementById("hccs-enable-desktop-notifications");let lastId=Number((list&&list.dataset.lastMessageId)||cfg.lastMessageId||0),lastNotice=Number(cfg.lastNotificationId||0),busy=false;const esc=(v)=>String(v==null?"":v);function appendMessage(m){const article=document.createElement("article");article.className="hccs-message"+(Number(m.sender_user_id)===Number(cfg.userId)?" mine":"");const meta=document.createElement("small");meta.textContent=esc(m.display_name||cfg.labels.former)+" · "+esc(m.created_at);article.appendChild(meta);const body=document.createElement("div");body.textContent=esc(m.message_body);article.appendChild(body);(m.attachments||[]).forEach(a=>{const p=document.createElement("p");p.className="hccs-internal-attachment";if(a.scan_status==="clean"){const link=document.createElement("a");link.textContent=esc(a.file_name);link.href=cfg.endpoint.replace(/agent\/internal-updates.*/,"agent/internal-attachments/"+Number(a.attachment_id))+"?_wpnonce="+encodeURIComponent(cfg.nonce);p.appendChild(link)}else{p.textContent=esc(a.file_name)+" · "+(a.scan_status==="quarantined"?cfg.labels.quarantined:cfg.labels.pending)}article.appendChild(p)});if(list)list.appendChild(article);}function renderNotices(items){if(!noticeList)return;noticeList.replaceChildren();const emptyNotice=document.getElementById("hccs-notification-empty");if(emptyNotice)emptyNotice.remove();items.forEach(n=>{const li=document.createElement("li"),a=document.createElement("a"),strong=document.createElement("strong"),span=document.createElement("span"),small=document.createElement("small");a.href=location.pathname+"?tab=internal&conversation="+Number(n.conversation_id);strong.textContent=esc(n.conversation_label||n.title||"Internal conversation");span.textContent=esc(n.display_name||cfg.labels.former)+": "+esc(n.message_body).slice(0,120);small.textContent=esc(n.created_at);a.append(strong,span,small);li.appendChild(a);noticeList.appendChild(li);const id=Number(n.notification_id);lastNotice=Math.max(lastNotice,id)})}async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("conversation_id",String(cfg.conversationId));url.searchParams.set("after_message_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(response.status===401||response.status===403)return;if(!response.ok)return;const data=await response.json();const wasAtBottom=list?list.scrollHeight-list.scrollTop-list.clientHeight<80:false;(data.messages||[]).forEach(m=>{appendMessage(m);lastId=Math.max(lastId,Number(m.message_id)||0)});if(list)list.dataset.lastMessageId=String(lastId);renderNotices(data.notifications||[]);if(total)total.textContent=String(data.unread_total||0);if(list&&(data.messages||[]).length){const empty=list.querySelector(".hccs-muted");if(empty)empty.remove();if(wasAtBottom)list.scrollTop=list.scrollHeight}}catch(e){}finally{busy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled": "Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,7000)})();
HCCSJS;
            echo '<script>' . $live_script . '</script>';
        }
        $notification_center_script = <<<'HCCSNOTICES'
(function(){const node=document.getElementById("hccs-notification-center-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}const byId=id=>document.getElementById(id),historyList=byId("hccs-notification-history"),count=byId("hccs-history-count"),pageLabel=byId("hccs-history-page"),prev=byId("hccs-history-prev"),next=byId("hccs-history-next"),inApp=byId("hccs-pref-in-app"),desktop=byId("hccs-pref-desktop"),status=byId("hccs-pref-status");let page=1,pages=1,busy=false;const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};function request(url,options){return fetch(url,Object.assign({credentials:"same-origin",headers},options||{}))}function setText(el,value){if(el)el.textContent=value==null?"":String(value)}async function loadPreferences(){try{const r=await request(cfg.preferences);if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app}catch(e){setText(status,"Could not load preferences.")}}async function savePreferences(){const button=byId("hccs-pref-save");button.disabled=true;setText(status,"Saving…");try{const r=await request(cfg.preferences,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({internal_in_app:inApp.checked,desktop:desktop.checked})});if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app;setText(status,"Preferences saved. Refresh the workspace for desktop alert changes to take effect.")}catch(e){setText(status,"Could not save preferences. Please retry.")}finally{button.disabled=false}}function render(items){historyList.replaceChildren();if(!items.length){const li=document.createElement("li");li.className="hccs-muted";li.textContent="No notification history yet.";historyList.appendChild(li);return}items.forEach(item=>{const li=document.createElement("li");li.className="hccs-history-item"+(Number(item.is_read)?" read":" unread");const top=document.createElement("div"),strong=document.createElement("strong"),state=document.createElement("span"),preview=document.createElement("p"),meta=document.createElement("small"),link=document.createElement("a");strong.textContent=item.conversation_label||item.title||"Internal conversation";state.textContent=Number(item.is_read)?"Read":"Unread";state.className="hccs-history-state";top.append(strong,state);preview.textContent=(item.display_name||"Teammate")+": "+String(item.message_body||"").slice(0,180);meta.textContent=item.created_at||"";link.href=location.pathname+"?tab=internal&conversation="+Number(item.conversation_id);link.textContent="Open conversation";li.append(top,preview,meta,link);historyList.appendChild(li)})}async function loadHistory(target){if(busy)return;busy=true;historyList.textContent="Loading…";try{const url=new URL(cfg.history,location.href);url.searchParams.set("page",String(target));url.searchParams.set("per_page","20");const r=await request(url.toString());if(!r.ok)throw new Error();const data=await r.json();page=Number(data.page)||target;pages=Number(data.pages)||1;render(data.items||[]);setText(count,(Number(data.total)||0)+" notifications");setText(pageLabel,"Page "+page+" of "+Math.max(1,pages));prev.disabled=page<=1;next.disabled=page>=pages}catch(e){historyList.textContent="Notification history could not be loaded. Refresh to retry."}finally{busy=false}}async function markAll(){const button=byId("hccs-notification-mark-all");button.disabled=true;try{const r=await request(cfg.read,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!r.ok)throw new Error();await loadHistory(page);const badge=byId("hccs-unread-total");if(badge)badge.textContent="0";const list=byId("hccs-notification-list");if(list)list.textContent="You are all caught up.";setText(status,"All notifications marked as read.")}catch(e){setText(status,"Could not mark notifications as read.")}finally{button.disabled=false}}byId("hccs-pref-save").addEventListener("click",savePreferences);byId("hccs-notification-mark-all").addEventListener("click",markAll);prev.addEventListener("click",()=>loadHistory(page-1));next.addEventListener("click",()=>loadHistory(page+1));loadPreferences();loadHistory(1)})();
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

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span>';
        if ($area === 'agent') {
            echo '<span id="hccs-live-presence" class="hccs-live-presence" aria-live="polite"><i></i>' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span><a class="hccs-header-alerts" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal alerts', 'helpcenter-communication-suite') . ' <b id="hccs-header-unread">0</b></a><button type="button" id="hccs-header-enable-alerts" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
        }
        echo '<a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
        if ($area === 'agent') {
            $config = array('presenceEndpoint'=>rest_url('hccs/v1/agent/presence-heartbeat'),'updatesEndpoint'=>rest_url('hccs/v1/agent/internal-updates'),'preferencesEndpoint'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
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
            .hccs-presence-panel{margin-top:0}.hccs-presence-panel .hccs-form{grid-template-columns:minmax(200px,1fr) minmax(200px,1fr) auto;align-items:end}.hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-route-form{display:grid;grid-template-columns:minmax(180px,1.4fr) minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;padding:12px 0;border-bottom:1px solid #edf1f6}.hccs-route-form select,.hccs-member-form select,.hccs-capacity-label input{height:42px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;background:#fff;font:inherit;min-width:0}.hccs-capacity-label{display:flex;align-items:center;gap:8px;font-size:13px}.hccs-capacity-label input{width:76px;height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 8px}.hccs-route-form small{display:block;color:#64748b;margin-top:3px}.hccs-member-form{margin-top:18px;padding-top:16px;border-top:1px solid #edf1f6}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer}@media(max-width:760px){.hccs-route-form{grid-template-columns:1fr}.hccs-route-form button{justify-self:start}}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-notification-center{margin-top:18px}.hccs-notification-center-head,.hccs-notification-history-head,.hccs-history-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px}.hccs-notification-center-head h2,.hccs-notification-history-head h3{margin:0}.hccs-notification-preferences{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 0;border-top:1px solid #edf1f6;border-bottom:1px solid #edf1f6;margin:16px 0}.hccs-notification-preferences label{display:flex;align-items:center;gap:7px;font-size:13px;color:#40516b}.hccs-notification-preferences input{accent-color:#175cd3}.hccs-notification-preferences #hccs-pref-status{font-size:12px;color:#64748b}.hccs-notification-history-head{margin:8px 0}.hccs-history-list{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-history-item{padding:13px;border:1px solid #e5ebf3;border-radius:9px}.hccs-history-item>div{display:flex;justify-content:space-between;gap:12px}.hccs-history-item p{margin:7px 0;color:#53647a;overflow-wrap:anywhere}.hccs-history-item small{display:block;color:#7a8798;margin-bottom:5px}.hccs-history-item a{font-size:12px;color:#175cd3;text-decoration:none}.hccs-history-state{font-size:11px;color:#64748b}.hccs-history-item.unread{border-left:3px solid #175cd3}.hccs-history-pagination{justify-content:flex-end;margin-top:14px}.hccs-history-pagination .hccs-button{padding:8px 12px;font-size:12px}.hccs-history-pagination button:disabled{opacity:.45;cursor:not-allowed}.hccs-internal-notifications{margin-top:0;margin-bottom:20px;padding:18px 22px}.hccs-internal-notifications h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}.hccs-unread-total{display:inline-flex;align-items:center;justify-content:center;min-width:23px;height:23px;padding:0 7px;border-radius:20px;background:#eaf2ff;color:#175cd3;font-size:12px}.hccs-internal-notifications ul{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-internal-notifications li a{display:grid;gap:3px;padding:10px 12px;border:1px solid #e6edf6;border-radius:9px;text-decoration:none;color:#26364d}.hccs-internal-notifications li a:hover{background:#f7faff}.hccs-internal-notifications li span,.hccs-internal-notifications li small{color:#64748b;font-size:12px}.hccs-internal-layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:18px;align-items:start}.hccs-internal-row{display:block;padding:12px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-internal-row.active{background:#eef4ff;border-radius:8px;padding-left:10px}.hccs-internal-row strong,.hccs-internal-row span,.hccs-internal-row small{display:block}.hccs-internal-row span{margin:5px 0;color:#65748a;font-size:13px}.hccs-internal-row small{font-size:11px;color:#7a8798}.hccs-unread{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;border-radius:12px;background:#175cd3;color:#fff;font-size:11px;font-style:normal;margin-left:6px}.hccs-internal-form{display:grid;gap:9px;margin:10px 0 20px}.hccs-internal-form input,.hccs-internal-form select,.hccs-internal-compose textarea,.hccs-internal-file-label input{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit}.hccs-internal-file-label{display:grid;gap:6px;color:#65748a;font-size:12px}.hccs-internal-attachment{margin:8px 0 0;padding:8px 10px;border:1px solid #e1e8f2;border-radius:8px;background:#fff;font-size:13px}.hccs-internal-attachment a{color:#175cd3;text-decoration:none}.hccs-attachment-pending{color:#8a4b08}.hccs-internal-detail{min-height:460px}.hccs-group-members{padding:14px;margin:0 0 16px;border:1px solid #e1e8f2;border-radius:10px;background:#fafcff}.hccs-group-members ul{list-style:none;padding:0;margin:8px 0}.hccs-group-members li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf1f6}.hccs-group-members li:last-child{border-bottom:0}.hccs-group-members .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-members label{display:grid;gap:6px;font-size:13px}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer;font:inherit;font-size:13px}.hccs-internal-compose{display:grid;gap:10px}.hccs-internal-compose button{justify-self:end}.hccs-message.mine{background:#f0f6ff;border-color:#d7e5ff}@media(max-width:760px){.hccs-internal-layout{grid-template-columns:1fr}}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-attachments{margin-top:12px;padding-top:10px;border-top:1px solid #edf1f6}.hccs-attachments ul{margin:7px 0 0;padding-left:20px}.hccs-attachments li{margin:5px 0}.hccs-attachments a{color:#175cd3;text-decoration:none}.hccs-attachments small{color:#7a8798}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-presence-panel .hccs-form{grid-template-columns:1fr}.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}


            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}
, 'index.php?hccs_portal=agent-login', 'top');
        add_rewrite_rule('^workspace/?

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
                wp_safe_redirect(home_url('/communication/agent/'));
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
            if (HCCS_Authorization::can_manage_suite($user)) return home_url('/communication/admin/');
            if (HCCS_Authorization::can_access_agent_workspace($user)) return home_url('/communication/agent/');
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
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $login = home_url('/communication/' . $area . '/login/');
        if (!is_user_logged_in()) {
            wp_safe_redirect($login);
            exit;
        }
        if (!$authorized) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area);
        exit;
    }

    private static function login_page(string $area): void {
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && $authorized) {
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
            } elseif (!($area === 'admin' ? HCCS_Authorization::can_manage_suite($user) : HCCS_Authorization::can_access_agent_workspace($user))) {
                wp_logout();
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                wp_safe_redirect(home_url('/communication/' . $area . '/'));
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
        if (!in_array($view, array('overview', 'inboxes', 'teams'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!HCCS_Authorization::can_manage_suite()) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $action = sanitize_key(wp_unslash($_POST['hccs_portal_action']));
            if ($action === 'create_inbox') {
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
                    $result = HCCS_Teams::save_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0), !empty($_POST['is_manager']), !empty($_POST['is_eligible']));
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
                } elseif ($action === 'create_pool') {
                    $result = HCCS_Teams::create_pool(array('pool_name' => wp_unslash($_POST['pool_name'] ?? ''), 'pool_key' => wp_unslash($_POST['pool_key'] ?? '')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The named agent pool has been created.', 'helpcenter-communication-suite');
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/admin/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'teams' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'teams', home_url('/communication/admin/'))) . '">' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</a></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } elseif ($view === 'teams') {
            self::admin_teams_screen();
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

    private static function admin_teams_screen(): void {
        $teams = HCCS_Teams::all();
        $pools = HCCS_Teams::all_pools();
        $agents = HCCS_Teams::eligible_agents();
        $presence_by_user = array();
        foreach (HCCS_Teams::agent_presence() as $presence_row) $presence_by_user[(int)$presence_row['user_id']] = $presence_row;
        $inboxes = HCCS_Inboxes::all();
        $routes = array();
        foreach (HCCS_Teams::routes() as $route) $routes[(int) $route['inbox_id']] = $route;

        echo '<h1>' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Build email-handling teams from existing HelpCenter support-agent accounts. These memberships and inbox routes affect Communication Suite email only; HCK ticket assignments and roles are not changed.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Create an email team', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" placeholder="Customer Support" required></label><button class="hccs-button" type="submit">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox routing', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Choose which email team receives each inbox, use a shared agent pool, or keep assignment manual. Saving a route changes only future routing configuration; it does not move existing threads.', 'helpcenter-communication-suite') . '</p>';
        if (!$inboxes) echo '<p class="hccs-muted">' . esc_html__('Register an inbox before configuring its route.', 'helpcenter-communication-suite') . '</p>';
        foreach ($inboxes as $inbox) {
            $iid = (int) $inbox['inbox_id'];
            $route = $routes[$iid] ?? array('route_mode' => $inbox['routing_mode'], 'team_id' => 0, 'pool_key' => '');
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_inbox_route"><input type="hidden" name="inbox_id" value="' . esc_attr((string) $iid) . '"><strong>' . esc_html($inbox['email_address']) . '</strong><select name="route_mode"><option value="team" ' . selected($route['route_mode'], 'team', false) . '>' . esc_html__('Specific team', 'helpcenter-communication-suite') . '</option><option value="pool" ' . selected($route['route_mode'], 'pool', false) . '>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool" ' . selected($route['route_mode'], 'shared_pool', false) . '>' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual" ' . selected($route['route_mode'], 'manual', false) . '>' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select><select name="team_id"><option value="0">' . esc_html__('Select team', 'helpcenter-communication-suite') . '</option>';
            foreach ($teams as $team) echo '<option value="' . esc_attr((string) $team['team_id']) . '" ' . selected((int) ($route['team_id'] ?? 0), (int) $team['team_id'], false) . '>' . esc_html($team['team_name']) . '</option>';
            echo '</select><select name="pool_key"><option value="">' . esc_html__('Select named pool', 'helpcenter-communication-suite') . '</option>';
            foreach ($pools as $pool) echo '<option value="' . esc_attr($pool['pool_key']) . '" ' . selected((string) ($route['pool_key'] ?? ''), (string) $pool['pool_key'], false) . '>' . esc_html($pool['pool_name']) . '</option>';
            echo '</select><button class="hccs-button" type="submit">' . esc_html__('Save route', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create a named agent pool', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_pool"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required placeholder="General Support"></label><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '<input name="pool_key" type="text" maxlength="90" placeholder="general-support"></label><button class="hccs-button" type="submit">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<h2>' . esc_html__('Named agent pools', 'helpcenter-communication-suite') . '</h2>';
        if (!$pools) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No named pools have been created.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($pools as $pool) {
            echo '<section class="hccs-panel"><h3>' . esc_html($pool['pool_name']) . '</h3><p class="hccs-muted">' . esc_html($pool['pool_key']) . ' · ' . sprintf(esc_html__('%d members', 'helpcenter-communication-suite'), (int) $pool['member_count']) . '</p>';
            if (!empty($pool['members'])) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
                foreach ($pool['members'] as $member) {
                    echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="remove_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><label class="hccs-checks"><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Add / update pool member', 'helpcenter-communication-suite') . '</button></form></section>';
        }

        echo '<section class="hccs-panel"><h2>' . esc_html__('Agent email availability & capacity', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Only agents marked Available can receive automatic email assignments. Away and Unavailable agents are excluded. Capacity counts open and pending email threads across all inboxes; HCK ticket workload is not included.', 'helpcenter-communication-suite') . '</p>';
        foreach (HCCS_Teams::agent_presence() as $agent_presence) {
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_agent_presence"><input type="hidden" name="user_id" value="' . esc_attr((string) $agent_presence['user_id']) . '"><div><strong>' . esc_html($agent_presence['display_name']) . '</strong><small>' . esc_html($agent_presence['user_email']) . '</small></div><select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select><label class="hccs-capacity-label">' . esc_html__('Max open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<h2>' . esc_html__('Email teams', 'helpcenter-communication-suite') . '</h2>';
        if (!$teams) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No email teams have been created yet.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($teams as $team) {
            echo '<section class="hccs-panel"><h3>' . esc_html($team['team_name']) . '</h3><p class="hccs-muted">' . sprintf(esc_html__('%1$d agents · %2$d team managers', 'helpcenter-communication-suite'), (int) $team['member_count'], (int) $team['manager_count']) . '</p>';
            echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Workspace presence', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Team role', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
            foreach ($team['members'] as $member) {
                        $agent_presence = $presence_by_user[(int)$member['user_id']] ?? array('online'=>false,'availability_status'=>'unavailable','last_seen_at'=>null);
                $workspace_state = !empty($agent_presence['online']) ? __('Online', 'helpcenter-communication-suite') : __('Offline', 'helpcenter-communication-suite');
                $availability_label = ucfirst((string)$agent_presence['availability_status']);
                echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><span class="hccs-presence-pill ' . (!empty($agent_presence['online']) ? 'online' : 'offline') . '">' . esc_html($workspace_state) . '</span>' . (!empty($agent_presence['last_seen_at']) ? '<small> · ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $agent_presence['last_seen_at'], true)) . '</small>' : '') . '</td><td>' . esc_html($availability_label) . '</td><td>' . (!empty($member['is_manager']) ? esc_html__('Manager', 'helpcenter-communication-suite') : esc_html__('Agent', 'helpcenter-communication-suite')) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="remove_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
            }
            if (!$team['members']) echo '<tr><td colspan="7">' . esc_html__('No agents have been added to this team.', 'helpcenter-communication-suite') . '</td></tr>';
            echo '</tbody></table></div>';
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="is_manager" value="1"> ' . esc_html__('Team manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add / update agent', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        if (!$agents) echo '<p class="hccs-muted">' . esc_html__('No existing HelpCenter support-agent accounts were found. Create or authorize agents in HelpCenter first; this plugin will not create WordPress users or roles.', 'helpcenter-communication-suite') . '</p>';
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

    private static function agent_workspace(): void {
        $user_id = get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if (!in_array($tab, array('assigned', 'closed', 'internal'), true)) $tab = 'assigned';
        if ($tab === 'internal') {
            self::internal_chat_workspace($user_id);
            return;
        }
        $thread_id = absint($_GET['thread'] ?? 0);
        $presence_notice = '';
        $presence_error = '';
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
                    wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'presence' => 'saved'), home_url('/communication/agent/')));
                    exit;
                }
            }
        }
        $agent_presence = HCCS_Teams::get_agent_presence($user_id);
        $rows = HCCS_Threads::for_agent($user_id, $tab);
        $thread = null;
        $thread_messages = array();
        $thread_error = '';

        if ($thread_id) {
            $detail = HCCS_Threads::get_for_agent($thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = $detail['thread'];
                $thread_messages = $detail['messages'];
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
                    } else {
                        wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'reply' => 'queued'), home_url('/communication/agent/')));
                        exit;
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab', 'internal', home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if (isset($_GET['presence']) && sanitize_key(wp_unslash($_GET['presence'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('Your email availability has been updated.', 'helpcenter-communication-suite') . '</div>';
        if ($presence_error !== '') echo '<div class="hccs-notice error">' . esc_html($presence_error) . '</div>';
        echo '<section class="hccs-panel hccs-presence-panel"><form method="post" class="hccs-form"><input type="hidden" name="hccs_agent_presence" value="1">';
        wp_nonce_field('hccs_agent_presence_' . $user_id, 'hccs_presence_nonce');
        echo '<label>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '<select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available for email', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Maximum open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('This setting controls new Communication Suite email assignments only. It does not change your HCK ticket availability or existing assignments.', 'helpcenter-communication-suite') . '</p></section>';
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'queued') echo '<div class="hccs-notice">' . esc_html__('Your reply was saved in the WordPress delivery queue.', 'helpcenter-communication-suite') . '</div>';
        echo '<div class="hccs-agent-layout"><section class="hccs-panel"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        if (!$rows) echo '<p class="hccs-muted">' . esc_html__('No conversations are currently listed in this view.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['thread_id']);
            $url = add_query_arg(array('tab' => $tab, 'thread' => $id), home_url('/communication/agent/'));
            $customer = $row['customer_name'] ?: $row['customer_email'];
            echo '<a class="hccs-thread-row" href="' . esc_url($url) . '"><strong>' . esc_html($customer) . '</strong><span>' . esc_html($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html($row['priority']) . ' · ' . esc_html($row['status']) . '</small></a>';
        }
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($tab === 'closed' ? add_query_arg('tab', 'closed', home_url('/communication/agent/')) : home_url('/communication/agent/')) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html($thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</h2><p class="hccs-muted">' . esc_html($thread['customer_name'] ?: $thread['customer_email']) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html($thread['inbox_email']) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                echo '<article class="hccs-message"><small>' . esc_html($message['sender_email']) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div>';
                if (!empty($message['attachments'])) {
                    echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                    foreach ($message['attachments'] as $attachment) {
                        $attachment_id = absint($attachment['attachment_id']);
                        if ($attachment['scan_status'] === 'clean') {
                            $download_url = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/attachments/' . $attachment_id));
                            echo '<li><a href="' . esc_url($download_url) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int) $attachment['file_size'])) . '</small></li>';
                        } elseif ($attachment['scan_status'] === 'quarantined') {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Quarantined — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        } else {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Security scan pending — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        }
                    }
                    echo '</ul></div>';
                }
                echo '</article>';
            }
            echo '</div>';
            if ($tab !== 'closed' && !empty($thread['sending_enabled']) && $thread['reply_policy'] === 'allowed') {
                echo '<form class="hccs-reply-form" method="post" enctype="multipart/form-data">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea name="reply_text" rows="5" maxlength="200000"></textarea></label><label>' . esc_html__('Attach a file (PDF, image, TXT, CSV, DOC/DOCX, XLS/XLSX; max 10 MB)', 'helpcenter-communication-suite') . '<input type="file" name="reply_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button type="submit" name="hccs_agent_reply" value="1">' . esc_html__('Queue reply', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('Replies and attachments are stored in WordPress. Attachments are sent only after a trusted scanner marks them clean and SMTP2GO is configured.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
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
                    $result = HCCS_Internal_Messaging::send($conversation_id, $user_id, (string) wp_unslash($_POST['message_body'] ?? ''), isset($_FILES['internal_attachment']) ? $_FILES['internal_attachment'] : array());
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'sent'=>'1'), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'direct') {
                    $result = HCCS_Internal_Messaging::create_direct($user_id, absint($_POST['other_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group') {
                    $ids = array_map('absint', (array) ($_POST['participant_ids'] ?? array()));
                    $result = HCCS_Internal_Messaging::create_group($user_id, sanitize_text_field(wp_unslash($_POST['group_title'] ?? '')), $ids);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group_add') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::add_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
                } elseif ($action === 'group_remove') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::remove_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab','closed',home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a class="active" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if ($error !== '') echo '<div class="hccs-notice error">' . esc_html($error) . '</div>';
        if (isset($_GET['sent'])) echo '<div class="hccs-notice">' . esc_html__('Internal message sent.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['members_updated'])) echo '<div class="hccs-notice">' . esc_html__('Group membership updated.', 'helpcenter-communication-suite') . '</div>';
        echo '<section id="hccs-internal-notifications" class="hccs-panel hccs-internal-notifications"><h2>' . esc_html__('Unread internal notifications', 'helpcenter-communication-suite') . ' <span id="hccs-unread-total" class="hccs-unread-total">' . esc_html((string)count($notifications)) . '</span> <button type="button" id="hccs-enable-desktop-notifications" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button></h2>';
        if (!$notifications) echo '<p class="hccs-muted" id="hccs-notification-empty">' . esc_html__('You are all caught up.', 'helpcenter-communication-suite') . '</p>';
        echo '<ul id="hccs-notification-list">';
        foreach ($notifications as $notification) {
            $target_id = (int)$notification['conversation_id'];
            $label = $notification['conversation_type'] === 'group' ? $notification['title'] : self::direct_conversation_title($target_id, $user_id);
            $target_url = add_query_arg(array('tab'=>'internal','conversation'=>$target_id), home_url('/communication/agent/'));
            $preview = wp_trim_words((string)$notification['message_body'], 14);
            echo '<li><a href="' . esc_url($target_url) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($notification['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html($preview) . '</span><small>' . esc_html($notification['created_at']) . '</small></a></li>';
        }
        echo '</ul>';
        echo '</section>';
        $notification_api = array('history'=>rest_url('hccs/v1/agent/notification-history'),'read'=>rest_url('hccs/v1/agent/notification-read'),'preferences'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
        echo '<section class="hccs-panel hccs-notification-center" id="hccs-notification-center"><div class="hccs-notification-center-head"><div><h2>' . esc_html__('Notification settings & history', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Manage your internal alerts and review previous notifications.', 'helpcenter-communication-suite') . '</p></div><button type="button" class="hccs-button" id="hccs-notification-mark-all">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></div><div class="hccs-notification-preferences"><label><input type="checkbox" id="hccs-pref-in-app" checked> ' . esc_html__('Show in-app internal notifications', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" id="hccs-pref-desktop" checked> ' . esc_html__('Allow desktop notifications', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-pref-save">' . esc_html__('Save preferences', 'helpcenter-communication-suite') . '</button><span id="hccs-pref-status" role="status" aria-live="polite"></span></div><div class="hccs-notification-history-head"><h3>' . esc_html__('Notification history', 'helpcenter-communication-suite') . '</h3><span id="hccs-history-count" class="hccs-muted"></span></div><ol id="hccs-notification-history" class="hccs-history-list"><li class="hccs-muted">' . esc_html__('Loading notification history…', 'helpcenter-communication-suite') . '</li></ol><div class="hccs-history-pagination"><button type="button" class="hccs-button" id="hccs-history-prev" disabled>' . esc_html__('Previous', 'helpcenter-communication-suite') . '</button><span id="hccs-history-page" class="hccs-muted">1</span><button type="button" class="hccs-button" id="hccs-history-next" disabled>' . esc_html__('Next', 'helpcenter-communication-suite') . '</button></div></section>';
        echo '<script type="application/json" id="hccs-notification-center-config">' . wp_json_encode($notification_api) . '</script>';
        echo '<div class="hccs-internal-layout"><aside class="hccs-panel"><h2>' . esc_html__('Team conversations', 'helpcenter-communication-suite') . '</h2>';
        if (!$conversations) echo '<p class="hccs-muted">' . esc_html__('No internal conversations yet. Start a direct message below.', 'helpcenter-communication-suite') . '</p>';
        foreach ($conversations as $conversation) {
            $id = (int) $conversation['conversation_id'];
            $label = $conversation['conversation_type'] === 'group' ? $conversation['title'] : self::direct_conversation_title($id, $user_id);
            $url = add_query_arg(array('tab'=>'internal','conversation'=>$id), home_url('/communication/agent/'));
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
                echo '<section class="hccs-group-members"><strong>' . esc_html__('Group members', 'helpcenter-communication-suite') . '</strong><ul>';
                foreach ($members as $member) {
                    echo '<li><span>' . esc_html($member['display_name'] ?: $member['user_email']) . ($member['role'] === 'owner' ? ' · ' . esc_html__('Creator', 'helpcenter-communication-suite') : '') . '</span>';
                    if (HCCS_Authorization::can_manage_suite() && $member['role'] !== 'owner') {
                        echo '<form method="post">';
                        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                        echo '<input type="hidden" name="hccs_internal_action" value="group_remove"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="member_user_id" value="' . esc_attr((string)$member['user_id']) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</li>';
                }
                echo '</ul>';
                if (HCCS_Authorization::can_manage_suite()) {
                    $member_ids = array_map(static function($member) { return (int)$member['user_id']; }, $members);
                    echo '<form method="post" class="hccs-internal-form"><input type="hidden" name="hccs_internal_action" value="group_add"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<label>' . esc_html__('Add an agent', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
                    foreach ($agents as $agent) {
                        if (in_array((int)$agent->ID, $member_ids, true)) continue;
                        echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Add to group', 'helpcenter-communication-suite') . '</button></form>';
                }
                echo '</section>';
            }
            $last_message_id = $messages ? (int) end($messages)['message_id'] : 0;
            echo '<div class="hccs-message-list" id="hccs-message-list" data-last-message-id="' . esc_attr((string)$last_message_id) . '">';
            if (!$messages) echo '<p class="hccs-muted">' . esc_html__('No messages yet. Send the first message.', 'helpcenter-communication-suite') . '</p>';
            foreach ($messages as $message) {
                $mine = (int)$message['sender_user_id'] === $user_id;
                echo '<article class="hccs-message ' . ($mine ? 'mine' : '') . '"><small>' . esc_html($message['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['message_body'])) . '</div>';
                foreach (($message['attachments'] ?? array()) as $attachment) {
                    if ($attachment['scan_status'] === 'clean') {
                        $download = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/internal-attachments/' . (int)$attachment['attachment_id']));
                        echo '<p class="hccs-internal-attachment"><a href="' . esc_url($download) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int)$attachment['file_size'])) . '</small></p>';
                    } else {
                        echo '<p class="hccs-internal-attachment hccs-attachment-pending">' . esc_html($attachment['file_name']) . ' · ' . esc_html($attachment['scan_status'] === 'quarantined' ? __('Quarantined — download blocked', 'helpcenter-communication-suite') : __('Security scan pending — download blocked', 'helpcenter-communication-suite')) . '</p>';
                    }
                }
                echo '</article>';
            }
            echo '</div><form method="post" enctype="multipart/form-data" class="hccs-internal-compose">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<input type="hidden" name="hccs_internal_action" value="send"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><textarea name="message_body" rows="4" maxlength="20000" placeholder="' . esc_attr__('Write an internal message…', 'helpcenter-communication-suite') . '"></textarea><label class="hccs-internal-file-label">' . esc_html__('Attach a file (maximum 5 MB)', 'helpcenter-communication-suite') . '<input type="file" name="internal_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button class="hccs-button" type="submit">' . esc_html__('Send message', 'helpcenter-communication-suite') . '</button></form>';
        } else {
            echo '<h2>' . esc_html__('Internal messages', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select a conversation or start a direct message with another HelpCenter agent. Internal messages are visible only to conversation participants.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($conversation_error === '') {
            $config = array(
                'endpoint'=>rest_url('hccs/v1/agent/internal-updates'),
                'nonce'=>wp_create_nonce('wp_rest'),
                'conversationId'=>$conversation_id,
                'userId'=>$user_id,
                'lastMessageId'=>isset($last_message_id)?$last_message_id:0,
                'lastNotificationId'=>$notifications ? max(array_map(static function($item){return (int)$item['notification_id'];},$notifications)) : 0,
                'labels'=>array('former'=>__('Former user','helpcenter-communication-suite'),'pending'=>__('Security scan pending — download blocked','helpcenter-communication-suite'),'quarantined'=>__('Quarantined — download blocked','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-internal-live-config">' . wp_json_encode($config) . '</script>';
            $live_script = <<<'HCCSJS'
(function(){const cfgNode=document.getElementById("hccs-internal-live-config");if(!cfgNode)return;let cfg;try{cfg=JSON.parse(cfgNode.textContent)}catch(e){return}const list=document.getElementById("hccs-message-list"),noticeList=document.getElementById("hccs-notification-list"),total=document.getElementById("hccs-unread-total"),enable=document.getElementById("hccs-enable-desktop-notifications");let lastId=Number((list&&list.dataset.lastMessageId)||cfg.lastMessageId||0),lastNotice=Number(cfg.lastNotificationId||0),busy=false;const esc=(v)=>String(v==null?"":v);function appendMessage(m){const article=document.createElement("article");article.className="hccs-message"+(Number(m.sender_user_id)===Number(cfg.userId)?" mine":"");const meta=document.createElement("small");meta.textContent=esc(m.display_name||cfg.labels.former)+" · "+esc(m.created_at);article.appendChild(meta);const body=document.createElement("div");body.textContent=esc(m.message_body);article.appendChild(body);(m.attachments||[]).forEach(a=>{const p=document.createElement("p");p.className="hccs-internal-attachment";if(a.scan_status==="clean"){const link=document.createElement("a");link.textContent=esc(a.file_name);link.href=cfg.endpoint.replace(/agent\/internal-updates.*/,"agent/internal-attachments/"+Number(a.attachment_id))+"?_wpnonce="+encodeURIComponent(cfg.nonce);p.appendChild(link)}else{p.textContent=esc(a.file_name)+" · "+(a.scan_status==="quarantined"?cfg.labels.quarantined:cfg.labels.pending)}article.appendChild(p)});if(list)list.appendChild(article);}function renderNotices(items){if(!noticeList)return;noticeList.replaceChildren();const emptyNotice=document.getElementById("hccs-notification-empty");if(emptyNotice)emptyNotice.remove();items.forEach(n=>{const li=document.createElement("li"),a=document.createElement("a"),strong=document.createElement("strong"),span=document.createElement("span"),small=document.createElement("small");a.href=location.pathname+"?tab=internal&conversation="+Number(n.conversation_id);strong.textContent=esc(n.conversation_label||n.title||"Internal conversation");span.textContent=esc(n.display_name||cfg.labels.former)+": "+esc(n.message_body).slice(0,120);small.textContent=esc(n.created_at);a.append(strong,span,small);li.appendChild(a);noticeList.appendChild(li);const id=Number(n.notification_id);lastNotice=Math.max(lastNotice,id)})}async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("conversation_id",String(cfg.conversationId));url.searchParams.set("after_message_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(response.status===401||response.status===403)return;if(!response.ok)return;const data=await response.json();const wasAtBottom=list?list.scrollHeight-list.scrollTop-list.clientHeight<80:false;(data.messages||[]).forEach(m=>{appendMessage(m);lastId=Math.max(lastId,Number(m.message_id)||0)});if(list)list.dataset.lastMessageId=String(lastId);renderNotices(data.notifications||[]);if(total)total.textContent=String(data.unread_total||0);if(list&&(data.messages||[]).length){const empty=list.querySelector(".hccs-muted");if(empty)empty.remove();if(wasAtBottom)list.scrollTop=list.scrollHeight}}catch(e){}finally{busy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled": "Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,7000)})();
HCCSJS;
            echo '<script>' . $live_script . '</script>';
        }
        $notification_center_script = <<<'HCCSNOTICES'
(function(){const node=document.getElementById("hccs-notification-center-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}const byId=id=>document.getElementById(id),historyList=byId("hccs-notification-history"),count=byId("hccs-history-count"),pageLabel=byId("hccs-history-page"),prev=byId("hccs-history-prev"),next=byId("hccs-history-next"),inApp=byId("hccs-pref-in-app"),desktop=byId("hccs-pref-desktop"),status=byId("hccs-pref-status");let page=1,pages=1,busy=false;const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};function request(url,options){return fetch(url,Object.assign({credentials:"same-origin",headers},options||{}))}function setText(el,value){if(el)el.textContent=value==null?"":String(value)}async function loadPreferences(){try{const r=await request(cfg.preferences);if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app}catch(e){setText(status,"Could not load preferences.")}}async function savePreferences(){const button=byId("hccs-pref-save");button.disabled=true;setText(status,"Saving…");try{const r=await request(cfg.preferences,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({internal_in_app:inApp.checked,desktop:desktop.checked})});if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app;setText(status,"Preferences saved. Refresh the workspace for desktop alert changes to take effect.")}catch(e){setText(status,"Could not save preferences. Please retry.")}finally{button.disabled=false}}function render(items){historyList.replaceChildren();if(!items.length){const li=document.createElement("li");li.className="hccs-muted";li.textContent="No notification history yet.";historyList.appendChild(li);return}items.forEach(item=>{const li=document.createElement("li");li.className="hccs-history-item"+(Number(item.is_read)?" read":" unread");const top=document.createElement("div"),strong=document.createElement("strong"),state=document.createElement("span"),preview=document.createElement("p"),meta=document.createElement("small"),link=document.createElement("a");strong.textContent=item.conversation_label||item.title||"Internal conversation";state.textContent=Number(item.is_read)?"Read":"Unread";state.className="hccs-history-state";top.append(strong,state);preview.textContent=(item.display_name||"Teammate")+": "+String(item.message_body||"").slice(0,180);meta.textContent=item.created_at||"";link.href=location.pathname+"?tab=internal&conversation="+Number(item.conversation_id);link.textContent="Open conversation";li.append(top,preview,meta,link);historyList.appendChild(li)})}async function loadHistory(target){if(busy)return;busy=true;historyList.textContent="Loading…";try{const url=new URL(cfg.history,location.href);url.searchParams.set("page",String(target));url.searchParams.set("per_page","20");const r=await request(url.toString());if(!r.ok)throw new Error();const data=await r.json();page=Number(data.page)||target;pages=Number(data.pages)||1;render(data.items||[]);setText(count,(Number(data.total)||0)+" notifications");setText(pageLabel,"Page "+page+" of "+Math.max(1,pages));prev.disabled=page<=1;next.disabled=page>=pages}catch(e){historyList.textContent="Notification history could not be loaded. Refresh to retry."}finally{busy=false}}async function markAll(){const button=byId("hccs-notification-mark-all");button.disabled=true;try{const r=await request(cfg.read,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!r.ok)throw new Error();await loadHistory(page);const badge=byId("hccs-unread-total");if(badge)badge.textContent="0";const list=byId("hccs-notification-list");if(list)list.textContent="You are all caught up.";setText(status,"All notifications marked as read.")}catch(e){setText(status,"Could not mark notifications as read.")}finally{button.disabled=false}}byId("hccs-pref-save").addEventListener("click",savePreferences);byId("hccs-notification-mark-all").addEventListener("click",markAll);prev.addEventListener("click",()=>loadHistory(page-1));next.addEventListener("click",()=>loadHistory(page+1));loadPreferences();loadHistory(1)})();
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

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span>';
        if ($area === 'agent') {
            echo '<span id="hccs-live-presence" class="hccs-live-presence" aria-live="polite"><i></i>' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span><a class="hccs-header-alerts" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal alerts', 'helpcenter-communication-suite') . ' <b id="hccs-header-unread">0</b></a><button type="button" id="hccs-header-enable-alerts" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
        }
        echo '<a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
        if ($area === 'agent') {
            $config = array('presenceEndpoint'=>rest_url('hccs/v1/agent/presence-heartbeat'),'updatesEndpoint'=>rest_url('hccs/v1/agent/internal-updates'),'preferencesEndpoint'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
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
            .hccs-presence-panel{margin-top:0}.hccs-presence-panel .hccs-form{grid-template-columns:minmax(200px,1fr) minmax(200px,1fr) auto;align-items:end}.hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-route-form{display:grid;grid-template-columns:minmax(180px,1.4fr) minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;padding:12px 0;border-bottom:1px solid #edf1f6}.hccs-route-form select,.hccs-member-form select,.hccs-capacity-label input{height:42px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;background:#fff;font:inherit;min-width:0}.hccs-capacity-label{display:flex;align-items:center;gap:8px;font-size:13px}.hccs-capacity-label input{width:76px;height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 8px}.hccs-route-form small{display:block;color:#64748b;margin-top:3px}.hccs-member-form{margin-top:18px;padding-top:16px;border-top:1px solid #edf1f6}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer}@media(max-width:760px){.hccs-route-form{grid-template-columns:1fr}.hccs-route-form button{justify-self:start}}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-notification-center{margin-top:18px}.hccs-notification-center-head,.hccs-notification-history-head,.hccs-history-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px}.hccs-notification-center-head h2,.hccs-notification-history-head h3{margin:0}.hccs-notification-preferences{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 0;border-top:1px solid #edf1f6;border-bottom:1px solid #edf1f6;margin:16px 0}.hccs-notification-preferences label{display:flex;align-items:center;gap:7px;font-size:13px;color:#40516b}.hccs-notification-preferences input{accent-color:#175cd3}.hccs-notification-preferences #hccs-pref-status{font-size:12px;color:#64748b}.hccs-notification-history-head{margin:8px 0}.hccs-history-list{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-history-item{padding:13px;border:1px solid #e5ebf3;border-radius:9px}.hccs-history-item>div{display:flex;justify-content:space-between;gap:12px}.hccs-history-item p{margin:7px 0;color:#53647a;overflow-wrap:anywhere}.hccs-history-item small{display:block;color:#7a8798;margin-bottom:5px}.hccs-history-item a{font-size:12px;color:#175cd3;text-decoration:none}.hccs-history-state{font-size:11px;color:#64748b}.hccs-history-item.unread{border-left:3px solid #175cd3}.hccs-history-pagination{justify-content:flex-end;margin-top:14px}.hccs-history-pagination .hccs-button{padding:8px 12px;font-size:12px}.hccs-history-pagination button:disabled{opacity:.45;cursor:not-allowed}.hccs-internal-notifications{margin-top:0;margin-bottom:20px;padding:18px 22px}.hccs-internal-notifications h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}.hccs-unread-total{display:inline-flex;align-items:center;justify-content:center;min-width:23px;height:23px;padding:0 7px;border-radius:20px;background:#eaf2ff;color:#175cd3;font-size:12px}.hccs-internal-notifications ul{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-internal-notifications li a{display:grid;gap:3px;padding:10px 12px;border:1px solid #e6edf6;border-radius:9px;text-decoration:none;color:#26364d}.hccs-internal-notifications li a:hover{background:#f7faff}.hccs-internal-notifications li span,.hccs-internal-notifications li small{color:#64748b;font-size:12px}.hccs-internal-layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:18px;align-items:start}.hccs-internal-row{display:block;padding:12px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-internal-row.active{background:#eef4ff;border-radius:8px;padding-left:10px}.hccs-internal-row strong,.hccs-internal-row span,.hccs-internal-row small{display:block}.hccs-internal-row span{margin:5px 0;color:#65748a;font-size:13px}.hccs-internal-row small{font-size:11px;color:#7a8798}.hccs-unread{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;border-radius:12px;background:#175cd3;color:#fff;font-size:11px;font-style:normal;margin-left:6px}.hccs-internal-form{display:grid;gap:9px;margin:10px 0 20px}.hccs-internal-form input,.hccs-internal-form select,.hccs-internal-compose textarea,.hccs-internal-file-label input{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit}.hccs-internal-file-label{display:grid;gap:6px;color:#65748a;font-size:12px}.hccs-internal-attachment{margin:8px 0 0;padding:8px 10px;border:1px solid #e1e8f2;border-radius:8px;background:#fff;font-size:13px}.hccs-internal-attachment a{color:#175cd3;text-decoration:none}.hccs-attachment-pending{color:#8a4b08}.hccs-internal-detail{min-height:460px}.hccs-group-members{padding:14px;margin:0 0 16px;border:1px solid #e1e8f2;border-radius:10px;background:#fafcff}.hccs-group-members ul{list-style:none;padding:0;margin:8px 0}.hccs-group-members li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf1f6}.hccs-group-members li:last-child{border-bottom:0}.hccs-group-members .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-members label{display:grid;gap:6px;font-size:13px}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer;font:inherit;font-size:13px}.hccs-internal-compose{display:grid;gap:10px}.hccs-internal-compose button{justify-self:end}.hccs-message.mine{background:#f0f6ff;border-color:#d7e5ff}@media(max-width:760px){.hccs-internal-layout{grid-template-columns:1fr}}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-attachments{margin-top:12px;padding-top:10px;border-top:1px solid #edf1f6}.hccs-attachments ul{margin:7px 0 0;padding-left:20px}.hccs-attachments li{margin:5px 0}.hccs-attachments a{color:#175cd3;text-decoration:none}.hccs-attachments small{color:#7a8798}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-presence-panel .hccs-form{grid-template-columns:1fr}.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}


            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}
, 'index.php?hccs_portal=agent', 'top');

        add_rewrite_rule('^communication/admin/login/?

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
                wp_safe_redirect(home_url('/communication/agent/'));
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
            if (HCCS_Authorization::can_manage_suite($user)) return home_url('/communication/admin/');
            if (HCCS_Authorization::can_access_agent_workspace($user)) return home_url('/communication/agent/');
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
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $login = home_url('/communication/' . $area . '/login/');
        if (!is_user_logged_in()) {
            wp_safe_redirect($login);
            exit;
        }
        if (!$authorized) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area);
        exit;
    }

    private static function login_page(string $area): void {
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && $authorized) {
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
            } elseif (!($area === 'admin' ? HCCS_Authorization::can_manage_suite($user) : HCCS_Authorization::can_access_agent_workspace($user))) {
                wp_logout();
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                wp_safe_redirect(home_url('/communication/' . $area . '/'));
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
        if (!in_array($view, array('overview', 'inboxes', 'teams'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!HCCS_Authorization::can_manage_suite()) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $action = sanitize_key(wp_unslash($_POST['hccs_portal_action']));
            if ($action === 'create_inbox') {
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
                    $result = HCCS_Teams::save_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0), !empty($_POST['is_manager']), !empty($_POST['is_eligible']));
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
                } elseif ($action === 'create_pool') {
                    $result = HCCS_Teams::create_pool(array('pool_name' => wp_unslash($_POST['pool_name'] ?? ''), 'pool_key' => wp_unslash($_POST['pool_key'] ?? '')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The named agent pool has been created.', 'helpcenter-communication-suite');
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/admin/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'teams' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'teams', home_url('/communication/admin/'))) . '">' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</a></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } elseif ($view === 'teams') {
            self::admin_teams_screen();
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

    private static function admin_teams_screen(): void {
        $teams = HCCS_Teams::all();
        $pools = HCCS_Teams::all_pools();
        $agents = HCCS_Teams::eligible_agents();
        $presence_by_user = array();
        foreach (HCCS_Teams::agent_presence() as $presence_row) $presence_by_user[(int)$presence_row['user_id']] = $presence_row;
        $inboxes = HCCS_Inboxes::all();
        $routes = array();
        foreach (HCCS_Teams::routes() as $route) $routes[(int) $route['inbox_id']] = $route;

        echo '<h1>' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Build email-handling teams from existing HelpCenter support-agent accounts. These memberships and inbox routes affect Communication Suite email only; HCK ticket assignments and roles are not changed.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Create an email team', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" placeholder="Customer Support" required></label><button class="hccs-button" type="submit">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox routing', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Choose which email team receives each inbox, use a shared agent pool, or keep assignment manual. Saving a route changes only future routing configuration; it does not move existing threads.', 'helpcenter-communication-suite') . '</p>';
        if (!$inboxes) echo '<p class="hccs-muted">' . esc_html__('Register an inbox before configuring its route.', 'helpcenter-communication-suite') . '</p>';
        foreach ($inboxes as $inbox) {
            $iid = (int) $inbox['inbox_id'];
            $route = $routes[$iid] ?? array('route_mode' => $inbox['routing_mode'], 'team_id' => 0, 'pool_key' => '');
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_inbox_route"><input type="hidden" name="inbox_id" value="' . esc_attr((string) $iid) . '"><strong>' . esc_html($inbox['email_address']) . '</strong><select name="route_mode"><option value="team" ' . selected($route['route_mode'], 'team', false) . '>' . esc_html__('Specific team', 'helpcenter-communication-suite') . '</option><option value="pool" ' . selected($route['route_mode'], 'pool', false) . '>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool" ' . selected($route['route_mode'], 'shared_pool', false) . '>' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual" ' . selected($route['route_mode'], 'manual', false) . '>' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select><select name="team_id"><option value="0">' . esc_html__('Select team', 'helpcenter-communication-suite') . '</option>';
            foreach ($teams as $team) echo '<option value="' . esc_attr((string) $team['team_id']) . '" ' . selected((int) ($route['team_id'] ?? 0), (int) $team['team_id'], false) . '>' . esc_html($team['team_name']) . '</option>';
            echo '</select><select name="pool_key"><option value="">' . esc_html__('Select named pool', 'helpcenter-communication-suite') . '</option>';
            foreach ($pools as $pool) echo '<option value="' . esc_attr($pool['pool_key']) . '" ' . selected((string) ($route['pool_key'] ?? ''), (string) $pool['pool_key'], false) . '>' . esc_html($pool['pool_name']) . '</option>';
            echo '</select><button class="hccs-button" type="submit">' . esc_html__('Save route', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create a named agent pool', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_pool"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required placeholder="General Support"></label><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '<input name="pool_key" type="text" maxlength="90" placeholder="general-support"></label><button class="hccs-button" type="submit">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<h2>' . esc_html__('Named agent pools', 'helpcenter-communication-suite') . '</h2>';
        if (!$pools) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No named pools have been created.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($pools as $pool) {
            echo '<section class="hccs-panel"><h3>' . esc_html($pool['pool_name']) . '</h3><p class="hccs-muted">' . esc_html($pool['pool_key']) . ' · ' . sprintf(esc_html__('%d members', 'helpcenter-communication-suite'), (int) $pool['member_count']) . '</p>';
            if (!empty($pool['members'])) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
                foreach ($pool['members'] as $member) {
                    echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="remove_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><label class="hccs-checks"><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Add / update pool member', 'helpcenter-communication-suite') . '</button></form></section>';
        }

        echo '<section class="hccs-panel"><h2>' . esc_html__('Agent email availability & capacity', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Only agents marked Available can receive automatic email assignments. Away and Unavailable agents are excluded. Capacity counts open and pending email threads across all inboxes; HCK ticket workload is not included.', 'helpcenter-communication-suite') . '</p>';
        foreach (HCCS_Teams::agent_presence() as $agent_presence) {
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_agent_presence"><input type="hidden" name="user_id" value="' . esc_attr((string) $agent_presence['user_id']) . '"><div><strong>' . esc_html($agent_presence['display_name']) . '</strong><small>' . esc_html($agent_presence['user_email']) . '</small></div><select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select><label class="hccs-capacity-label">' . esc_html__('Max open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<h2>' . esc_html__('Email teams', 'helpcenter-communication-suite') . '</h2>';
        if (!$teams) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No email teams have been created yet.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($teams as $team) {
            echo '<section class="hccs-panel"><h3>' . esc_html($team['team_name']) . '</h3><p class="hccs-muted">' . sprintf(esc_html__('%1$d agents · %2$d team managers', 'helpcenter-communication-suite'), (int) $team['member_count'], (int) $team['manager_count']) . '</p>';
            echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Workspace presence', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Team role', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
            foreach ($team['members'] as $member) {
                        $agent_presence = $presence_by_user[(int)$member['user_id']] ?? array('online'=>false,'availability_status'=>'unavailable','last_seen_at'=>null);
                $workspace_state = !empty($agent_presence['online']) ? __('Online', 'helpcenter-communication-suite') : __('Offline', 'helpcenter-communication-suite');
                $availability_label = ucfirst((string)$agent_presence['availability_status']);
                echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><span class="hccs-presence-pill ' . (!empty($agent_presence['online']) ? 'online' : 'offline') . '">' . esc_html($workspace_state) . '</span>' . (!empty($agent_presence['last_seen_at']) ? '<small> · ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $agent_presence['last_seen_at'], true)) . '</small>' : '') . '</td><td>' . esc_html($availability_label) . '</td><td>' . (!empty($member['is_manager']) ? esc_html__('Manager', 'helpcenter-communication-suite') : esc_html__('Agent', 'helpcenter-communication-suite')) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="remove_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
            }
            if (!$team['members']) echo '<tr><td colspan="7">' . esc_html__('No agents have been added to this team.', 'helpcenter-communication-suite') . '</td></tr>';
            echo '</tbody></table></div>';
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="is_manager" value="1"> ' . esc_html__('Team manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add / update agent', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        if (!$agents) echo '<p class="hccs-muted">' . esc_html__('No existing HelpCenter support-agent accounts were found. Create or authorize agents in HelpCenter first; this plugin will not create WordPress users or roles.', 'helpcenter-communication-suite') . '</p>';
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

    private static function agent_workspace(): void {
        $user_id = get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if (!in_array($tab, array('assigned', 'closed', 'internal'), true)) $tab = 'assigned';
        if ($tab === 'internal') {
            self::internal_chat_workspace($user_id);
            return;
        }
        $thread_id = absint($_GET['thread'] ?? 0);
        $presence_notice = '';
        $presence_error = '';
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
                    wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'presence' => 'saved'), home_url('/communication/agent/')));
                    exit;
                }
            }
        }
        $agent_presence = HCCS_Teams::get_agent_presence($user_id);
        $rows = HCCS_Threads::for_agent($user_id, $tab);
        $thread = null;
        $thread_messages = array();
        $thread_error = '';

        if ($thread_id) {
            $detail = HCCS_Threads::get_for_agent($thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = $detail['thread'];
                $thread_messages = $detail['messages'];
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
                    } else {
                        wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'reply' => 'queued'), home_url('/communication/agent/')));
                        exit;
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab', 'internal', home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if (isset($_GET['presence']) && sanitize_key(wp_unslash($_GET['presence'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('Your email availability has been updated.', 'helpcenter-communication-suite') . '</div>';
        if ($presence_error !== '') echo '<div class="hccs-notice error">' . esc_html($presence_error) . '</div>';
        echo '<section class="hccs-panel hccs-presence-panel"><form method="post" class="hccs-form"><input type="hidden" name="hccs_agent_presence" value="1">';
        wp_nonce_field('hccs_agent_presence_' . $user_id, 'hccs_presence_nonce');
        echo '<label>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '<select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available for email', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Maximum open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('This setting controls new Communication Suite email assignments only. It does not change your HCK ticket availability or existing assignments.', 'helpcenter-communication-suite') . '</p></section>';
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'queued') echo '<div class="hccs-notice">' . esc_html__('Your reply was saved in the WordPress delivery queue.', 'helpcenter-communication-suite') . '</div>';
        echo '<div class="hccs-agent-layout"><section class="hccs-panel"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        if (!$rows) echo '<p class="hccs-muted">' . esc_html__('No conversations are currently listed in this view.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['thread_id']);
            $url = add_query_arg(array('tab' => $tab, 'thread' => $id), home_url('/communication/agent/'));
            $customer = $row['customer_name'] ?: $row['customer_email'];
            echo '<a class="hccs-thread-row" href="' . esc_url($url) . '"><strong>' . esc_html($customer) . '</strong><span>' . esc_html($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html($row['priority']) . ' · ' . esc_html($row['status']) . '</small></a>';
        }
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($tab === 'closed' ? add_query_arg('tab', 'closed', home_url('/communication/agent/')) : home_url('/communication/agent/')) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html($thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</h2><p class="hccs-muted">' . esc_html($thread['customer_name'] ?: $thread['customer_email']) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html($thread['inbox_email']) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                echo '<article class="hccs-message"><small>' . esc_html($message['sender_email']) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div>';
                if (!empty($message['attachments'])) {
                    echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                    foreach ($message['attachments'] as $attachment) {
                        $attachment_id = absint($attachment['attachment_id']);
                        if ($attachment['scan_status'] === 'clean') {
                            $download_url = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/attachments/' . $attachment_id));
                            echo '<li><a href="' . esc_url($download_url) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int) $attachment['file_size'])) . '</small></li>';
                        } elseif ($attachment['scan_status'] === 'quarantined') {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Quarantined — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        } else {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Security scan pending — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        }
                    }
                    echo '</ul></div>';
                }
                echo '</article>';
            }
            echo '</div>';
            if ($tab !== 'closed' && !empty($thread['sending_enabled']) && $thread['reply_policy'] === 'allowed') {
                echo '<form class="hccs-reply-form" method="post" enctype="multipart/form-data">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea name="reply_text" rows="5" maxlength="200000"></textarea></label><label>' . esc_html__('Attach a file (PDF, image, TXT, CSV, DOC/DOCX, XLS/XLSX; max 10 MB)', 'helpcenter-communication-suite') . '<input type="file" name="reply_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button type="submit" name="hccs_agent_reply" value="1">' . esc_html__('Queue reply', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('Replies and attachments are stored in WordPress. Attachments are sent only after a trusted scanner marks them clean and SMTP2GO is configured.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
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
                    $result = HCCS_Internal_Messaging::send($conversation_id, $user_id, (string) wp_unslash($_POST['message_body'] ?? ''), isset($_FILES['internal_attachment']) ? $_FILES['internal_attachment'] : array());
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'sent'=>'1'), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'direct') {
                    $result = HCCS_Internal_Messaging::create_direct($user_id, absint($_POST['other_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group') {
                    $ids = array_map('absint', (array) ($_POST['participant_ids'] ?? array()));
                    $result = HCCS_Internal_Messaging::create_group($user_id, sanitize_text_field(wp_unslash($_POST['group_title'] ?? '')), $ids);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group_add') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::add_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
                } elseif ($action === 'group_remove') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::remove_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab','closed',home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a class="active" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if ($error !== '') echo '<div class="hccs-notice error">' . esc_html($error) . '</div>';
        if (isset($_GET['sent'])) echo '<div class="hccs-notice">' . esc_html__('Internal message sent.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['members_updated'])) echo '<div class="hccs-notice">' . esc_html__('Group membership updated.', 'helpcenter-communication-suite') . '</div>';
        echo '<section id="hccs-internal-notifications" class="hccs-panel hccs-internal-notifications"><h2>' . esc_html__('Unread internal notifications', 'helpcenter-communication-suite') . ' <span id="hccs-unread-total" class="hccs-unread-total">' . esc_html((string)count($notifications)) . '</span> <button type="button" id="hccs-enable-desktop-notifications" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button></h2>';
        if (!$notifications) echo '<p class="hccs-muted" id="hccs-notification-empty">' . esc_html__('You are all caught up.', 'helpcenter-communication-suite') . '</p>';
        echo '<ul id="hccs-notification-list">';
        foreach ($notifications as $notification) {
            $target_id = (int)$notification['conversation_id'];
            $label = $notification['conversation_type'] === 'group' ? $notification['title'] : self::direct_conversation_title($target_id, $user_id);
            $target_url = add_query_arg(array('tab'=>'internal','conversation'=>$target_id), home_url('/communication/agent/'));
            $preview = wp_trim_words((string)$notification['message_body'], 14);
            echo '<li><a href="' . esc_url($target_url) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($notification['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html($preview) . '</span><small>' . esc_html($notification['created_at']) . '</small></a></li>';
        }
        echo '</ul>';
        echo '</section>';
        $notification_api = array('history'=>rest_url('hccs/v1/agent/notification-history'),'read'=>rest_url('hccs/v1/agent/notification-read'),'preferences'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
        echo '<section class="hccs-panel hccs-notification-center" id="hccs-notification-center"><div class="hccs-notification-center-head"><div><h2>' . esc_html__('Notification settings & history', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Manage your internal alerts and review previous notifications.', 'helpcenter-communication-suite') . '</p></div><button type="button" class="hccs-button" id="hccs-notification-mark-all">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></div><div class="hccs-notification-preferences"><label><input type="checkbox" id="hccs-pref-in-app" checked> ' . esc_html__('Show in-app internal notifications', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" id="hccs-pref-desktop" checked> ' . esc_html__('Allow desktop notifications', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-pref-save">' . esc_html__('Save preferences', 'helpcenter-communication-suite') . '</button><span id="hccs-pref-status" role="status" aria-live="polite"></span></div><div class="hccs-notification-history-head"><h3>' . esc_html__('Notification history', 'helpcenter-communication-suite') . '</h3><span id="hccs-history-count" class="hccs-muted"></span></div><ol id="hccs-notification-history" class="hccs-history-list"><li class="hccs-muted">' . esc_html__('Loading notification history…', 'helpcenter-communication-suite') . '</li></ol><div class="hccs-history-pagination"><button type="button" class="hccs-button" id="hccs-history-prev" disabled>' . esc_html__('Previous', 'helpcenter-communication-suite') . '</button><span id="hccs-history-page" class="hccs-muted">1</span><button type="button" class="hccs-button" id="hccs-history-next" disabled>' . esc_html__('Next', 'helpcenter-communication-suite') . '</button></div></section>';
        echo '<script type="application/json" id="hccs-notification-center-config">' . wp_json_encode($notification_api) . '</script>';
        echo '<div class="hccs-internal-layout"><aside class="hccs-panel"><h2>' . esc_html__('Team conversations', 'helpcenter-communication-suite') . '</h2>';
        if (!$conversations) echo '<p class="hccs-muted">' . esc_html__('No internal conversations yet. Start a direct message below.', 'helpcenter-communication-suite') . '</p>';
        foreach ($conversations as $conversation) {
            $id = (int) $conversation['conversation_id'];
            $label = $conversation['conversation_type'] === 'group' ? $conversation['title'] : self::direct_conversation_title($id, $user_id);
            $url = add_query_arg(array('tab'=>'internal','conversation'=>$id), home_url('/communication/agent/'));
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
                echo '<section class="hccs-group-members"><strong>' . esc_html__('Group members', 'helpcenter-communication-suite') . '</strong><ul>';
                foreach ($members as $member) {
                    echo '<li><span>' . esc_html($member['display_name'] ?: $member['user_email']) . ($member['role'] === 'owner' ? ' · ' . esc_html__('Creator', 'helpcenter-communication-suite') : '') . '</span>';
                    if (HCCS_Authorization::can_manage_suite() && $member['role'] !== 'owner') {
                        echo '<form method="post">';
                        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                        echo '<input type="hidden" name="hccs_internal_action" value="group_remove"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="member_user_id" value="' . esc_attr((string)$member['user_id']) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</li>';
                }
                echo '</ul>';
                if (HCCS_Authorization::can_manage_suite()) {
                    $member_ids = array_map(static function($member) { return (int)$member['user_id']; }, $members);
                    echo '<form method="post" class="hccs-internal-form"><input type="hidden" name="hccs_internal_action" value="group_add"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<label>' . esc_html__('Add an agent', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
                    foreach ($agents as $agent) {
                        if (in_array((int)$agent->ID, $member_ids, true)) continue;
                        echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Add to group', 'helpcenter-communication-suite') . '</button></form>';
                }
                echo '</section>';
            }
            $last_message_id = $messages ? (int) end($messages)['message_id'] : 0;
            echo '<div class="hccs-message-list" id="hccs-message-list" data-last-message-id="' . esc_attr((string)$last_message_id) . '">';
            if (!$messages) echo '<p class="hccs-muted">' . esc_html__('No messages yet. Send the first message.', 'helpcenter-communication-suite') . '</p>';
            foreach ($messages as $message) {
                $mine = (int)$message['sender_user_id'] === $user_id;
                echo '<article class="hccs-message ' . ($mine ? 'mine' : '') . '"><small>' . esc_html($message['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['message_body'])) . '</div>';
                foreach (($message['attachments'] ?? array()) as $attachment) {
                    if ($attachment['scan_status'] === 'clean') {
                        $download = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/internal-attachments/' . (int)$attachment['attachment_id']));
                        echo '<p class="hccs-internal-attachment"><a href="' . esc_url($download) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int)$attachment['file_size'])) . '</small></p>';
                    } else {
                        echo '<p class="hccs-internal-attachment hccs-attachment-pending">' . esc_html($attachment['file_name']) . ' · ' . esc_html($attachment['scan_status'] === 'quarantined' ? __('Quarantined — download blocked', 'helpcenter-communication-suite') : __('Security scan pending — download blocked', 'helpcenter-communication-suite')) . '</p>';
                    }
                }
                echo '</article>';
            }
            echo '</div><form method="post" enctype="multipart/form-data" class="hccs-internal-compose">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<input type="hidden" name="hccs_internal_action" value="send"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><textarea name="message_body" rows="4" maxlength="20000" placeholder="' . esc_attr__('Write an internal message…', 'helpcenter-communication-suite') . '"></textarea><label class="hccs-internal-file-label">' . esc_html__('Attach a file (maximum 5 MB)', 'helpcenter-communication-suite') . '<input type="file" name="internal_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button class="hccs-button" type="submit">' . esc_html__('Send message', 'helpcenter-communication-suite') . '</button></form>';
        } else {
            echo '<h2>' . esc_html__('Internal messages', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select a conversation or start a direct message with another HelpCenter agent. Internal messages are visible only to conversation participants.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($conversation_error === '') {
            $config = array(
                'endpoint'=>rest_url('hccs/v1/agent/internal-updates'),
                'nonce'=>wp_create_nonce('wp_rest'),
                'conversationId'=>$conversation_id,
                'userId'=>$user_id,
                'lastMessageId'=>isset($last_message_id)?$last_message_id:0,
                'lastNotificationId'=>$notifications ? max(array_map(static function($item){return (int)$item['notification_id'];},$notifications)) : 0,
                'labels'=>array('former'=>__('Former user','helpcenter-communication-suite'),'pending'=>__('Security scan pending — download blocked','helpcenter-communication-suite'),'quarantined'=>__('Quarantined — download blocked','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-internal-live-config">' . wp_json_encode($config) . '</script>';
            $live_script = <<<'HCCSJS'
(function(){const cfgNode=document.getElementById("hccs-internal-live-config");if(!cfgNode)return;let cfg;try{cfg=JSON.parse(cfgNode.textContent)}catch(e){return}const list=document.getElementById("hccs-message-list"),noticeList=document.getElementById("hccs-notification-list"),total=document.getElementById("hccs-unread-total"),enable=document.getElementById("hccs-enable-desktop-notifications");let lastId=Number((list&&list.dataset.lastMessageId)||cfg.lastMessageId||0),lastNotice=Number(cfg.lastNotificationId||0),busy=false;const esc=(v)=>String(v==null?"":v);function appendMessage(m){const article=document.createElement("article");article.className="hccs-message"+(Number(m.sender_user_id)===Number(cfg.userId)?" mine":"");const meta=document.createElement("small");meta.textContent=esc(m.display_name||cfg.labels.former)+" · "+esc(m.created_at);article.appendChild(meta);const body=document.createElement("div");body.textContent=esc(m.message_body);article.appendChild(body);(m.attachments||[]).forEach(a=>{const p=document.createElement("p");p.className="hccs-internal-attachment";if(a.scan_status==="clean"){const link=document.createElement("a");link.textContent=esc(a.file_name);link.href=cfg.endpoint.replace(/agent\/internal-updates.*/,"agent/internal-attachments/"+Number(a.attachment_id))+"?_wpnonce="+encodeURIComponent(cfg.nonce);p.appendChild(link)}else{p.textContent=esc(a.file_name)+" · "+(a.scan_status==="quarantined"?cfg.labels.quarantined:cfg.labels.pending)}article.appendChild(p)});if(list)list.appendChild(article);}function renderNotices(items){if(!noticeList)return;noticeList.replaceChildren();const emptyNotice=document.getElementById("hccs-notification-empty");if(emptyNotice)emptyNotice.remove();items.forEach(n=>{const li=document.createElement("li"),a=document.createElement("a"),strong=document.createElement("strong"),span=document.createElement("span"),small=document.createElement("small");a.href=location.pathname+"?tab=internal&conversation="+Number(n.conversation_id);strong.textContent=esc(n.conversation_label||n.title||"Internal conversation");span.textContent=esc(n.display_name||cfg.labels.former)+": "+esc(n.message_body).slice(0,120);small.textContent=esc(n.created_at);a.append(strong,span,small);li.appendChild(a);noticeList.appendChild(li);const id=Number(n.notification_id);lastNotice=Math.max(lastNotice,id)})}async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("conversation_id",String(cfg.conversationId));url.searchParams.set("after_message_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(response.status===401||response.status===403)return;if(!response.ok)return;const data=await response.json();const wasAtBottom=list?list.scrollHeight-list.scrollTop-list.clientHeight<80:false;(data.messages||[]).forEach(m=>{appendMessage(m);lastId=Math.max(lastId,Number(m.message_id)||0)});if(list)list.dataset.lastMessageId=String(lastId);renderNotices(data.notifications||[]);if(total)total.textContent=String(data.unread_total||0);if(list&&(data.messages||[]).length){const empty=list.querySelector(".hccs-muted");if(empty)empty.remove();if(wasAtBottom)list.scrollTop=list.scrollHeight}}catch(e){}finally{busy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled": "Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,7000)})();
HCCSJS;
            echo '<script>' . $live_script . '</script>';
        }
        $notification_center_script = <<<'HCCSNOTICES'
(function(){const node=document.getElementById("hccs-notification-center-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}const byId=id=>document.getElementById(id),historyList=byId("hccs-notification-history"),count=byId("hccs-history-count"),pageLabel=byId("hccs-history-page"),prev=byId("hccs-history-prev"),next=byId("hccs-history-next"),inApp=byId("hccs-pref-in-app"),desktop=byId("hccs-pref-desktop"),status=byId("hccs-pref-status");let page=1,pages=1,busy=false;const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};function request(url,options){return fetch(url,Object.assign({credentials:"same-origin",headers},options||{}))}function setText(el,value){if(el)el.textContent=value==null?"":String(value)}async function loadPreferences(){try{const r=await request(cfg.preferences);if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app}catch(e){setText(status,"Could not load preferences.")}}async function savePreferences(){const button=byId("hccs-pref-save");button.disabled=true;setText(status,"Saving…");try{const r=await request(cfg.preferences,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({internal_in_app:inApp.checked,desktop:desktop.checked})});if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app;setText(status,"Preferences saved. Refresh the workspace for desktop alert changes to take effect.")}catch(e){setText(status,"Could not save preferences. Please retry.")}finally{button.disabled=false}}function render(items){historyList.replaceChildren();if(!items.length){const li=document.createElement("li");li.className="hccs-muted";li.textContent="No notification history yet.";historyList.appendChild(li);return}items.forEach(item=>{const li=document.createElement("li");li.className="hccs-history-item"+(Number(item.is_read)?" read":" unread");const top=document.createElement("div"),strong=document.createElement("strong"),state=document.createElement("span"),preview=document.createElement("p"),meta=document.createElement("small"),link=document.createElement("a");strong.textContent=item.conversation_label||item.title||"Internal conversation";state.textContent=Number(item.is_read)?"Read":"Unread";state.className="hccs-history-state";top.append(strong,state);preview.textContent=(item.display_name||"Teammate")+": "+String(item.message_body||"").slice(0,180);meta.textContent=item.created_at||"";link.href=location.pathname+"?tab=internal&conversation="+Number(item.conversation_id);link.textContent="Open conversation";li.append(top,preview,meta,link);historyList.appendChild(li)})}async function loadHistory(target){if(busy)return;busy=true;historyList.textContent="Loading…";try{const url=new URL(cfg.history,location.href);url.searchParams.set("page",String(target));url.searchParams.set("per_page","20");const r=await request(url.toString());if(!r.ok)throw new Error();const data=await r.json();page=Number(data.page)||target;pages=Number(data.pages)||1;render(data.items||[]);setText(count,(Number(data.total)||0)+" notifications");setText(pageLabel,"Page "+page+" of "+Math.max(1,pages));prev.disabled=page<=1;next.disabled=page>=pages}catch(e){historyList.textContent="Notification history could not be loaded. Refresh to retry."}finally{busy=false}}async function markAll(){const button=byId("hccs-notification-mark-all");button.disabled=true;try{const r=await request(cfg.read,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!r.ok)throw new Error();await loadHistory(page);const badge=byId("hccs-unread-total");if(badge)badge.textContent="0";const list=byId("hccs-notification-list");if(list)list.textContent="You are all caught up.";setText(status,"All notifications marked as read.")}catch(e){setText(status,"Could not mark notifications as read.")}finally{button.disabled=false}}byId("hccs-pref-save").addEventListener("click",savePreferences);byId("hccs-notification-mark-all").addEventListener("click",markAll);prev.addEventListener("click",()=>loadHistory(page-1));next.addEventListener("click",()=>loadHistory(page+1));loadPreferences();loadHistory(1)})();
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

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span>';
        if ($area === 'agent') {
            echo '<span id="hccs-live-presence" class="hccs-live-presence" aria-live="polite"><i></i>' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span><a class="hccs-header-alerts" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal alerts', 'helpcenter-communication-suite') . ' <b id="hccs-header-unread">0</b></a><button type="button" id="hccs-header-enable-alerts" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
        }
        echo '<a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
        if ($area === 'agent') {
            $config = array('presenceEndpoint'=>rest_url('hccs/v1/agent/presence-heartbeat'),'updatesEndpoint'=>rest_url('hccs/v1/agent/internal-updates'),'preferencesEndpoint'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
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
            .hccs-presence-panel{margin-top:0}.hccs-presence-panel .hccs-form{grid-template-columns:minmax(200px,1fr) minmax(200px,1fr) auto;align-items:end}.hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-route-form{display:grid;grid-template-columns:minmax(180px,1.4fr) minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;padding:12px 0;border-bottom:1px solid #edf1f6}.hccs-route-form select,.hccs-member-form select,.hccs-capacity-label input{height:42px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;background:#fff;font:inherit;min-width:0}.hccs-capacity-label{display:flex;align-items:center;gap:8px;font-size:13px}.hccs-capacity-label input{width:76px;height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 8px}.hccs-route-form small{display:block;color:#64748b;margin-top:3px}.hccs-member-form{margin-top:18px;padding-top:16px;border-top:1px solid #edf1f6}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer}@media(max-width:760px){.hccs-route-form{grid-template-columns:1fr}.hccs-route-form button{justify-self:start}}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-notification-center{margin-top:18px}.hccs-notification-center-head,.hccs-notification-history-head,.hccs-history-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px}.hccs-notification-center-head h2,.hccs-notification-history-head h3{margin:0}.hccs-notification-preferences{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 0;border-top:1px solid #edf1f6;border-bottom:1px solid #edf1f6;margin:16px 0}.hccs-notification-preferences label{display:flex;align-items:center;gap:7px;font-size:13px;color:#40516b}.hccs-notification-preferences input{accent-color:#175cd3}.hccs-notification-preferences #hccs-pref-status{font-size:12px;color:#64748b}.hccs-notification-history-head{margin:8px 0}.hccs-history-list{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-history-item{padding:13px;border:1px solid #e5ebf3;border-radius:9px}.hccs-history-item>div{display:flex;justify-content:space-between;gap:12px}.hccs-history-item p{margin:7px 0;color:#53647a;overflow-wrap:anywhere}.hccs-history-item small{display:block;color:#7a8798;margin-bottom:5px}.hccs-history-item a{font-size:12px;color:#175cd3;text-decoration:none}.hccs-history-state{font-size:11px;color:#64748b}.hccs-history-item.unread{border-left:3px solid #175cd3}.hccs-history-pagination{justify-content:flex-end;margin-top:14px}.hccs-history-pagination .hccs-button{padding:8px 12px;font-size:12px}.hccs-history-pagination button:disabled{opacity:.45;cursor:not-allowed}.hccs-internal-notifications{margin-top:0;margin-bottom:20px;padding:18px 22px}.hccs-internal-notifications h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}.hccs-unread-total{display:inline-flex;align-items:center;justify-content:center;min-width:23px;height:23px;padding:0 7px;border-radius:20px;background:#eaf2ff;color:#175cd3;font-size:12px}.hccs-internal-notifications ul{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-internal-notifications li a{display:grid;gap:3px;padding:10px 12px;border:1px solid #e6edf6;border-radius:9px;text-decoration:none;color:#26364d}.hccs-internal-notifications li a:hover{background:#f7faff}.hccs-internal-notifications li span,.hccs-internal-notifications li small{color:#64748b;font-size:12px}.hccs-internal-layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:18px;align-items:start}.hccs-internal-row{display:block;padding:12px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-internal-row.active{background:#eef4ff;border-radius:8px;padding-left:10px}.hccs-internal-row strong,.hccs-internal-row span,.hccs-internal-row small{display:block}.hccs-internal-row span{margin:5px 0;color:#65748a;font-size:13px}.hccs-internal-row small{font-size:11px;color:#7a8798}.hccs-unread{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;border-radius:12px;background:#175cd3;color:#fff;font-size:11px;font-style:normal;margin-left:6px}.hccs-internal-form{display:grid;gap:9px;margin:10px 0 20px}.hccs-internal-form input,.hccs-internal-form select,.hccs-internal-compose textarea,.hccs-internal-file-label input{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit}.hccs-internal-file-label{display:grid;gap:6px;color:#65748a;font-size:12px}.hccs-internal-attachment{margin:8px 0 0;padding:8px 10px;border:1px solid #e1e8f2;border-radius:8px;background:#fff;font-size:13px}.hccs-internal-attachment a{color:#175cd3;text-decoration:none}.hccs-attachment-pending{color:#8a4b08}.hccs-internal-detail{min-height:460px}.hccs-group-members{padding:14px;margin:0 0 16px;border:1px solid #e1e8f2;border-radius:10px;background:#fafcff}.hccs-group-members ul{list-style:none;padding:0;margin:8px 0}.hccs-group-members li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf1f6}.hccs-group-members li:last-child{border-bottom:0}.hccs-group-members .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-members label{display:grid;gap:6px;font-size:13px}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer;font:inherit;font-size:13px}.hccs-internal-compose{display:grid;gap:10px}.hccs-internal-compose button{justify-self:end}.hccs-message.mine{background:#f0f6ff;border-color:#d7e5ff}@media(max-width:760px){.hccs-internal-layout{grid-template-columns:1fr}}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-attachments{margin-top:12px;padding-top:10px;border-top:1px solid #edf1f6}.hccs-attachments ul{margin:7px 0 0;padding-left:20px}.hccs-attachments li{margin:5px 0}.hccs-attachments a{color:#175cd3;text-decoration:none}.hccs-attachments small{color:#7a8798}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-presence-panel .hccs-form{grid-template-columns:1fr}.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}


            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}
, 'index.php?hccs_portal=admin-login', 'top');
        add_rewrite_rule('^communication/admin/?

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
                wp_safe_redirect(home_url('/communication/agent/'));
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
            if (HCCS_Authorization::can_manage_suite($user)) return home_url('/communication/admin/');
            if (HCCS_Authorization::can_access_agent_workspace($user)) return home_url('/communication/agent/');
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
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $login = home_url('/communication/' . $area . '/login/');
        if (!is_user_logged_in()) {
            wp_safe_redirect($login);
            exit;
        }
        if (!$authorized) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area);
        exit;
    }

    private static function login_page(string $area): void {
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && $authorized) {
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
            } elseif (!($area === 'admin' ? HCCS_Authorization::can_manage_suite($user) : HCCS_Authorization::can_access_agent_workspace($user))) {
                wp_logout();
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                wp_safe_redirect(home_url('/communication/' . $area . '/'));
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
        if (!in_array($view, array('overview', 'inboxes', 'teams'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!HCCS_Authorization::can_manage_suite()) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $action = sanitize_key(wp_unslash($_POST['hccs_portal_action']));
            if ($action === 'create_inbox') {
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
                    $result = HCCS_Teams::save_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0), !empty($_POST['is_manager']), !empty($_POST['is_eligible']));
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
                } elseif ($action === 'create_pool') {
                    $result = HCCS_Teams::create_pool(array('pool_name' => wp_unslash($_POST['pool_name'] ?? ''), 'pool_key' => wp_unslash($_POST['pool_key'] ?? '')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The named agent pool has been created.', 'helpcenter-communication-suite');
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/admin/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'teams' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'teams', home_url('/communication/admin/'))) . '">' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</a></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } elseif ($view === 'teams') {
            self::admin_teams_screen();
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

    private static function admin_teams_screen(): void {
        $teams = HCCS_Teams::all();
        $pools = HCCS_Teams::all_pools();
        $agents = HCCS_Teams::eligible_agents();
        $presence_by_user = array();
        foreach (HCCS_Teams::agent_presence() as $presence_row) $presence_by_user[(int)$presence_row['user_id']] = $presence_row;
        $inboxes = HCCS_Inboxes::all();
        $routes = array();
        foreach (HCCS_Teams::routes() as $route) $routes[(int) $route['inbox_id']] = $route;

        echo '<h1>' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Build email-handling teams from existing HelpCenter support-agent accounts. These memberships and inbox routes affect Communication Suite email only; HCK ticket assignments and roles are not changed.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Create an email team', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" placeholder="Customer Support" required></label><button class="hccs-button" type="submit">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox routing', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Choose which email team receives each inbox, use a shared agent pool, or keep assignment manual. Saving a route changes only future routing configuration; it does not move existing threads.', 'helpcenter-communication-suite') . '</p>';
        if (!$inboxes) echo '<p class="hccs-muted">' . esc_html__('Register an inbox before configuring its route.', 'helpcenter-communication-suite') . '</p>';
        foreach ($inboxes as $inbox) {
            $iid = (int) $inbox['inbox_id'];
            $route = $routes[$iid] ?? array('route_mode' => $inbox['routing_mode'], 'team_id' => 0, 'pool_key' => '');
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_inbox_route"><input type="hidden" name="inbox_id" value="' . esc_attr((string) $iid) . '"><strong>' . esc_html($inbox['email_address']) . '</strong><select name="route_mode"><option value="team" ' . selected($route['route_mode'], 'team', false) . '>' . esc_html__('Specific team', 'helpcenter-communication-suite') . '</option><option value="pool" ' . selected($route['route_mode'], 'pool', false) . '>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool" ' . selected($route['route_mode'], 'shared_pool', false) . '>' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual" ' . selected($route['route_mode'], 'manual', false) . '>' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select><select name="team_id"><option value="0">' . esc_html__('Select team', 'helpcenter-communication-suite') . '</option>';
            foreach ($teams as $team) echo '<option value="' . esc_attr((string) $team['team_id']) . '" ' . selected((int) ($route['team_id'] ?? 0), (int) $team['team_id'], false) . '>' . esc_html($team['team_name']) . '</option>';
            echo '</select><select name="pool_key"><option value="">' . esc_html__('Select named pool', 'helpcenter-communication-suite') . '</option>';
            foreach ($pools as $pool) echo '<option value="' . esc_attr($pool['pool_key']) . '" ' . selected((string) ($route['pool_key'] ?? ''), (string) $pool['pool_key'], false) . '>' . esc_html($pool['pool_name']) . '</option>';
            echo '</select><button class="hccs-button" type="submit">' . esc_html__('Save route', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create a named agent pool', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_pool"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required placeholder="General Support"></label><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '<input name="pool_key" type="text" maxlength="90" placeholder="general-support"></label><button class="hccs-button" type="submit">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<h2>' . esc_html__('Named agent pools', 'helpcenter-communication-suite') . '</h2>';
        if (!$pools) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No named pools have been created.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($pools as $pool) {
            echo '<section class="hccs-panel"><h3>' . esc_html($pool['pool_name']) . '</h3><p class="hccs-muted">' . esc_html($pool['pool_key']) . ' · ' . sprintf(esc_html__('%d members', 'helpcenter-communication-suite'), (int) $pool['member_count']) . '</p>';
            if (!empty($pool['members'])) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
                foreach ($pool['members'] as $member) {
                    echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="remove_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><label class="hccs-checks"><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Add / update pool member', 'helpcenter-communication-suite') . '</button></form></section>';
        }

        echo '<section class="hccs-panel"><h2>' . esc_html__('Agent email availability & capacity', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Only agents marked Available can receive automatic email assignments. Away and Unavailable agents are excluded. Capacity counts open and pending email threads across all inboxes; HCK ticket workload is not included.', 'helpcenter-communication-suite') . '</p>';
        foreach (HCCS_Teams::agent_presence() as $agent_presence) {
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_agent_presence"><input type="hidden" name="user_id" value="' . esc_attr((string) $agent_presence['user_id']) . '"><div><strong>' . esc_html($agent_presence['display_name']) . '</strong><small>' . esc_html($agent_presence['user_email']) . '</small></div><select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select><label class="hccs-capacity-label">' . esc_html__('Max open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<h2>' . esc_html__('Email teams', 'helpcenter-communication-suite') . '</h2>';
        if (!$teams) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No email teams have been created yet.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($teams as $team) {
            echo '<section class="hccs-panel"><h3>' . esc_html($team['team_name']) . '</h3><p class="hccs-muted">' . sprintf(esc_html__('%1$d agents · %2$d team managers', 'helpcenter-communication-suite'), (int) $team['member_count'], (int) $team['manager_count']) . '</p>';
            echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Workspace presence', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Team role', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
            foreach ($team['members'] as $member) {
                        $agent_presence = $presence_by_user[(int)$member['user_id']] ?? array('online'=>false,'availability_status'=>'unavailable','last_seen_at'=>null);
                $workspace_state = !empty($agent_presence['online']) ? __('Online', 'helpcenter-communication-suite') : __('Offline', 'helpcenter-communication-suite');
                $availability_label = ucfirst((string)$agent_presence['availability_status']);
                echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><span class="hccs-presence-pill ' . (!empty($agent_presence['online']) ? 'online' : 'offline') . '">' . esc_html($workspace_state) . '</span>' . (!empty($agent_presence['last_seen_at']) ? '<small> · ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $agent_presence['last_seen_at'], true)) . '</small>' : '') . '</td><td>' . esc_html($availability_label) . '</td><td>' . (!empty($member['is_manager']) ? esc_html__('Manager', 'helpcenter-communication-suite') : esc_html__('Agent', 'helpcenter-communication-suite')) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="remove_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
            }
            if (!$team['members']) echo '<tr><td colspan="7">' . esc_html__('No agents have been added to this team.', 'helpcenter-communication-suite') . '</td></tr>';
            echo '</tbody></table></div>';
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="is_manager" value="1"> ' . esc_html__('Team manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add / update agent', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        if (!$agents) echo '<p class="hccs-muted">' . esc_html__('No existing HelpCenter support-agent accounts were found. Create or authorize agents in HelpCenter first; this plugin will not create WordPress users or roles.', 'helpcenter-communication-suite') . '</p>';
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

    private static function agent_workspace(): void {
        $user_id = get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if (!in_array($tab, array('assigned', 'closed', 'internal'), true)) $tab = 'assigned';
        if ($tab === 'internal') {
            self::internal_chat_workspace($user_id);
            return;
        }
        $thread_id = absint($_GET['thread'] ?? 0);
        $presence_notice = '';
        $presence_error = '';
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
                    wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'presence' => 'saved'), home_url('/communication/agent/')));
                    exit;
                }
            }
        }
        $agent_presence = HCCS_Teams::get_agent_presence($user_id);
        $rows = HCCS_Threads::for_agent($user_id, $tab);
        $thread = null;
        $thread_messages = array();
        $thread_error = '';

        if ($thread_id) {
            $detail = HCCS_Threads::get_for_agent($thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = $detail['thread'];
                $thread_messages = $detail['messages'];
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
                    } else {
                        wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'reply' => 'queued'), home_url('/communication/agent/')));
                        exit;
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab', 'internal', home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if (isset($_GET['presence']) && sanitize_key(wp_unslash($_GET['presence'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('Your email availability has been updated.', 'helpcenter-communication-suite') . '</div>';
        if ($presence_error !== '') echo '<div class="hccs-notice error">' . esc_html($presence_error) . '</div>';
        echo '<section class="hccs-panel hccs-presence-panel"><form method="post" class="hccs-form"><input type="hidden" name="hccs_agent_presence" value="1">';
        wp_nonce_field('hccs_agent_presence_' . $user_id, 'hccs_presence_nonce');
        echo '<label>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '<select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available for email', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Maximum open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('This setting controls new Communication Suite email assignments only. It does not change your HCK ticket availability or existing assignments.', 'helpcenter-communication-suite') . '</p></section>';
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'queued') echo '<div class="hccs-notice">' . esc_html__('Your reply was saved in the WordPress delivery queue.', 'helpcenter-communication-suite') . '</div>';
        echo '<div class="hccs-agent-layout"><section class="hccs-panel"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        if (!$rows) echo '<p class="hccs-muted">' . esc_html__('No conversations are currently listed in this view.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['thread_id']);
            $url = add_query_arg(array('tab' => $tab, 'thread' => $id), home_url('/communication/agent/'));
            $customer = $row['customer_name'] ?: $row['customer_email'];
            echo '<a class="hccs-thread-row" href="' . esc_url($url) . '"><strong>' . esc_html($customer) . '</strong><span>' . esc_html($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html($row['priority']) . ' · ' . esc_html($row['status']) . '</small></a>';
        }
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($tab === 'closed' ? add_query_arg('tab', 'closed', home_url('/communication/agent/')) : home_url('/communication/agent/')) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html($thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</h2><p class="hccs-muted">' . esc_html($thread['customer_name'] ?: $thread['customer_email']) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html($thread['inbox_email']) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                echo '<article class="hccs-message"><small>' . esc_html($message['sender_email']) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div>';
                if (!empty($message['attachments'])) {
                    echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                    foreach ($message['attachments'] as $attachment) {
                        $attachment_id = absint($attachment['attachment_id']);
                        if ($attachment['scan_status'] === 'clean') {
                            $download_url = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/attachments/' . $attachment_id));
                            echo '<li><a href="' . esc_url($download_url) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int) $attachment['file_size'])) . '</small></li>';
                        } elseif ($attachment['scan_status'] === 'quarantined') {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Quarantined — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        } else {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Security scan pending — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        }
                    }
                    echo '</ul></div>';
                }
                echo '</article>';
            }
            echo '</div>';
            if ($tab !== 'closed' && !empty($thread['sending_enabled']) && $thread['reply_policy'] === 'allowed') {
                echo '<form class="hccs-reply-form" method="post" enctype="multipart/form-data">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea name="reply_text" rows="5" maxlength="200000"></textarea></label><label>' . esc_html__('Attach a file (PDF, image, TXT, CSV, DOC/DOCX, XLS/XLSX; max 10 MB)', 'helpcenter-communication-suite') . '<input type="file" name="reply_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button type="submit" name="hccs_agent_reply" value="1">' . esc_html__('Queue reply', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('Replies and attachments are stored in WordPress. Attachments are sent only after a trusted scanner marks them clean and SMTP2GO is configured.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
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
                    $result = HCCS_Internal_Messaging::send($conversation_id, $user_id, (string) wp_unslash($_POST['message_body'] ?? ''), isset($_FILES['internal_attachment']) ? $_FILES['internal_attachment'] : array());
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'sent'=>'1'), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'direct') {
                    $result = HCCS_Internal_Messaging::create_direct($user_id, absint($_POST['other_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group') {
                    $ids = array_map('absint', (array) ($_POST['participant_ids'] ?? array()));
                    $result = HCCS_Internal_Messaging::create_group($user_id, sanitize_text_field(wp_unslash($_POST['group_title'] ?? '')), $ids);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group_add') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::add_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
                } elseif ($action === 'group_remove') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::remove_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab','closed',home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a class="active" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if ($error !== '') echo '<div class="hccs-notice error">' . esc_html($error) . '</div>';
        if (isset($_GET['sent'])) echo '<div class="hccs-notice">' . esc_html__('Internal message sent.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['members_updated'])) echo '<div class="hccs-notice">' . esc_html__('Group membership updated.', 'helpcenter-communication-suite') . '</div>';
        echo '<section id="hccs-internal-notifications" class="hccs-panel hccs-internal-notifications"><h2>' . esc_html__('Unread internal notifications', 'helpcenter-communication-suite') . ' <span id="hccs-unread-total" class="hccs-unread-total">' . esc_html((string)count($notifications)) . '</span> <button type="button" id="hccs-enable-desktop-notifications" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button></h2>';
        if (!$notifications) echo '<p class="hccs-muted" id="hccs-notification-empty">' . esc_html__('You are all caught up.', 'helpcenter-communication-suite') . '</p>';
        echo '<ul id="hccs-notification-list">';
        foreach ($notifications as $notification) {
            $target_id = (int)$notification['conversation_id'];
            $label = $notification['conversation_type'] === 'group' ? $notification['title'] : self::direct_conversation_title($target_id, $user_id);
            $target_url = add_query_arg(array('tab'=>'internal','conversation'=>$target_id), home_url('/communication/agent/'));
            $preview = wp_trim_words((string)$notification['message_body'], 14);
            echo '<li><a href="' . esc_url($target_url) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($notification['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html($preview) . '</span><small>' . esc_html($notification['created_at']) . '</small></a></li>';
        }
        echo '</ul>';
        echo '</section>';
        $notification_api = array('history'=>rest_url('hccs/v1/agent/notification-history'),'read'=>rest_url('hccs/v1/agent/notification-read'),'preferences'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
        echo '<section class="hccs-panel hccs-notification-center" id="hccs-notification-center"><div class="hccs-notification-center-head"><div><h2>' . esc_html__('Notification settings & history', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Manage your internal alerts and review previous notifications.', 'helpcenter-communication-suite') . '</p></div><button type="button" class="hccs-button" id="hccs-notification-mark-all">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></div><div class="hccs-notification-preferences"><label><input type="checkbox" id="hccs-pref-in-app" checked> ' . esc_html__('Show in-app internal notifications', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" id="hccs-pref-desktop" checked> ' . esc_html__('Allow desktop notifications', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-pref-save">' . esc_html__('Save preferences', 'helpcenter-communication-suite') . '</button><span id="hccs-pref-status" role="status" aria-live="polite"></span></div><div class="hccs-notification-history-head"><h3>' . esc_html__('Notification history', 'helpcenter-communication-suite') . '</h3><span id="hccs-history-count" class="hccs-muted"></span></div><ol id="hccs-notification-history" class="hccs-history-list"><li class="hccs-muted">' . esc_html__('Loading notification history…', 'helpcenter-communication-suite') . '</li></ol><div class="hccs-history-pagination"><button type="button" class="hccs-button" id="hccs-history-prev" disabled>' . esc_html__('Previous', 'helpcenter-communication-suite') . '</button><span id="hccs-history-page" class="hccs-muted">1</span><button type="button" class="hccs-button" id="hccs-history-next" disabled>' . esc_html__('Next', 'helpcenter-communication-suite') . '</button></div></section>';
        echo '<script type="application/json" id="hccs-notification-center-config">' . wp_json_encode($notification_api) . '</script>';
        echo '<div class="hccs-internal-layout"><aside class="hccs-panel"><h2>' . esc_html__('Team conversations', 'helpcenter-communication-suite') . '</h2>';
        if (!$conversations) echo '<p class="hccs-muted">' . esc_html__('No internal conversations yet. Start a direct message below.', 'helpcenter-communication-suite') . '</p>';
        foreach ($conversations as $conversation) {
            $id = (int) $conversation['conversation_id'];
            $label = $conversation['conversation_type'] === 'group' ? $conversation['title'] : self::direct_conversation_title($id, $user_id);
            $url = add_query_arg(array('tab'=>'internal','conversation'=>$id), home_url('/communication/agent/'));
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
                echo '<section class="hccs-group-members"><strong>' . esc_html__('Group members', 'helpcenter-communication-suite') . '</strong><ul>';
                foreach ($members as $member) {
                    echo '<li><span>' . esc_html($member['display_name'] ?: $member['user_email']) . ($member['role'] === 'owner' ? ' · ' . esc_html__('Creator', 'helpcenter-communication-suite') : '') . '</span>';
                    if (HCCS_Authorization::can_manage_suite() && $member['role'] !== 'owner') {
                        echo '<form method="post">';
                        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                        echo '<input type="hidden" name="hccs_internal_action" value="group_remove"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="member_user_id" value="' . esc_attr((string)$member['user_id']) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</li>';
                }
                echo '</ul>';
                if (HCCS_Authorization::can_manage_suite()) {
                    $member_ids = array_map(static function($member) { return (int)$member['user_id']; }, $members);
                    echo '<form method="post" class="hccs-internal-form"><input type="hidden" name="hccs_internal_action" value="group_add"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<label>' . esc_html__('Add an agent', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
                    foreach ($agents as $agent) {
                        if (in_array((int)$agent->ID, $member_ids, true)) continue;
                        echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Add to group', 'helpcenter-communication-suite') . '</button></form>';
                }
                echo '</section>';
            }
            $last_message_id = $messages ? (int) end($messages)['message_id'] : 0;
            echo '<div class="hccs-message-list" id="hccs-message-list" data-last-message-id="' . esc_attr((string)$last_message_id) . '">';
            if (!$messages) echo '<p class="hccs-muted">' . esc_html__('No messages yet. Send the first message.', 'helpcenter-communication-suite') . '</p>';
            foreach ($messages as $message) {
                $mine = (int)$message['sender_user_id'] === $user_id;
                echo '<article class="hccs-message ' . ($mine ? 'mine' : '') . '"><small>' . esc_html($message['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['message_body'])) . '</div>';
                foreach (($message['attachments'] ?? array()) as $attachment) {
                    if ($attachment['scan_status'] === 'clean') {
                        $download = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/internal-attachments/' . (int)$attachment['attachment_id']));
                        echo '<p class="hccs-internal-attachment"><a href="' . esc_url($download) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int)$attachment['file_size'])) . '</small></p>';
                    } else {
                        echo '<p class="hccs-internal-attachment hccs-attachment-pending">' . esc_html($attachment['file_name']) . ' · ' . esc_html($attachment['scan_status'] === 'quarantined' ? __('Quarantined — download blocked', 'helpcenter-communication-suite') : __('Security scan pending — download blocked', 'helpcenter-communication-suite')) . '</p>';
                    }
                }
                echo '</article>';
            }
            echo '</div><form method="post" enctype="multipart/form-data" class="hccs-internal-compose">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<input type="hidden" name="hccs_internal_action" value="send"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><textarea name="message_body" rows="4" maxlength="20000" placeholder="' . esc_attr__('Write an internal message…', 'helpcenter-communication-suite') . '"></textarea><label class="hccs-internal-file-label">' . esc_html__('Attach a file (maximum 5 MB)', 'helpcenter-communication-suite') . '<input type="file" name="internal_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button class="hccs-button" type="submit">' . esc_html__('Send message', 'helpcenter-communication-suite') . '</button></form>';
        } else {
            echo '<h2>' . esc_html__('Internal messages', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select a conversation or start a direct message with another HelpCenter agent. Internal messages are visible only to conversation participants.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($conversation_error === '') {
            $config = array(
                'endpoint'=>rest_url('hccs/v1/agent/internal-updates'),
                'nonce'=>wp_create_nonce('wp_rest'),
                'conversationId'=>$conversation_id,
                'userId'=>$user_id,
                'lastMessageId'=>isset($last_message_id)?$last_message_id:0,
                'lastNotificationId'=>$notifications ? max(array_map(static function($item){return (int)$item['notification_id'];},$notifications)) : 0,
                'labels'=>array('former'=>__('Former user','helpcenter-communication-suite'),'pending'=>__('Security scan pending — download blocked','helpcenter-communication-suite'),'quarantined'=>__('Quarantined — download blocked','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-internal-live-config">' . wp_json_encode($config) . '</script>';
            $live_script = <<<'HCCSJS'
(function(){const cfgNode=document.getElementById("hccs-internal-live-config");if(!cfgNode)return;let cfg;try{cfg=JSON.parse(cfgNode.textContent)}catch(e){return}const list=document.getElementById("hccs-message-list"),noticeList=document.getElementById("hccs-notification-list"),total=document.getElementById("hccs-unread-total"),enable=document.getElementById("hccs-enable-desktop-notifications");let lastId=Number((list&&list.dataset.lastMessageId)||cfg.lastMessageId||0),lastNotice=Number(cfg.lastNotificationId||0),busy=false;const esc=(v)=>String(v==null?"":v);function appendMessage(m){const article=document.createElement("article");article.className="hccs-message"+(Number(m.sender_user_id)===Number(cfg.userId)?" mine":"");const meta=document.createElement("small");meta.textContent=esc(m.display_name||cfg.labels.former)+" · "+esc(m.created_at);article.appendChild(meta);const body=document.createElement("div");body.textContent=esc(m.message_body);article.appendChild(body);(m.attachments||[]).forEach(a=>{const p=document.createElement("p");p.className="hccs-internal-attachment";if(a.scan_status==="clean"){const link=document.createElement("a");link.textContent=esc(a.file_name);link.href=cfg.endpoint.replace(/agent\/internal-updates.*/,"agent/internal-attachments/"+Number(a.attachment_id))+"?_wpnonce="+encodeURIComponent(cfg.nonce);p.appendChild(link)}else{p.textContent=esc(a.file_name)+" · "+(a.scan_status==="quarantined"?cfg.labels.quarantined:cfg.labels.pending)}article.appendChild(p)});if(list)list.appendChild(article);}function renderNotices(items){if(!noticeList)return;noticeList.replaceChildren();const emptyNotice=document.getElementById("hccs-notification-empty");if(emptyNotice)emptyNotice.remove();items.forEach(n=>{const li=document.createElement("li"),a=document.createElement("a"),strong=document.createElement("strong"),span=document.createElement("span"),small=document.createElement("small");a.href=location.pathname+"?tab=internal&conversation="+Number(n.conversation_id);strong.textContent=esc(n.conversation_label||n.title||"Internal conversation");span.textContent=esc(n.display_name||cfg.labels.former)+": "+esc(n.message_body).slice(0,120);small.textContent=esc(n.created_at);a.append(strong,span,small);li.appendChild(a);noticeList.appendChild(li);const id=Number(n.notification_id);lastNotice=Math.max(lastNotice,id)})}async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("conversation_id",String(cfg.conversationId));url.searchParams.set("after_message_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(response.status===401||response.status===403)return;if(!response.ok)return;const data=await response.json();const wasAtBottom=list?list.scrollHeight-list.scrollTop-list.clientHeight<80:false;(data.messages||[]).forEach(m=>{appendMessage(m);lastId=Math.max(lastId,Number(m.message_id)||0)});if(list)list.dataset.lastMessageId=String(lastId);renderNotices(data.notifications||[]);if(total)total.textContent=String(data.unread_total||0);if(list&&(data.messages||[]).length){const empty=list.querySelector(".hccs-muted");if(empty)empty.remove();if(wasAtBottom)list.scrollTop=list.scrollHeight}}catch(e){}finally{busy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled": "Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,7000)})();
HCCSJS;
            echo '<script>' . $live_script . '</script>';
        }
        $notification_center_script = <<<'HCCSNOTICES'
(function(){const node=document.getElementById("hccs-notification-center-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}const byId=id=>document.getElementById(id),historyList=byId("hccs-notification-history"),count=byId("hccs-history-count"),pageLabel=byId("hccs-history-page"),prev=byId("hccs-history-prev"),next=byId("hccs-history-next"),inApp=byId("hccs-pref-in-app"),desktop=byId("hccs-pref-desktop"),status=byId("hccs-pref-status");let page=1,pages=1,busy=false;const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};function request(url,options){return fetch(url,Object.assign({credentials:"same-origin",headers},options||{}))}function setText(el,value){if(el)el.textContent=value==null?"":String(value)}async function loadPreferences(){try{const r=await request(cfg.preferences);if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app}catch(e){setText(status,"Could not load preferences.")}}async function savePreferences(){const button=byId("hccs-pref-save");button.disabled=true;setText(status,"Saving…");try{const r=await request(cfg.preferences,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({internal_in_app:inApp.checked,desktop:desktop.checked})});if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app;setText(status,"Preferences saved. Refresh the workspace for desktop alert changes to take effect.")}catch(e){setText(status,"Could not save preferences. Please retry.")}finally{button.disabled=false}}function render(items){historyList.replaceChildren();if(!items.length){const li=document.createElement("li");li.className="hccs-muted";li.textContent="No notification history yet.";historyList.appendChild(li);return}items.forEach(item=>{const li=document.createElement("li");li.className="hccs-history-item"+(Number(item.is_read)?" read":" unread");const top=document.createElement("div"),strong=document.createElement("strong"),state=document.createElement("span"),preview=document.createElement("p"),meta=document.createElement("small"),link=document.createElement("a");strong.textContent=item.conversation_label||item.title||"Internal conversation";state.textContent=Number(item.is_read)?"Read":"Unread";state.className="hccs-history-state";top.append(strong,state);preview.textContent=(item.display_name||"Teammate")+": "+String(item.message_body||"").slice(0,180);meta.textContent=item.created_at||"";link.href=location.pathname+"?tab=internal&conversation="+Number(item.conversation_id);link.textContent="Open conversation";li.append(top,preview,meta,link);historyList.appendChild(li)})}async function loadHistory(target){if(busy)return;busy=true;historyList.textContent="Loading…";try{const url=new URL(cfg.history,location.href);url.searchParams.set("page",String(target));url.searchParams.set("per_page","20");const r=await request(url.toString());if(!r.ok)throw new Error();const data=await r.json();page=Number(data.page)||target;pages=Number(data.pages)||1;render(data.items||[]);setText(count,(Number(data.total)||0)+" notifications");setText(pageLabel,"Page "+page+" of "+Math.max(1,pages));prev.disabled=page<=1;next.disabled=page>=pages}catch(e){historyList.textContent="Notification history could not be loaded. Refresh to retry."}finally{busy=false}}async function markAll(){const button=byId("hccs-notification-mark-all");button.disabled=true;try{const r=await request(cfg.read,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!r.ok)throw new Error();await loadHistory(page);const badge=byId("hccs-unread-total");if(badge)badge.textContent="0";const list=byId("hccs-notification-list");if(list)list.textContent="You are all caught up.";setText(status,"All notifications marked as read.")}catch(e){setText(status,"Could not mark notifications as read.")}finally{button.disabled=false}}byId("hccs-pref-save").addEventListener("click",savePreferences);byId("hccs-notification-mark-all").addEventListener("click",markAll);prev.addEventListener("click",()=>loadHistory(page-1));next.addEventListener("click",()=>loadHistory(page+1));loadPreferences();loadHistory(1)})();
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

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span>';
        if ($area === 'agent') {
            echo '<span id="hccs-live-presence" class="hccs-live-presence" aria-live="polite"><i></i>' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span><a class="hccs-header-alerts" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal alerts', 'helpcenter-communication-suite') . ' <b id="hccs-header-unread">0</b></a><button type="button" id="hccs-header-enable-alerts" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
        }
        echo '<a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
        if ($area === 'agent') {
            $config = array('presenceEndpoint'=>rest_url('hccs/v1/agent/presence-heartbeat'),'updatesEndpoint'=>rest_url('hccs/v1/agent/internal-updates'),'preferencesEndpoint'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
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
            .hccs-presence-panel{margin-top:0}.hccs-presence-panel .hccs-form{grid-template-columns:minmax(200px,1fr) minmax(200px,1fr) auto;align-items:end}.hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-route-form{display:grid;grid-template-columns:minmax(180px,1.4fr) minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;padding:12px 0;border-bottom:1px solid #edf1f6}.hccs-route-form select,.hccs-member-form select,.hccs-capacity-label input{height:42px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;background:#fff;font:inherit;min-width:0}.hccs-capacity-label{display:flex;align-items:center;gap:8px;font-size:13px}.hccs-capacity-label input{width:76px;height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 8px}.hccs-route-form small{display:block;color:#64748b;margin-top:3px}.hccs-member-form{margin-top:18px;padding-top:16px;border-top:1px solid #edf1f6}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer}@media(max-width:760px){.hccs-route-form{grid-template-columns:1fr}.hccs-route-form button{justify-self:start}}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-notification-center{margin-top:18px}.hccs-notification-center-head,.hccs-notification-history-head,.hccs-history-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px}.hccs-notification-center-head h2,.hccs-notification-history-head h3{margin:0}.hccs-notification-preferences{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 0;border-top:1px solid #edf1f6;border-bottom:1px solid #edf1f6;margin:16px 0}.hccs-notification-preferences label{display:flex;align-items:center;gap:7px;font-size:13px;color:#40516b}.hccs-notification-preferences input{accent-color:#175cd3}.hccs-notification-preferences #hccs-pref-status{font-size:12px;color:#64748b}.hccs-notification-history-head{margin:8px 0}.hccs-history-list{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-history-item{padding:13px;border:1px solid #e5ebf3;border-radius:9px}.hccs-history-item>div{display:flex;justify-content:space-between;gap:12px}.hccs-history-item p{margin:7px 0;color:#53647a;overflow-wrap:anywhere}.hccs-history-item small{display:block;color:#7a8798;margin-bottom:5px}.hccs-history-item a{font-size:12px;color:#175cd3;text-decoration:none}.hccs-history-state{font-size:11px;color:#64748b}.hccs-history-item.unread{border-left:3px solid #175cd3}.hccs-history-pagination{justify-content:flex-end;margin-top:14px}.hccs-history-pagination .hccs-button{padding:8px 12px;font-size:12px}.hccs-history-pagination button:disabled{opacity:.45;cursor:not-allowed}.hccs-internal-notifications{margin-top:0;margin-bottom:20px;padding:18px 22px}.hccs-internal-notifications h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}.hccs-unread-total{display:inline-flex;align-items:center;justify-content:center;min-width:23px;height:23px;padding:0 7px;border-radius:20px;background:#eaf2ff;color:#175cd3;font-size:12px}.hccs-internal-notifications ul{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-internal-notifications li a{display:grid;gap:3px;padding:10px 12px;border:1px solid #e6edf6;border-radius:9px;text-decoration:none;color:#26364d}.hccs-internal-notifications li a:hover{background:#f7faff}.hccs-internal-notifications li span,.hccs-internal-notifications li small{color:#64748b;font-size:12px}.hccs-internal-layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:18px;align-items:start}.hccs-internal-row{display:block;padding:12px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-internal-row.active{background:#eef4ff;border-radius:8px;padding-left:10px}.hccs-internal-row strong,.hccs-internal-row span,.hccs-internal-row small{display:block}.hccs-internal-row span{margin:5px 0;color:#65748a;font-size:13px}.hccs-internal-row small{font-size:11px;color:#7a8798}.hccs-unread{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;border-radius:12px;background:#175cd3;color:#fff;font-size:11px;font-style:normal;margin-left:6px}.hccs-internal-form{display:grid;gap:9px;margin:10px 0 20px}.hccs-internal-form input,.hccs-internal-form select,.hccs-internal-compose textarea,.hccs-internal-file-label input{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit}.hccs-internal-file-label{display:grid;gap:6px;color:#65748a;font-size:12px}.hccs-internal-attachment{margin:8px 0 0;padding:8px 10px;border:1px solid #e1e8f2;border-radius:8px;background:#fff;font-size:13px}.hccs-internal-attachment a{color:#175cd3;text-decoration:none}.hccs-attachment-pending{color:#8a4b08}.hccs-internal-detail{min-height:460px}.hccs-group-members{padding:14px;margin:0 0 16px;border:1px solid #e1e8f2;border-radius:10px;background:#fafcff}.hccs-group-members ul{list-style:none;padding:0;margin:8px 0}.hccs-group-members li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf1f6}.hccs-group-members li:last-child{border-bottom:0}.hccs-group-members .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-members label{display:grid;gap:6px;font-size:13px}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer;font:inherit;font-size:13px}.hccs-internal-compose{display:grid;gap:10px}.hccs-internal-compose button{justify-self:end}.hccs-message.mine{background:#f0f6ff;border-color:#d7e5ff}@media(max-width:760px){.hccs-internal-layout{grid-template-columns:1fr}}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-attachments{margin-top:12px;padding-top:10px;border-top:1px solid #edf1f6}.hccs-attachments ul{margin:7px 0 0;padding-left:20px}.hccs-attachments li{margin:5px 0}.hccs-attachments a{color:#175cd3;text-decoration:none}.hccs-attachments small{color:#7a8798}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-presence-panel .hccs-form{grid-template-columns:1fr}.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}


            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}
, 'index.php?hccs_portal=admin', 'top');
        add_rewrite_rule('^communication/agent/login/?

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
                wp_safe_redirect(home_url('/communication/agent/'));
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
            if (HCCS_Authorization::can_manage_suite($user)) return home_url('/communication/admin/');
            if (HCCS_Authorization::can_access_agent_workspace($user)) return home_url('/communication/agent/');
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
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $login = home_url('/communication/' . $area . '/login/');
        if (!is_user_logged_in()) {
            wp_safe_redirect($login);
            exit;
        }
        if (!$authorized) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area);
        exit;
    }

    private static function login_page(string $area): void {
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && $authorized) {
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
            } elseif (!($area === 'admin' ? HCCS_Authorization::can_manage_suite($user) : HCCS_Authorization::can_access_agent_workspace($user))) {
                wp_logout();
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                wp_safe_redirect(home_url('/communication/' . $area . '/'));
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
        if (!in_array($view, array('overview', 'inboxes', 'teams'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!HCCS_Authorization::can_manage_suite()) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $action = sanitize_key(wp_unslash($_POST['hccs_portal_action']));
            if ($action === 'create_inbox') {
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
                    $result = HCCS_Teams::save_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0), !empty($_POST['is_manager']), !empty($_POST['is_eligible']));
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
                } elseif ($action === 'create_pool') {
                    $result = HCCS_Teams::create_pool(array('pool_name' => wp_unslash($_POST['pool_name'] ?? ''), 'pool_key' => wp_unslash($_POST['pool_key'] ?? '')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The named agent pool has been created.', 'helpcenter-communication-suite');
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/admin/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'teams' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'teams', home_url('/communication/admin/'))) . '">' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</a></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } elseif ($view === 'teams') {
            self::admin_teams_screen();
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

    private static function admin_teams_screen(): void {
        $teams = HCCS_Teams::all();
        $pools = HCCS_Teams::all_pools();
        $agents = HCCS_Teams::eligible_agents();
        $presence_by_user = array();
        foreach (HCCS_Teams::agent_presence() as $presence_row) $presence_by_user[(int)$presence_row['user_id']] = $presence_row;
        $inboxes = HCCS_Inboxes::all();
        $routes = array();
        foreach (HCCS_Teams::routes() as $route) $routes[(int) $route['inbox_id']] = $route;

        echo '<h1>' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Build email-handling teams from existing HelpCenter support-agent accounts. These memberships and inbox routes affect Communication Suite email only; HCK ticket assignments and roles are not changed.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Create an email team', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" placeholder="Customer Support" required></label><button class="hccs-button" type="submit">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox routing', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Choose which email team receives each inbox, use a shared agent pool, or keep assignment manual. Saving a route changes only future routing configuration; it does not move existing threads.', 'helpcenter-communication-suite') . '</p>';
        if (!$inboxes) echo '<p class="hccs-muted">' . esc_html__('Register an inbox before configuring its route.', 'helpcenter-communication-suite') . '</p>';
        foreach ($inboxes as $inbox) {
            $iid = (int) $inbox['inbox_id'];
            $route = $routes[$iid] ?? array('route_mode' => $inbox['routing_mode'], 'team_id' => 0, 'pool_key' => '');
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_inbox_route"><input type="hidden" name="inbox_id" value="' . esc_attr((string) $iid) . '"><strong>' . esc_html($inbox['email_address']) . '</strong><select name="route_mode"><option value="team" ' . selected($route['route_mode'], 'team', false) . '>' . esc_html__('Specific team', 'helpcenter-communication-suite') . '</option><option value="pool" ' . selected($route['route_mode'], 'pool', false) . '>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool" ' . selected($route['route_mode'], 'shared_pool', false) . '>' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual" ' . selected($route['route_mode'], 'manual', false) . '>' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select><select name="team_id"><option value="0">' . esc_html__('Select team', 'helpcenter-communication-suite') . '</option>';
            foreach ($teams as $team) echo '<option value="' . esc_attr((string) $team['team_id']) . '" ' . selected((int) ($route['team_id'] ?? 0), (int) $team['team_id'], false) . '>' . esc_html($team['team_name']) . '</option>';
            echo '</select><select name="pool_key"><option value="">' . esc_html__('Select named pool', 'helpcenter-communication-suite') . '</option>';
            foreach ($pools as $pool) echo '<option value="' . esc_attr($pool['pool_key']) . '" ' . selected((string) ($route['pool_key'] ?? ''), (string) $pool['pool_key'], false) . '>' . esc_html($pool['pool_name']) . '</option>';
            echo '</select><button class="hccs-button" type="submit">' . esc_html__('Save route', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create a named agent pool', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_pool"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required placeholder="General Support"></label><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '<input name="pool_key" type="text" maxlength="90" placeholder="general-support"></label><button class="hccs-button" type="submit">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<h2>' . esc_html__('Named agent pools', 'helpcenter-communication-suite') . '</h2>';
        if (!$pools) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No named pools have been created.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($pools as $pool) {
            echo '<section class="hccs-panel"><h3>' . esc_html($pool['pool_name']) . '</h3><p class="hccs-muted">' . esc_html($pool['pool_key']) . ' · ' . sprintf(esc_html__('%d members', 'helpcenter-communication-suite'), (int) $pool['member_count']) . '</p>';
            if (!empty($pool['members'])) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
                foreach ($pool['members'] as $member) {
                    echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="remove_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><label class="hccs-checks"><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Add / update pool member', 'helpcenter-communication-suite') . '</button></form></section>';
        }

        echo '<section class="hccs-panel"><h2>' . esc_html__('Agent email availability & capacity', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Only agents marked Available can receive automatic email assignments. Away and Unavailable agents are excluded. Capacity counts open and pending email threads across all inboxes; HCK ticket workload is not included.', 'helpcenter-communication-suite') . '</p>';
        foreach (HCCS_Teams::agent_presence() as $agent_presence) {
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_agent_presence"><input type="hidden" name="user_id" value="' . esc_attr((string) $agent_presence['user_id']) . '"><div><strong>' . esc_html($agent_presence['display_name']) . '</strong><small>' . esc_html($agent_presence['user_email']) . '</small></div><select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select><label class="hccs-capacity-label">' . esc_html__('Max open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<h2>' . esc_html__('Email teams', 'helpcenter-communication-suite') . '</h2>';
        if (!$teams) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No email teams have been created yet.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($teams as $team) {
            echo '<section class="hccs-panel"><h3>' . esc_html($team['team_name']) . '</h3><p class="hccs-muted">' . sprintf(esc_html__('%1$d agents · %2$d team managers', 'helpcenter-communication-suite'), (int) $team['member_count'], (int) $team['manager_count']) . '</p>';
            echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Workspace presence', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Team role', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
            foreach ($team['members'] as $member) {
                        $agent_presence = $presence_by_user[(int)$member['user_id']] ?? array('online'=>false,'availability_status'=>'unavailable','last_seen_at'=>null);
                $workspace_state = !empty($agent_presence['online']) ? __('Online', 'helpcenter-communication-suite') : __('Offline', 'helpcenter-communication-suite');
                $availability_label = ucfirst((string)$agent_presence['availability_status']);
                echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><span class="hccs-presence-pill ' . (!empty($agent_presence['online']) ? 'online' : 'offline') . '">' . esc_html($workspace_state) . '</span>' . (!empty($agent_presence['last_seen_at']) ? '<small> · ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $agent_presence['last_seen_at'], true)) . '</small>' : '') . '</td><td>' . esc_html($availability_label) . '</td><td>' . (!empty($member['is_manager']) ? esc_html__('Manager', 'helpcenter-communication-suite') : esc_html__('Agent', 'helpcenter-communication-suite')) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="remove_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
            }
            if (!$team['members']) echo '<tr><td colspan="7">' . esc_html__('No agents have been added to this team.', 'helpcenter-communication-suite') . '</td></tr>';
            echo '</tbody></table></div>';
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="is_manager" value="1"> ' . esc_html__('Team manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add / update agent', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        if (!$agents) echo '<p class="hccs-muted">' . esc_html__('No existing HelpCenter support-agent accounts were found. Create or authorize agents in HelpCenter first; this plugin will not create WordPress users or roles.', 'helpcenter-communication-suite') . '</p>';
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

    private static function agent_workspace(): void {
        $user_id = get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if (!in_array($tab, array('assigned', 'closed', 'internal'), true)) $tab = 'assigned';
        if ($tab === 'internal') {
            self::internal_chat_workspace($user_id);
            return;
        }
        $thread_id = absint($_GET['thread'] ?? 0);
        $presence_notice = '';
        $presence_error = '';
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
                    wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'presence' => 'saved'), home_url('/communication/agent/')));
                    exit;
                }
            }
        }
        $agent_presence = HCCS_Teams::get_agent_presence($user_id);
        $rows = HCCS_Threads::for_agent($user_id, $tab);
        $thread = null;
        $thread_messages = array();
        $thread_error = '';

        if ($thread_id) {
            $detail = HCCS_Threads::get_for_agent($thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = $detail['thread'];
                $thread_messages = $detail['messages'];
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
                    } else {
                        wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'reply' => 'queued'), home_url('/communication/agent/')));
                        exit;
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab', 'internal', home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if (isset($_GET['presence']) && sanitize_key(wp_unslash($_GET['presence'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('Your email availability has been updated.', 'helpcenter-communication-suite') . '</div>';
        if ($presence_error !== '') echo '<div class="hccs-notice error">' . esc_html($presence_error) . '</div>';
        echo '<section class="hccs-panel hccs-presence-panel"><form method="post" class="hccs-form"><input type="hidden" name="hccs_agent_presence" value="1">';
        wp_nonce_field('hccs_agent_presence_' . $user_id, 'hccs_presence_nonce');
        echo '<label>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '<select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available for email', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Maximum open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('This setting controls new Communication Suite email assignments only. It does not change your HCK ticket availability or existing assignments.', 'helpcenter-communication-suite') . '</p></section>';
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'queued') echo '<div class="hccs-notice">' . esc_html__('Your reply was saved in the WordPress delivery queue.', 'helpcenter-communication-suite') . '</div>';
        echo '<div class="hccs-agent-layout"><section class="hccs-panel"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        if (!$rows) echo '<p class="hccs-muted">' . esc_html__('No conversations are currently listed in this view.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['thread_id']);
            $url = add_query_arg(array('tab' => $tab, 'thread' => $id), home_url('/communication/agent/'));
            $customer = $row['customer_name'] ?: $row['customer_email'];
            echo '<a class="hccs-thread-row" href="' . esc_url($url) . '"><strong>' . esc_html($customer) . '</strong><span>' . esc_html($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html($row['priority']) . ' · ' . esc_html($row['status']) . '</small></a>';
        }
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($tab === 'closed' ? add_query_arg('tab', 'closed', home_url('/communication/agent/')) : home_url('/communication/agent/')) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html($thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</h2><p class="hccs-muted">' . esc_html($thread['customer_name'] ?: $thread['customer_email']) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html($thread['inbox_email']) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                echo '<article class="hccs-message"><small>' . esc_html($message['sender_email']) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div>';
                if (!empty($message['attachments'])) {
                    echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                    foreach ($message['attachments'] as $attachment) {
                        $attachment_id = absint($attachment['attachment_id']);
                        if ($attachment['scan_status'] === 'clean') {
                            $download_url = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/attachments/' . $attachment_id));
                            echo '<li><a href="' . esc_url($download_url) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int) $attachment['file_size'])) . '</small></li>';
                        } elseif ($attachment['scan_status'] === 'quarantined') {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Quarantined — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        } else {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Security scan pending — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        }
                    }
                    echo '</ul></div>';
                }
                echo '</article>';
            }
            echo '</div>';
            if ($tab !== 'closed' && !empty($thread['sending_enabled']) && $thread['reply_policy'] === 'allowed') {
                echo '<form class="hccs-reply-form" method="post" enctype="multipart/form-data">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea name="reply_text" rows="5" maxlength="200000"></textarea></label><label>' . esc_html__('Attach a file (PDF, image, TXT, CSV, DOC/DOCX, XLS/XLSX; max 10 MB)', 'helpcenter-communication-suite') . '<input type="file" name="reply_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button type="submit" name="hccs_agent_reply" value="1">' . esc_html__('Queue reply', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('Replies and attachments are stored in WordPress. Attachments are sent only after a trusted scanner marks them clean and SMTP2GO is configured.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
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
                    $result = HCCS_Internal_Messaging::send($conversation_id, $user_id, (string) wp_unslash($_POST['message_body'] ?? ''), isset($_FILES['internal_attachment']) ? $_FILES['internal_attachment'] : array());
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'sent'=>'1'), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'direct') {
                    $result = HCCS_Internal_Messaging::create_direct($user_id, absint($_POST['other_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group') {
                    $ids = array_map('absint', (array) ($_POST['participant_ids'] ?? array()));
                    $result = HCCS_Internal_Messaging::create_group($user_id, sanitize_text_field(wp_unslash($_POST['group_title'] ?? '')), $ids);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group_add') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::add_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
                } elseif ($action === 'group_remove') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::remove_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab','closed',home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a class="active" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if ($error !== '') echo '<div class="hccs-notice error">' . esc_html($error) . '</div>';
        if (isset($_GET['sent'])) echo '<div class="hccs-notice">' . esc_html__('Internal message sent.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['members_updated'])) echo '<div class="hccs-notice">' . esc_html__('Group membership updated.', 'helpcenter-communication-suite') . '</div>';
        echo '<section id="hccs-internal-notifications" class="hccs-panel hccs-internal-notifications"><h2>' . esc_html__('Unread internal notifications', 'helpcenter-communication-suite') . ' <span id="hccs-unread-total" class="hccs-unread-total">' . esc_html((string)count($notifications)) . '</span> <button type="button" id="hccs-enable-desktop-notifications" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button></h2>';
        if (!$notifications) echo '<p class="hccs-muted" id="hccs-notification-empty">' . esc_html__('You are all caught up.', 'helpcenter-communication-suite') . '</p>';
        echo '<ul id="hccs-notification-list">';
        foreach ($notifications as $notification) {
            $target_id = (int)$notification['conversation_id'];
            $label = $notification['conversation_type'] === 'group' ? $notification['title'] : self::direct_conversation_title($target_id, $user_id);
            $target_url = add_query_arg(array('tab'=>'internal','conversation'=>$target_id), home_url('/communication/agent/'));
            $preview = wp_trim_words((string)$notification['message_body'], 14);
            echo '<li><a href="' . esc_url($target_url) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($notification['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html($preview) . '</span><small>' . esc_html($notification['created_at']) . '</small></a></li>';
        }
        echo '</ul>';
        echo '</section>';
        $notification_api = array('history'=>rest_url('hccs/v1/agent/notification-history'),'read'=>rest_url('hccs/v1/agent/notification-read'),'preferences'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
        echo '<section class="hccs-panel hccs-notification-center" id="hccs-notification-center"><div class="hccs-notification-center-head"><div><h2>' . esc_html__('Notification settings & history', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Manage your internal alerts and review previous notifications.', 'helpcenter-communication-suite') . '</p></div><button type="button" class="hccs-button" id="hccs-notification-mark-all">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></div><div class="hccs-notification-preferences"><label><input type="checkbox" id="hccs-pref-in-app" checked> ' . esc_html__('Show in-app internal notifications', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" id="hccs-pref-desktop" checked> ' . esc_html__('Allow desktop notifications', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-pref-save">' . esc_html__('Save preferences', 'helpcenter-communication-suite') . '</button><span id="hccs-pref-status" role="status" aria-live="polite"></span></div><div class="hccs-notification-history-head"><h3>' . esc_html__('Notification history', 'helpcenter-communication-suite') . '</h3><span id="hccs-history-count" class="hccs-muted"></span></div><ol id="hccs-notification-history" class="hccs-history-list"><li class="hccs-muted">' . esc_html__('Loading notification history…', 'helpcenter-communication-suite') . '</li></ol><div class="hccs-history-pagination"><button type="button" class="hccs-button" id="hccs-history-prev" disabled>' . esc_html__('Previous', 'helpcenter-communication-suite') . '</button><span id="hccs-history-page" class="hccs-muted">1</span><button type="button" class="hccs-button" id="hccs-history-next" disabled>' . esc_html__('Next', 'helpcenter-communication-suite') . '</button></div></section>';
        echo '<script type="application/json" id="hccs-notification-center-config">' . wp_json_encode($notification_api) . '</script>';
        echo '<div class="hccs-internal-layout"><aside class="hccs-panel"><h2>' . esc_html__('Team conversations', 'helpcenter-communication-suite') . '</h2>';
        if (!$conversations) echo '<p class="hccs-muted">' . esc_html__('No internal conversations yet. Start a direct message below.', 'helpcenter-communication-suite') . '</p>';
        foreach ($conversations as $conversation) {
            $id = (int) $conversation['conversation_id'];
            $label = $conversation['conversation_type'] === 'group' ? $conversation['title'] : self::direct_conversation_title($id, $user_id);
            $url = add_query_arg(array('tab'=>'internal','conversation'=>$id), home_url('/communication/agent/'));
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
                echo '<section class="hccs-group-members"><strong>' . esc_html__('Group members', 'helpcenter-communication-suite') . '</strong><ul>';
                foreach ($members as $member) {
                    echo '<li><span>' . esc_html($member['display_name'] ?: $member['user_email']) . ($member['role'] === 'owner' ? ' · ' . esc_html__('Creator', 'helpcenter-communication-suite') : '') . '</span>';
                    if (HCCS_Authorization::can_manage_suite() && $member['role'] !== 'owner') {
                        echo '<form method="post">';
                        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                        echo '<input type="hidden" name="hccs_internal_action" value="group_remove"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="member_user_id" value="' . esc_attr((string)$member['user_id']) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</li>';
                }
                echo '</ul>';
                if (HCCS_Authorization::can_manage_suite()) {
                    $member_ids = array_map(static function($member) { return (int)$member['user_id']; }, $members);
                    echo '<form method="post" class="hccs-internal-form"><input type="hidden" name="hccs_internal_action" value="group_add"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<label>' . esc_html__('Add an agent', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
                    foreach ($agents as $agent) {
                        if (in_array((int)$agent->ID, $member_ids, true)) continue;
                        echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Add to group', 'helpcenter-communication-suite') . '</button></form>';
                }
                echo '</section>';
            }
            $last_message_id = $messages ? (int) end($messages)['message_id'] : 0;
            echo '<div class="hccs-message-list" id="hccs-message-list" data-last-message-id="' . esc_attr((string)$last_message_id) . '">';
            if (!$messages) echo '<p class="hccs-muted">' . esc_html__('No messages yet. Send the first message.', 'helpcenter-communication-suite') . '</p>';
            foreach ($messages as $message) {
                $mine = (int)$message['sender_user_id'] === $user_id;
                echo '<article class="hccs-message ' . ($mine ? 'mine' : '') . '"><small>' . esc_html($message['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['message_body'])) . '</div>';
                foreach (($message['attachments'] ?? array()) as $attachment) {
                    if ($attachment['scan_status'] === 'clean') {
                        $download = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/internal-attachments/' . (int)$attachment['attachment_id']));
                        echo '<p class="hccs-internal-attachment"><a href="' . esc_url($download) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int)$attachment['file_size'])) . '</small></p>';
                    } else {
                        echo '<p class="hccs-internal-attachment hccs-attachment-pending">' . esc_html($attachment['file_name']) . ' · ' . esc_html($attachment['scan_status'] === 'quarantined' ? __('Quarantined — download blocked', 'helpcenter-communication-suite') : __('Security scan pending — download blocked', 'helpcenter-communication-suite')) . '</p>';
                    }
                }
                echo '</article>';
            }
            echo '</div><form method="post" enctype="multipart/form-data" class="hccs-internal-compose">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<input type="hidden" name="hccs_internal_action" value="send"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><textarea name="message_body" rows="4" maxlength="20000" placeholder="' . esc_attr__('Write an internal message…', 'helpcenter-communication-suite') . '"></textarea><label class="hccs-internal-file-label">' . esc_html__('Attach a file (maximum 5 MB)', 'helpcenter-communication-suite') . '<input type="file" name="internal_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button class="hccs-button" type="submit">' . esc_html__('Send message', 'helpcenter-communication-suite') . '</button></form>';
        } else {
            echo '<h2>' . esc_html__('Internal messages', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select a conversation or start a direct message with another HelpCenter agent. Internal messages are visible only to conversation participants.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($conversation_error === '') {
            $config = array(
                'endpoint'=>rest_url('hccs/v1/agent/internal-updates'),
                'nonce'=>wp_create_nonce('wp_rest'),
                'conversationId'=>$conversation_id,
                'userId'=>$user_id,
                'lastMessageId'=>isset($last_message_id)?$last_message_id:0,
                'lastNotificationId'=>$notifications ? max(array_map(static function($item){return (int)$item['notification_id'];},$notifications)) : 0,
                'labels'=>array('former'=>__('Former user','helpcenter-communication-suite'),'pending'=>__('Security scan pending — download blocked','helpcenter-communication-suite'),'quarantined'=>__('Quarantined — download blocked','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-internal-live-config">' . wp_json_encode($config) . '</script>';
            $live_script = <<<'HCCSJS'
(function(){const cfgNode=document.getElementById("hccs-internal-live-config");if(!cfgNode)return;let cfg;try{cfg=JSON.parse(cfgNode.textContent)}catch(e){return}const list=document.getElementById("hccs-message-list"),noticeList=document.getElementById("hccs-notification-list"),total=document.getElementById("hccs-unread-total"),enable=document.getElementById("hccs-enable-desktop-notifications");let lastId=Number((list&&list.dataset.lastMessageId)||cfg.lastMessageId||0),lastNotice=Number(cfg.lastNotificationId||0),busy=false;const esc=(v)=>String(v==null?"":v);function appendMessage(m){const article=document.createElement("article");article.className="hccs-message"+(Number(m.sender_user_id)===Number(cfg.userId)?" mine":"");const meta=document.createElement("small");meta.textContent=esc(m.display_name||cfg.labels.former)+" · "+esc(m.created_at);article.appendChild(meta);const body=document.createElement("div");body.textContent=esc(m.message_body);article.appendChild(body);(m.attachments||[]).forEach(a=>{const p=document.createElement("p");p.className="hccs-internal-attachment";if(a.scan_status==="clean"){const link=document.createElement("a");link.textContent=esc(a.file_name);link.href=cfg.endpoint.replace(/agent\/internal-updates.*/,"agent/internal-attachments/"+Number(a.attachment_id))+"?_wpnonce="+encodeURIComponent(cfg.nonce);p.appendChild(link)}else{p.textContent=esc(a.file_name)+" · "+(a.scan_status==="quarantined"?cfg.labels.quarantined:cfg.labels.pending)}article.appendChild(p)});if(list)list.appendChild(article);}function renderNotices(items){if(!noticeList)return;noticeList.replaceChildren();const emptyNotice=document.getElementById("hccs-notification-empty");if(emptyNotice)emptyNotice.remove();items.forEach(n=>{const li=document.createElement("li"),a=document.createElement("a"),strong=document.createElement("strong"),span=document.createElement("span"),small=document.createElement("small");a.href=location.pathname+"?tab=internal&conversation="+Number(n.conversation_id);strong.textContent=esc(n.conversation_label||n.title||"Internal conversation");span.textContent=esc(n.display_name||cfg.labels.former)+": "+esc(n.message_body).slice(0,120);small.textContent=esc(n.created_at);a.append(strong,span,small);li.appendChild(a);noticeList.appendChild(li);const id=Number(n.notification_id);lastNotice=Math.max(lastNotice,id)})}async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("conversation_id",String(cfg.conversationId));url.searchParams.set("after_message_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(response.status===401||response.status===403)return;if(!response.ok)return;const data=await response.json();const wasAtBottom=list?list.scrollHeight-list.scrollTop-list.clientHeight<80:false;(data.messages||[]).forEach(m=>{appendMessage(m);lastId=Math.max(lastId,Number(m.message_id)||0)});if(list)list.dataset.lastMessageId=String(lastId);renderNotices(data.notifications||[]);if(total)total.textContent=String(data.unread_total||0);if(list&&(data.messages||[]).length){const empty=list.querySelector(".hccs-muted");if(empty)empty.remove();if(wasAtBottom)list.scrollTop=list.scrollHeight}}catch(e){}finally{busy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled": "Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,7000)})();
HCCSJS;
            echo '<script>' . $live_script . '</script>';
        }
        $notification_center_script = <<<'HCCSNOTICES'
(function(){const node=document.getElementById("hccs-notification-center-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}const byId=id=>document.getElementById(id),historyList=byId("hccs-notification-history"),count=byId("hccs-history-count"),pageLabel=byId("hccs-history-page"),prev=byId("hccs-history-prev"),next=byId("hccs-history-next"),inApp=byId("hccs-pref-in-app"),desktop=byId("hccs-pref-desktop"),status=byId("hccs-pref-status");let page=1,pages=1,busy=false;const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};function request(url,options){return fetch(url,Object.assign({credentials:"same-origin",headers},options||{}))}function setText(el,value){if(el)el.textContent=value==null?"":String(value)}async function loadPreferences(){try{const r=await request(cfg.preferences);if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app}catch(e){setText(status,"Could not load preferences.")}}async function savePreferences(){const button=byId("hccs-pref-save");button.disabled=true;setText(status,"Saving…");try{const r=await request(cfg.preferences,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({internal_in_app:inApp.checked,desktop:desktop.checked})});if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app;setText(status,"Preferences saved. Refresh the workspace for desktop alert changes to take effect.")}catch(e){setText(status,"Could not save preferences. Please retry.")}finally{button.disabled=false}}function render(items){historyList.replaceChildren();if(!items.length){const li=document.createElement("li");li.className="hccs-muted";li.textContent="No notification history yet.";historyList.appendChild(li);return}items.forEach(item=>{const li=document.createElement("li");li.className="hccs-history-item"+(Number(item.is_read)?" read":" unread");const top=document.createElement("div"),strong=document.createElement("strong"),state=document.createElement("span"),preview=document.createElement("p"),meta=document.createElement("small"),link=document.createElement("a");strong.textContent=item.conversation_label||item.title||"Internal conversation";state.textContent=Number(item.is_read)?"Read":"Unread";state.className="hccs-history-state";top.append(strong,state);preview.textContent=(item.display_name||"Teammate")+": "+String(item.message_body||"").slice(0,180);meta.textContent=item.created_at||"";link.href=location.pathname+"?tab=internal&conversation="+Number(item.conversation_id);link.textContent="Open conversation";li.append(top,preview,meta,link);historyList.appendChild(li)})}async function loadHistory(target){if(busy)return;busy=true;historyList.textContent="Loading…";try{const url=new URL(cfg.history,location.href);url.searchParams.set("page",String(target));url.searchParams.set("per_page","20");const r=await request(url.toString());if(!r.ok)throw new Error();const data=await r.json();page=Number(data.page)||target;pages=Number(data.pages)||1;render(data.items||[]);setText(count,(Number(data.total)||0)+" notifications");setText(pageLabel,"Page "+page+" of "+Math.max(1,pages));prev.disabled=page<=1;next.disabled=page>=pages}catch(e){historyList.textContent="Notification history could not be loaded. Refresh to retry."}finally{busy=false}}async function markAll(){const button=byId("hccs-notification-mark-all");button.disabled=true;try{const r=await request(cfg.read,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!r.ok)throw new Error();await loadHistory(page);const badge=byId("hccs-unread-total");if(badge)badge.textContent="0";const list=byId("hccs-notification-list");if(list)list.textContent="You are all caught up.";setText(status,"All notifications marked as read.")}catch(e){setText(status,"Could not mark notifications as read.")}finally{button.disabled=false}}byId("hccs-pref-save").addEventListener("click",savePreferences);byId("hccs-notification-mark-all").addEventListener("click",markAll);prev.addEventListener("click",()=>loadHistory(page-1));next.addEventListener("click",()=>loadHistory(page+1));loadPreferences();loadHistory(1)})();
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

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span>';
        if ($area === 'agent') {
            echo '<span id="hccs-live-presence" class="hccs-live-presence" aria-live="polite"><i></i>' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span><a class="hccs-header-alerts" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal alerts', 'helpcenter-communication-suite') . ' <b id="hccs-header-unread">0</b></a><button type="button" id="hccs-header-enable-alerts" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
        }
        echo '<a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
        if ($area === 'agent') {
            $config = array('presenceEndpoint'=>rest_url('hccs/v1/agent/presence-heartbeat'),'updatesEndpoint'=>rest_url('hccs/v1/agent/internal-updates'),'preferencesEndpoint'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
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
            .hccs-presence-panel{margin-top:0}.hccs-presence-panel .hccs-form{grid-template-columns:minmax(200px,1fr) minmax(200px,1fr) auto;align-items:end}.hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-route-form{display:grid;grid-template-columns:minmax(180px,1.4fr) minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;padding:12px 0;border-bottom:1px solid #edf1f6}.hccs-route-form select,.hccs-member-form select,.hccs-capacity-label input{height:42px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;background:#fff;font:inherit;min-width:0}.hccs-capacity-label{display:flex;align-items:center;gap:8px;font-size:13px}.hccs-capacity-label input{width:76px;height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 8px}.hccs-route-form small{display:block;color:#64748b;margin-top:3px}.hccs-member-form{margin-top:18px;padding-top:16px;border-top:1px solid #edf1f6}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer}@media(max-width:760px){.hccs-route-form{grid-template-columns:1fr}.hccs-route-form button{justify-self:start}}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-notification-center{margin-top:18px}.hccs-notification-center-head,.hccs-notification-history-head,.hccs-history-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px}.hccs-notification-center-head h2,.hccs-notification-history-head h3{margin:0}.hccs-notification-preferences{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 0;border-top:1px solid #edf1f6;border-bottom:1px solid #edf1f6;margin:16px 0}.hccs-notification-preferences label{display:flex;align-items:center;gap:7px;font-size:13px;color:#40516b}.hccs-notification-preferences input{accent-color:#175cd3}.hccs-notification-preferences #hccs-pref-status{font-size:12px;color:#64748b}.hccs-notification-history-head{margin:8px 0}.hccs-history-list{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-history-item{padding:13px;border:1px solid #e5ebf3;border-radius:9px}.hccs-history-item>div{display:flex;justify-content:space-between;gap:12px}.hccs-history-item p{margin:7px 0;color:#53647a;overflow-wrap:anywhere}.hccs-history-item small{display:block;color:#7a8798;margin-bottom:5px}.hccs-history-item a{font-size:12px;color:#175cd3;text-decoration:none}.hccs-history-state{font-size:11px;color:#64748b}.hccs-history-item.unread{border-left:3px solid #175cd3}.hccs-history-pagination{justify-content:flex-end;margin-top:14px}.hccs-history-pagination .hccs-button{padding:8px 12px;font-size:12px}.hccs-history-pagination button:disabled{opacity:.45;cursor:not-allowed}.hccs-internal-notifications{margin-top:0;margin-bottom:20px;padding:18px 22px}.hccs-internal-notifications h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}.hccs-unread-total{display:inline-flex;align-items:center;justify-content:center;min-width:23px;height:23px;padding:0 7px;border-radius:20px;background:#eaf2ff;color:#175cd3;font-size:12px}.hccs-internal-notifications ul{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-internal-notifications li a{display:grid;gap:3px;padding:10px 12px;border:1px solid #e6edf6;border-radius:9px;text-decoration:none;color:#26364d}.hccs-internal-notifications li a:hover{background:#f7faff}.hccs-internal-notifications li span,.hccs-internal-notifications li small{color:#64748b;font-size:12px}.hccs-internal-layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:18px;align-items:start}.hccs-internal-row{display:block;padding:12px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-internal-row.active{background:#eef4ff;border-radius:8px;padding-left:10px}.hccs-internal-row strong,.hccs-internal-row span,.hccs-internal-row small{display:block}.hccs-internal-row span{margin:5px 0;color:#65748a;font-size:13px}.hccs-internal-row small{font-size:11px;color:#7a8798}.hccs-unread{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;border-radius:12px;background:#175cd3;color:#fff;font-size:11px;font-style:normal;margin-left:6px}.hccs-internal-form{display:grid;gap:9px;margin:10px 0 20px}.hccs-internal-form input,.hccs-internal-form select,.hccs-internal-compose textarea,.hccs-internal-file-label input{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit}.hccs-internal-file-label{display:grid;gap:6px;color:#65748a;font-size:12px}.hccs-internal-attachment{margin:8px 0 0;padding:8px 10px;border:1px solid #e1e8f2;border-radius:8px;background:#fff;font-size:13px}.hccs-internal-attachment a{color:#175cd3;text-decoration:none}.hccs-attachment-pending{color:#8a4b08}.hccs-internal-detail{min-height:460px}.hccs-group-members{padding:14px;margin:0 0 16px;border:1px solid #e1e8f2;border-radius:10px;background:#fafcff}.hccs-group-members ul{list-style:none;padding:0;margin:8px 0}.hccs-group-members li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf1f6}.hccs-group-members li:last-child{border-bottom:0}.hccs-group-members .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-members label{display:grid;gap:6px;font-size:13px}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer;font:inherit;font-size:13px}.hccs-internal-compose{display:grid;gap:10px}.hccs-internal-compose button{justify-self:end}.hccs-message.mine{background:#f0f6ff;border-color:#d7e5ff}@media(max-width:760px){.hccs-internal-layout{grid-template-columns:1fr}}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-attachments{margin-top:12px;padding-top:10px;border-top:1px solid #edf1f6}.hccs-attachments ul{margin:7px 0 0;padding-left:20px}.hccs-attachments li{margin:5px 0}.hccs-attachments a{color:#175cd3;text-decoration:none}.hccs-attachments small{color:#7a8798}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-presence-panel .hccs-form{grid-template-columns:1fr}.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}


            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}
, 'index.php?hccs_portal=agent-login', 'top');
        add_rewrite_rule('^communication/agent/?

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
                wp_safe_redirect(home_url('/communication/agent/'));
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
            if (HCCS_Authorization::can_manage_suite($user)) return home_url('/communication/admin/');
            if (HCCS_Authorization::can_access_agent_workspace($user)) return home_url('/communication/agent/');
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
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $login = home_url('/communication/' . $area . '/login/');
        if (!is_user_logged_in()) {
            wp_safe_redirect($login);
            exit;
        }
        if (!$authorized) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area);
        exit;
    }

    private static function login_page(string $area): void {
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && $authorized) {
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
            } elseif (!($area === 'admin' ? HCCS_Authorization::can_manage_suite($user) : HCCS_Authorization::can_access_agent_workspace($user))) {
                wp_logout();
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                wp_safe_redirect(home_url('/communication/' . $area . '/'));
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
        if (!in_array($view, array('overview', 'inboxes', 'teams'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!HCCS_Authorization::can_manage_suite()) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $action = sanitize_key(wp_unslash($_POST['hccs_portal_action']));
            if ($action === 'create_inbox') {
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
                    $result = HCCS_Teams::save_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0), !empty($_POST['is_manager']), !empty($_POST['is_eligible']));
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
                } elseif ($action === 'create_pool') {
                    $result = HCCS_Teams::create_pool(array('pool_name' => wp_unslash($_POST['pool_name'] ?? ''), 'pool_key' => wp_unslash($_POST['pool_key'] ?? '')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The named agent pool has been created.', 'helpcenter-communication-suite');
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/admin/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'teams' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'teams', home_url('/communication/admin/'))) . '">' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</a></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } elseif ($view === 'teams') {
            self::admin_teams_screen();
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

    private static function admin_teams_screen(): void {
        $teams = HCCS_Teams::all();
        $pools = HCCS_Teams::all_pools();
        $agents = HCCS_Teams::eligible_agents();
        $presence_by_user = array();
        foreach (HCCS_Teams::agent_presence() as $presence_row) $presence_by_user[(int)$presence_row['user_id']] = $presence_row;
        $inboxes = HCCS_Inboxes::all();
        $routes = array();
        foreach (HCCS_Teams::routes() as $route) $routes[(int) $route['inbox_id']] = $route;

        echo '<h1>' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Build email-handling teams from existing HelpCenter support-agent accounts. These memberships and inbox routes affect Communication Suite email only; HCK ticket assignments and roles are not changed.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Create an email team', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" placeholder="Customer Support" required></label><button class="hccs-button" type="submit">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox routing', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Choose which email team receives each inbox, use a shared agent pool, or keep assignment manual. Saving a route changes only future routing configuration; it does not move existing threads.', 'helpcenter-communication-suite') . '</p>';
        if (!$inboxes) echo '<p class="hccs-muted">' . esc_html__('Register an inbox before configuring its route.', 'helpcenter-communication-suite') . '</p>';
        foreach ($inboxes as $inbox) {
            $iid = (int) $inbox['inbox_id'];
            $route = $routes[$iid] ?? array('route_mode' => $inbox['routing_mode'], 'team_id' => 0, 'pool_key' => '');
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_inbox_route"><input type="hidden" name="inbox_id" value="' . esc_attr((string) $iid) . '"><strong>' . esc_html($inbox['email_address']) . '</strong><select name="route_mode"><option value="team" ' . selected($route['route_mode'], 'team', false) . '>' . esc_html__('Specific team', 'helpcenter-communication-suite') . '</option><option value="pool" ' . selected($route['route_mode'], 'pool', false) . '>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool" ' . selected($route['route_mode'], 'shared_pool', false) . '>' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual" ' . selected($route['route_mode'], 'manual', false) . '>' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select><select name="team_id"><option value="0">' . esc_html__('Select team', 'helpcenter-communication-suite') . '</option>';
            foreach ($teams as $team) echo '<option value="' . esc_attr((string) $team['team_id']) . '" ' . selected((int) ($route['team_id'] ?? 0), (int) $team['team_id'], false) . '>' . esc_html($team['team_name']) . '</option>';
            echo '</select><select name="pool_key"><option value="">' . esc_html__('Select named pool', 'helpcenter-communication-suite') . '</option>';
            foreach ($pools as $pool) echo '<option value="' . esc_attr($pool['pool_key']) . '" ' . selected((string) ($route['pool_key'] ?? ''), (string) $pool['pool_key'], false) . '>' . esc_html($pool['pool_name']) . '</option>';
            echo '</select><button class="hccs-button" type="submit">' . esc_html__('Save route', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create a named agent pool', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_pool"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required placeholder="General Support"></label><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '<input name="pool_key" type="text" maxlength="90" placeholder="general-support"></label><button class="hccs-button" type="submit">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<h2>' . esc_html__('Named agent pools', 'helpcenter-communication-suite') . '</h2>';
        if (!$pools) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No named pools have been created.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($pools as $pool) {
            echo '<section class="hccs-panel"><h3>' . esc_html($pool['pool_name']) . '</h3><p class="hccs-muted">' . esc_html($pool['pool_key']) . ' · ' . sprintf(esc_html__('%d members', 'helpcenter-communication-suite'), (int) $pool['member_count']) . '</p>';
            if (!empty($pool['members'])) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
                foreach ($pool['members'] as $member) {
                    echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="remove_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><label class="hccs-checks"><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Add / update pool member', 'helpcenter-communication-suite') . '</button></form></section>';
        }

        echo '<section class="hccs-panel"><h2>' . esc_html__('Agent email availability & capacity', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Only agents marked Available can receive automatic email assignments. Away and Unavailable agents are excluded. Capacity counts open and pending email threads across all inboxes; HCK ticket workload is not included.', 'helpcenter-communication-suite') . '</p>';
        foreach (HCCS_Teams::agent_presence() as $agent_presence) {
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_agent_presence"><input type="hidden" name="user_id" value="' . esc_attr((string) $agent_presence['user_id']) . '"><div><strong>' . esc_html($agent_presence['display_name']) . '</strong><small>' . esc_html($agent_presence['user_email']) . '</small></div><select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select><label class="hccs-capacity-label">' . esc_html__('Max open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<h2>' . esc_html__('Email teams', 'helpcenter-communication-suite') . '</h2>';
        if (!$teams) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No email teams have been created yet.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($teams as $team) {
            echo '<section class="hccs-panel"><h3>' . esc_html($team['team_name']) . '</h3><p class="hccs-muted">' . sprintf(esc_html__('%1$d agents · %2$d team managers', 'helpcenter-communication-suite'), (int) $team['member_count'], (int) $team['manager_count']) . '</p>';
            echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Workspace presence', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Team role', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
            foreach ($team['members'] as $member) {
                        $agent_presence = $presence_by_user[(int)$member['user_id']] ?? array('online'=>false,'availability_status'=>'unavailable','last_seen_at'=>null);
                $workspace_state = !empty($agent_presence['online']) ? __('Online', 'helpcenter-communication-suite') : __('Offline', 'helpcenter-communication-suite');
                $availability_label = ucfirst((string)$agent_presence['availability_status']);
                echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><span class="hccs-presence-pill ' . (!empty($agent_presence['online']) ? 'online' : 'offline') . '">' . esc_html($workspace_state) . '</span>' . (!empty($agent_presence['last_seen_at']) ? '<small> · ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $agent_presence['last_seen_at'], true)) . '</small>' : '') . '</td><td>' . esc_html($availability_label) . '</td><td>' . (!empty($member['is_manager']) ? esc_html__('Manager', 'helpcenter-communication-suite') : esc_html__('Agent', 'helpcenter-communication-suite')) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="remove_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
            }
            if (!$team['members']) echo '<tr><td colspan="7">' . esc_html__('No agents have been added to this team.', 'helpcenter-communication-suite') . '</td></tr>';
            echo '</tbody></table></div>';
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="is_manager" value="1"> ' . esc_html__('Team manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add / update agent', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        if (!$agents) echo '<p class="hccs-muted">' . esc_html__('No existing HelpCenter support-agent accounts were found. Create or authorize agents in HelpCenter first; this plugin will not create WordPress users or roles.', 'helpcenter-communication-suite') . '</p>';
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

    private static function agent_workspace(): void {
        $user_id = get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if (!in_array($tab, array('assigned', 'closed', 'internal'), true)) $tab = 'assigned';
        if ($tab === 'internal') {
            self::internal_chat_workspace($user_id);
            return;
        }
        $thread_id = absint($_GET['thread'] ?? 0);
        $presence_notice = '';
        $presence_error = '';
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
                    wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'presence' => 'saved'), home_url('/communication/agent/')));
                    exit;
                }
            }
        }
        $agent_presence = HCCS_Teams::get_agent_presence($user_id);
        $rows = HCCS_Threads::for_agent($user_id, $tab);
        $thread = null;
        $thread_messages = array();
        $thread_error = '';

        if ($thread_id) {
            $detail = HCCS_Threads::get_for_agent($thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = $detail['thread'];
                $thread_messages = $detail['messages'];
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
                    } else {
                        wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'reply' => 'queued'), home_url('/communication/agent/')));
                        exit;
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab', 'internal', home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if (isset($_GET['presence']) && sanitize_key(wp_unslash($_GET['presence'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('Your email availability has been updated.', 'helpcenter-communication-suite') . '</div>';
        if ($presence_error !== '') echo '<div class="hccs-notice error">' . esc_html($presence_error) . '</div>';
        echo '<section class="hccs-panel hccs-presence-panel"><form method="post" class="hccs-form"><input type="hidden" name="hccs_agent_presence" value="1">';
        wp_nonce_field('hccs_agent_presence_' . $user_id, 'hccs_presence_nonce');
        echo '<label>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '<select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available for email', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Maximum open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('This setting controls new Communication Suite email assignments only. It does not change your HCK ticket availability or existing assignments.', 'helpcenter-communication-suite') . '</p></section>';
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'queued') echo '<div class="hccs-notice">' . esc_html__('Your reply was saved in the WordPress delivery queue.', 'helpcenter-communication-suite') . '</div>';
        echo '<div class="hccs-agent-layout"><section class="hccs-panel"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        if (!$rows) echo '<p class="hccs-muted">' . esc_html__('No conversations are currently listed in this view.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['thread_id']);
            $url = add_query_arg(array('tab' => $tab, 'thread' => $id), home_url('/communication/agent/'));
            $customer = $row['customer_name'] ?: $row['customer_email'];
            echo '<a class="hccs-thread-row" href="' . esc_url($url) . '"><strong>' . esc_html($customer) . '</strong><span>' . esc_html($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html($row['priority']) . ' · ' . esc_html($row['status']) . '</small></a>';
        }
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($tab === 'closed' ? add_query_arg('tab', 'closed', home_url('/communication/agent/')) : home_url('/communication/agent/')) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html($thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</h2><p class="hccs-muted">' . esc_html($thread['customer_name'] ?: $thread['customer_email']) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html($thread['inbox_email']) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                echo '<article class="hccs-message"><small>' . esc_html($message['sender_email']) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div>';
                if (!empty($message['attachments'])) {
                    echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                    foreach ($message['attachments'] as $attachment) {
                        $attachment_id = absint($attachment['attachment_id']);
                        if ($attachment['scan_status'] === 'clean') {
                            $download_url = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/attachments/' . $attachment_id));
                            echo '<li><a href="' . esc_url($download_url) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int) $attachment['file_size'])) . '</small></li>';
                        } elseif ($attachment['scan_status'] === 'quarantined') {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Quarantined — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        } else {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Security scan pending — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        }
                    }
                    echo '</ul></div>';
                }
                echo '</article>';
            }
            echo '</div>';
            if ($tab !== 'closed' && !empty($thread['sending_enabled']) && $thread['reply_policy'] === 'allowed') {
                echo '<form class="hccs-reply-form" method="post" enctype="multipart/form-data">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea name="reply_text" rows="5" maxlength="200000"></textarea></label><label>' . esc_html__('Attach a file (PDF, image, TXT, CSV, DOC/DOCX, XLS/XLSX; max 10 MB)', 'helpcenter-communication-suite') . '<input type="file" name="reply_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button type="submit" name="hccs_agent_reply" value="1">' . esc_html__('Queue reply', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('Replies and attachments are stored in WordPress. Attachments are sent only after a trusted scanner marks them clean and SMTP2GO is configured.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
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
                    $result = HCCS_Internal_Messaging::send($conversation_id, $user_id, (string) wp_unslash($_POST['message_body'] ?? ''), isset($_FILES['internal_attachment']) ? $_FILES['internal_attachment'] : array());
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'sent'=>'1'), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'direct') {
                    $result = HCCS_Internal_Messaging::create_direct($user_id, absint($_POST['other_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group') {
                    $ids = array_map('absint', (array) ($_POST['participant_ids'] ?? array()));
                    $result = HCCS_Internal_Messaging::create_group($user_id, sanitize_text_field(wp_unslash($_POST['group_title'] ?? '')), $ids);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group_add') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::add_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
                } elseif ($action === 'group_remove') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::remove_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab','closed',home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a class="active" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if ($error !== '') echo '<div class="hccs-notice error">' . esc_html($error) . '</div>';
        if (isset($_GET['sent'])) echo '<div class="hccs-notice">' . esc_html__('Internal message sent.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['members_updated'])) echo '<div class="hccs-notice">' . esc_html__('Group membership updated.', 'helpcenter-communication-suite') . '</div>';
        echo '<section id="hccs-internal-notifications" class="hccs-panel hccs-internal-notifications"><h2>' . esc_html__('Unread internal notifications', 'helpcenter-communication-suite') . ' <span id="hccs-unread-total" class="hccs-unread-total">' . esc_html((string)count($notifications)) . '</span> <button type="button" id="hccs-enable-desktop-notifications" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button></h2>';
        if (!$notifications) echo '<p class="hccs-muted" id="hccs-notification-empty">' . esc_html__('You are all caught up.', 'helpcenter-communication-suite') . '</p>';
        echo '<ul id="hccs-notification-list">';
        foreach ($notifications as $notification) {
            $target_id = (int)$notification['conversation_id'];
            $label = $notification['conversation_type'] === 'group' ? $notification['title'] : self::direct_conversation_title($target_id, $user_id);
            $target_url = add_query_arg(array('tab'=>'internal','conversation'=>$target_id), home_url('/communication/agent/'));
            $preview = wp_trim_words((string)$notification['message_body'], 14);
            echo '<li><a href="' . esc_url($target_url) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($notification['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html($preview) . '</span><small>' . esc_html($notification['created_at']) . '</small></a></li>';
        }
        echo '</ul>';
        echo '</section>';
        $notification_api = array('history'=>rest_url('hccs/v1/agent/notification-history'),'read'=>rest_url('hccs/v1/agent/notification-read'),'preferences'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
        echo '<section class="hccs-panel hccs-notification-center" id="hccs-notification-center"><div class="hccs-notification-center-head"><div><h2>' . esc_html__('Notification settings & history', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Manage your internal alerts and review previous notifications.', 'helpcenter-communication-suite') . '</p></div><button type="button" class="hccs-button" id="hccs-notification-mark-all">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></div><div class="hccs-notification-preferences"><label><input type="checkbox" id="hccs-pref-in-app" checked> ' . esc_html__('Show in-app internal notifications', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" id="hccs-pref-desktop" checked> ' . esc_html__('Allow desktop notifications', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-pref-save">' . esc_html__('Save preferences', 'helpcenter-communication-suite') . '</button><span id="hccs-pref-status" role="status" aria-live="polite"></span></div><div class="hccs-notification-history-head"><h3>' . esc_html__('Notification history', 'helpcenter-communication-suite') . '</h3><span id="hccs-history-count" class="hccs-muted"></span></div><ol id="hccs-notification-history" class="hccs-history-list"><li class="hccs-muted">' . esc_html__('Loading notification history…', 'helpcenter-communication-suite') . '</li></ol><div class="hccs-history-pagination"><button type="button" class="hccs-button" id="hccs-history-prev" disabled>' . esc_html__('Previous', 'helpcenter-communication-suite') . '</button><span id="hccs-history-page" class="hccs-muted">1</span><button type="button" class="hccs-button" id="hccs-history-next" disabled>' . esc_html__('Next', 'helpcenter-communication-suite') . '</button></div></section>';
        echo '<script type="application/json" id="hccs-notification-center-config">' . wp_json_encode($notification_api) . '</script>';
        echo '<div class="hccs-internal-layout"><aside class="hccs-panel"><h2>' . esc_html__('Team conversations', 'helpcenter-communication-suite') . '</h2>';
        if (!$conversations) echo '<p class="hccs-muted">' . esc_html__('No internal conversations yet. Start a direct message below.', 'helpcenter-communication-suite') . '</p>';
        foreach ($conversations as $conversation) {
            $id = (int) $conversation['conversation_id'];
            $label = $conversation['conversation_type'] === 'group' ? $conversation['title'] : self::direct_conversation_title($id, $user_id);
            $url = add_query_arg(array('tab'=>'internal','conversation'=>$id), home_url('/communication/agent/'));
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
                echo '<section class="hccs-group-members"><strong>' . esc_html__('Group members', 'helpcenter-communication-suite') . '</strong><ul>';
                foreach ($members as $member) {
                    echo '<li><span>' . esc_html($member['display_name'] ?: $member['user_email']) . ($member['role'] === 'owner' ? ' · ' . esc_html__('Creator', 'helpcenter-communication-suite') : '') . '</span>';
                    if (HCCS_Authorization::can_manage_suite() && $member['role'] !== 'owner') {
                        echo '<form method="post">';
                        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                        echo '<input type="hidden" name="hccs_internal_action" value="group_remove"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="member_user_id" value="' . esc_attr((string)$member['user_id']) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</li>';
                }
                echo '</ul>';
                if (HCCS_Authorization::can_manage_suite()) {
                    $member_ids = array_map(static function($member) { return (int)$member['user_id']; }, $members);
                    echo '<form method="post" class="hccs-internal-form"><input type="hidden" name="hccs_internal_action" value="group_add"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<label>' . esc_html__('Add an agent', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
                    foreach ($agents as $agent) {
                        if (in_array((int)$agent->ID, $member_ids, true)) continue;
                        echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Add to group', 'helpcenter-communication-suite') . '</button></form>';
                }
                echo '</section>';
            }
            $last_message_id = $messages ? (int) end($messages)['message_id'] : 0;
            echo '<div class="hccs-message-list" id="hccs-message-list" data-last-message-id="' . esc_attr((string)$last_message_id) . '">';
            if (!$messages) echo '<p class="hccs-muted">' . esc_html__('No messages yet. Send the first message.', 'helpcenter-communication-suite') . '</p>';
            foreach ($messages as $message) {
                $mine = (int)$message['sender_user_id'] === $user_id;
                echo '<article class="hccs-message ' . ($mine ? 'mine' : '') . '"><small>' . esc_html($message['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['message_body'])) . '</div>';
                foreach (($message['attachments'] ?? array()) as $attachment) {
                    if ($attachment['scan_status'] === 'clean') {
                        $download = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/internal-attachments/' . (int)$attachment['attachment_id']));
                        echo '<p class="hccs-internal-attachment"><a href="' . esc_url($download) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int)$attachment['file_size'])) . '</small></p>';
                    } else {
                        echo '<p class="hccs-internal-attachment hccs-attachment-pending">' . esc_html($attachment['file_name']) . ' · ' . esc_html($attachment['scan_status'] === 'quarantined' ? __('Quarantined — download blocked', 'helpcenter-communication-suite') : __('Security scan pending — download blocked', 'helpcenter-communication-suite')) . '</p>';
                    }
                }
                echo '</article>';
            }
            echo '</div><form method="post" enctype="multipart/form-data" class="hccs-internal-compose">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<input type="hidden" name="hccs_internal_action" value="send"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><textarea name="message_body" rows="4" maxlength="20000" placeholder="' . esc_attr__('Write an internal message…', 'helpcenter-communication-suite') . '"></textarea><label class="hccs-internal-file-label">' . esc_html__('Attach a file (maximum 5 MB)', 'helpcenter-communication-suite') . '<input type="file" name="internal_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button class="hccs-button" type="submit">' . esc_html__('Send message', 'helpcenter-communication-suite') . '</button></form>';
        } else {
            echo '<h2>' . esc_html__('Internal messages', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select a conversation or start a direct message with another HelpCenter agent. Internal messages are visible only to conversation participants.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($conversation_error === '') {
            $config = array(
                'endpoint'=>rest_url('hccs/v1/agent/internal-updates'),
                'nonce'=>wp_create_nonce('wp_rest'),
                'conversationId'=>$conversation_id,
                'userId'=>$user_id,
                'lastMessageId'=>isset($last_message_id)?$last_message_id:0,
                'lastNotificationId'=>$notifications ? max(array_map(static function($item){return (int)$item['notification_id'];},$notifications)) : 0,
                'labels'=>array('former'=>__('Former user','helpcenter-communication-suite'),'pending'=>__('Security scan pending — download blocked','helpcenter-communication-suite'),'quarantined'=>__('Quarantined — download blocked','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-internal-live-config">' . wp_json_encode($config) . '</script>';
            $live_script = <<<'HCCSJS'
(function(){const cfgNode=document.getElementById("hccs-internal-live-config");if(!cfgNode)return;let cfg;try{cfg=JSON.parse(cfgNode.textContent)}catch(e){return}const list=document.getElementById("hccs-message-list"),noticeList=document.getElementById("hccs-notification-list"),total=document.getElementById("hccs-unread-total"),enable=document.getElementById("hccs-enable-desktop-notifications");let lastId=Number((list&&list.dataset.lastMessageId)||cfg.lastMessageId||0),lastNotice=Number(cfg.lastNotificationId||0),busy=false;const esc=(v)=>String(v==null?"":v);function appendMessage(m){const article=document.createElement("article");article.className="hccs-message"+(Number(m.sender_user_id)===Number(cfg.userId)?" mine":"");const meta=document.createElement("small");meta.textContent=esc(m.display_name||cfg.labels.former)+" · "+esc(m.created_at);article.appendChild(meta);const body=document.createElement("div");body.textContent=esc(m.message_body);article.appendChild(body);(m.attachments||[]).forEach(a=>{const p=document.createElement("p");p.className="hccs-internal-attachment";if(a.scan_status==="clean"){const link=document.createElement("a");link.textContent=esc(a.file_name);link.href=cfg.endpoint.replace(/agent\/internal-updates.*/,"agent/internal-attachments/"+Number(a.attachment_id))+"?_wpnonce="+encodeURIComponent(cfg.nonce);p.appendChild(link)}else{p.textContent=esc(a.file_name)+" · "+(a.scan_status==="quarantined"?cfg.labels.quarantined:cfg.labels.pending)}article.appendChild(p)});if(list)list.appendChild(article);}function renderNotices(items){if(!noticeList)return;noticeList.replaceChildren();const emptyNotice=document.getElementById("hccs-notification-empty");if(emptyNotice)emptyNotice.remove();items.forEach(n=>{const li=document.createElement("li"),a=document.createElement("a"),strong=document.createElement("strong"),span=document.createElement("span"),small=document.createElement("small");a.href=location.pathname+"?tab=internal&conversation="+Number(n.conversation_id);strong.textContent=esc(n.conversation_label||n.title||"Internal conversation");span.textContent=esc(n.display_name||cfg.labels.former)+": "+esc(n.message_body).slice(0,120);small.textContent=esc(n.created_at);a.append(strong,span,small);li.appendChild(a);noticeList.appendChild(li);const id=Number(n.notification_id);lastNotice=Math.max(lastNotice,id)})}async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("conversation_id",String(cfg.conversationId));url.searchParams.set("after_message_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(response.status===401||response.status===403)return;if(!response.ok)return;const data=await response.json();const wasAtBottom=list?list.scrollHeight-list.scrollTop-list.clientHeight<80:false;(data.messages||[]).forEach(m=>{appendMessage(m);lastId=Math.max(lastId,Number(m.message_id)||0)});if(list)list.dataset.lastMessageId=String(lastId);renderNotices(data.notifications||[]);if(total)total.textContent=String(data.unread_total||0);if(list&&(data.messages||[]).length){const empty=list.querySelector(".hccs-muted");if(empty)empty.remove();if(wasAtBottom)list.scrollTop=list.scrollHeight}}catch(e){}finally{busy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled": "Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,7000)})();
HCCSJS;
            echo '<script>' . $live_script . '</script>';
        }
        $notification_center_script = <<<'HCCSNOTICES'
(function(){const node=document.getElementById("hccs-notification-center-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}const byId=id=>document.getElementById(id),historyList=byId("hccs-notification-history"),count=byId("hccs-history-count"),pageLabel=byId("hccs-history-page"),prev=byId("hccs-history-prev"),next=byId("hccs-history-next"),inApp=byId("hccs-pref-in-app"),desktop=byId("hccs-pref-desktop"),status=byId("hccs-pref-status");let page=1,pages=1,busy=false;const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};function request(url,options){return fetch(url,Object.assign({credentials:"same-origin",headers},options||{}))}function setText(el,value){if(el)el.textContent=value==null?"":String(value)}async function loadPreferences(){try{const r=await request(cfg.preferences);if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app}catch(e){setText(status,"Could not load preferences.")}}async function savePreferences(){const button=byId("hccs-pref-save");button.disabled=true;setText(status,"Saving…");try{const r=await request(cfg.preferences,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({internal_in_app:inApp.checked,desktop:desktop.checked})});if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app;setText(status,"Preferences saved. Refresh the workspace for desktop alert changes to take effect.")}catch(e){setText(status,"Could not save preferences. Please retry.")}finally{button.disabled=false}}function render(items){historyList.replaceChildren();if(!items.length){const li=document.createElement("li");li.className="hccs-muted";li.textContent="No notification history yet.";historyList.appendChild(li);return}items.forEach(item=>{const li=document.createElement("li");li.className="hccs-history-item"+(Number(item.is_read)?" read":" unread");const top=document.createElement("div"),strong=document.createElement("strong"),state=document.createElement("span"),preview=document.createElement("p"),meta=document.createElement("small"),link=document.createElement("a");strong.textContent=item.conversation_label||item.title||"Internal conversation";state.textContent=Number(item.is_read)?"Read":"Unread";state.className="hccs-history-state";top.append(strong,state);preview.textContent=(item.display_name||"Teammate")+": "+String(item.message_body||"").slice(0,180);meta.textContent=item.created_at||"";link.href=location.pathname+"?tab=internal&conversation="+Number(item.conversation_id);link.textContent="Open conversation";li.append(top,preview,meta,link);historyList.appendChild(li)})}async function loadHistory(target){if(busy)return;busy=true;historyList.textContent="Loading…";try{const url=new URL(cfg.history,location.href);url.searchParams.set("page",String(target));url.searchParams.set("per_page","20");const r=await request(url.toString());if(!r.ok)throw new Error();const data=await r.json();page=Number(data.page)||target;pages=Number(data.pages)||1;render(data.items||[]);setText(count,(Number(data.total)||0)+" notifications");setText(pageLabel,"Page "+page+" of "+Math.max(1,pages));prev.disabled=page<=1;next.disabled=page>=pages}catch(e){historyList.textContent="Notification history could not be loaded. Refresh to retry."}finally{busy=false}}async function markAll(){const button=byId("hccs-notification-mark-all");button.disabled=true;try{const r=await request(cfg.read,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!r.ok)throw new Error();await loadHistory(page);const badge=byId("hccs-unread-total");if(badge)badge.textContent="0";const list=byId("hccs-notification-list");if(list)list.textContent="You are all caught up.";setText(status,"All notifications marked as read.")}catch(e){setText(status,"Could not mark notifications as read.")}finally{button.disabled=false}}byId("hccs-pref-save").addEventListener("click",savePreferences);byId("hccs-notification-mark-all").addEventListener("click",markAll);prev.addEventListener("click",()=>loadHistory(page-1));next.addEventListener("click",()=>loadHistory(page+1));loadPreferences();loadHistory(1)})();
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

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span>';
        if ($area === 'agent') {
            echo '<span id="hccs-live-presence" class="hccs-live-presence" aria-live="polite"><i></i>' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span><a class="hccs-header-alerts" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal alerts', 'helpcenter-communication-suite') . ' <b id="hccs-header-unread">0</b></a><button type="button" id="hccs-header-enable-alerts" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
        }
        echo '<a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
        if ($area === 'agent') {
            $config = array('presenceEndpoint'=>rest_url('hccs/v1/agent/presence-heartbeat'),'updatesEndpoint'=>rest_url('hccs/v1/agent/internal-updates'),'preferencesEndpoint'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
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
            .hccs-presence-panel{margin-top:0}.hccs-presence-panel .hccs-form{grid-template-columns:minmax(200px,1fr) minmax(200px,1fr) auto;align-items:end}.hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-route-form{display:grid;grid-template-columns:minmax(180px,1.4fr) minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;padding:12px 0;border-bottom:1px solid #edf1f6}.hccs-route-form select,.hccs-member-form select,.hccs-capacity-label input{height:42px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;background:#fff;font:inherit;min-width:0}.hccs-capacity-label{display:flex;align-items:center;gap:8px;font-size:13px}.hccs-capacity-label input{width:76px;height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 8px}.hccs-route-form small{display:block;color:#64748b;margin-top:3px}.hccs-member-form{margin-top:18px;padding-top:16px;border-top:1px solid #edf1f6}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer}@media(max-width:760px){.hccs-route-form{grid-template-columns:1fr}.hccs-route-form button{justify-self:start}}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-notification-center{margin-top:18px}.hccs-notification-center-head,.hccs-notification-history-head,.hccs-history-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px}.hccs-notification-center-head h2,.hccs-notification-history-head h3{margin:0}.hccs-notification-preferences{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 0;border-top:1px solid #edf1f6;border-bottom:1px solid #edf1f6;margin:16px 0}.hccs-notification-preferences label{display:flex;align-items:center;gap:7px;font-size:13px;color:#40516b}.hccs-notification-preferences input{accent-color:#175cd3}.hccs-notification-preferences #hccs-pref-status{font-size:12px;color:#64748b}.hccs-notification-history-head{margin:8px 0}.hccs-history-list{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-history-item{padding:13px;border:1px solid #e5ebf3;border-radius:9px}.hccs-history-item>div{display:flex;justify-content:space-between;gap:12px}.hccs-history-item p{margin:7px 0;color:#53647a;overflow-wrap:anywhere}.hccs-history-item small{display:block;color:#7a8798;margin-bottom:5px}.hccs-history-item a{font-size:12px;color:#175cd3;text-decoration:none}.hccs-history-state{font-size:11px;color:#64748b}.hccs-history-item.unread{border-left:3px solid #175cd3}.hccs-history-pagination{justify-content:flex-end;margin-top:14px}.hccs-history-pagination .hccs-button{padding:8px 12px;font-size:12px}.hccs-history-pagination button:disabled{opacity:.45;cursor:not-allowed}.hccs-internal-notifications{margin-top:0;margin-bottom:20px;padding:18px 22px}.hccs-internal-notifications h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}.hccs-unread-total{display:inline-flex;align-items:center;justify-content:center;min-width:23px;height:23px;padding:0 7px;border-radius:20px;background:#eaf2ff;color:#175cd3;font-size:12px}.hccs-internal-notifications ul{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-internal-notifications li a{display:grid;gap:3px;padding:10px 12px;border:1px solid #e6edf6;border-radius:9px;text-decoration:none;color:#26364d}.hccs-internal-notifications li a:hover{background:#f7faff}.hccs-internal-notifications li span,.hccs-internal-notifications li small{color:#64748b;font-size:12px}.hccs-internal-layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:18px;align-items:start}.hccs-internal-row{display:block;padding:12px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-internal-row.active{background:#eef4ff;border-radius:8px;padding-left:10px}.hccs-internal-row strong,.hccs-internal-row span,.hccs-internal-row small{display:block}.hccs-internal-row span{margin:5px 0;color:#65748a;font-size:13px}.hccs-internal-row small{font-size:11px;color:#7a8798}.hccs-unread{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;border-radius:12px;background:#175cd3;color:#fff;font-size:11px;font-style:normal;margin-left:6px}.hccs-internal-form{display:grid;gap:9px;margin:10px 0 20px}.hccs-internal-form input,.hccs-internal-form select,.hccs-internal-compose textarea,.hccs-internal-file-label input{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit}.hccs-internal-file-label{display:grid;gap:6px;color:#65748a;font-size:12px}.hccs-internal-attachment{margin:8px 0 0;padding:8px 10px;border:1px solid #e1e8f2;border-radius:8px;background:#fff;font-size:13px}.hccs-internal-attachment a{color:#175cd3;text-decoration:none}.hccs-attachment-pending{color:#8a4b08}.hccs-internal-detail{min-height:460px}.hccs-group-members{padding:14px;margin:0 0 16px;border:1px solid #e1e8f2;border-radius:10px;background:#fafcff}.hccs-group-members ul{list-style:none;padding:0;margin:8px 0}.hccs-group-members li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf1f6}.hccs-group-members li:last-child{border-bottom:0}.hccs-group-members .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-members label{display:grid;gap:6px;font-size:13px}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer;font:inherit;font-size:13px}.hccs-internal-compose{display:grid;gap:10px}.hccs-internal-compose button{justify-self:end}.hccs-message.mine{background:#f0f6ff;border-color:#d7e5ff}@media(max-width:760px){.hccs-internal-layout{grid-template-columns:1fr}}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-attachments{margin-top:12px;padding-top:10px;border-top:1px solid #edf1f6}.hccs-attachments ul{margin:7px 0 0;padding-left:20px}.hccs-attachments li{margin:5px 0}.hccs-attachments a{color:#175cd3;text-decoration:none}.hccs-attachments small{color:#7a8798}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-presence-panel .hccs-form{grid-template-columns:1fr}.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}


            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}
, 'index.php?hccs_portal=agent', 'top');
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
                wp_safe_redirect(home_url('/communication/agent/'));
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
            if (HCCS_Authorization::can_manage_suite($user)) return home_url('/communication/admin/');
            if (HCCS_Authorization::can_access_agent_workspace($user)) return home_url('/communication/agent/');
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
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $login = home_url('/communication/' . $area . '/login/');
        if (!is_user_logged_in()) {
            wp_safe_redirect($login);
            exit;
        }
        if (!$authorized) {
            wp_die(esc_html__('You do not have permission to access this Communication Suite workspace.', 'helpcenter-communication-suite'), esc_html__('Access denied', 'helpcenter-communication-suite'), array('response' => 403));
        }
        self::workspace_page($area);
        exit;
    }

    private static function login_page(string $area): void {
        $authorized = $area === 'admin' ? HCCS_Authorization::can_manage_suite() : HCCS_Authorization::can_access_agent_workspace();
        $title = $area === 'admin' ? __('Administrator sign in', 'helpcenter-communication-suite') : __('Agent sign in', 'helpcenter-communication-suite');
        $error = '';
        if (is_user_logged_in() && $authorized) {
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
            } elseif (!($area === 'admin' ? HCCS_Authorization::can_manage_suite($user) : HCCS_Authorization::can_access_agent_workspace($user))) {
                wp_logout();
                $error = __('This account is not authorized for this sign-in area.', 'helpcenter-communication-suite');
            } else {
                wp_safe_redirect(home_url('/communication/' . $area . '/'));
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
        if (!in_array($view, array('overview', 'inboxes', 'teams'), true)) $view = 'overview';
        $notice = '';
        $notice_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hccs_portal_action'])) {
            if (!HCCS_Authorization::can_manage_suite()) {
                wp_die(esc_html__('You cannot manage inboxes.', 'helpcenter-communication-suite'), '', array('response' => 403));
            }
            $action = sanitize_key(wp_unslash($_POST['hccs_portal_action']));
            if ($action === 'create_inbox') {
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
                    $result = HCCS_Teams::save_member(absint($_POST['team_id'] ?? 0), absint($_POST['user_id'] ?? 0), !empty($_POST['is_manager']), !empty($_POST['is_eligible']));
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
                } elseif ($action === 'create_pool') {
                    $result = HCCS_Teams::create_pool(array('pool_name' => wp_unslash($_POST['pool_name'] ?? ''), 'pool_key' => wp_unslash($_POST['pool_key'] ?? '')));
                    $notice = is_wp_error($result) ? $result->get_error_message() : __('The named agent pool has been created.', 'helpcenter-communication-suite');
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($view === 'overview' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/admin/')) . '">' . esc_html__('Overview', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'inboxes' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'inboxes', home_url('/communication/admin/'))) . '">' . esc_html__('Email inboxes', 'helpcenter-communication-suite') . '</a><a class="' . ($view === 'teams' ? 'active' : '') . '" href="' . esc_url(add_query_arg('view', 'teams', home_url('/communication/admin/'))) . '">' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</a></nav>';
        if ($notice !== '') echo '<div class="hccs-notice ' . esc_attr($notice_type) . '">' . esc_html($notice) . '</div>';

        if ($view === 'inboxes') {
            self::admin_inboxes_screen();
        } elseif ($view === 'teams') {
            self::admin_teams_screen();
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

    private static function admin_teams_screen(): void {
        $teams = HCCS_Teams::all();
        $pools = HCCS_Teams::all_pools();
        $agents = HCCS_Teams::eligible_agents();
        $presence_by_user = array();
        foreach (HCCS_Teams::agent_presence() as $presence_row) $presence_by_user[(int)$presence_row['user_id']] = $presence_row;
        $inboxes = HCCS_Inboxes::all();
        $routes = array();
        foreach (HCCS_Teams::routes() as $route) $routes[(int) $route['inbox_id']] = $route;

        echo '<h1>' . esc_html__('Teams & agents', 'helpcenter-communication-suite') . '</h1><p class="hccs-muted">' . esc_html__('Build email-handling teams from existing HelpCenter support-agent accounts. These memberships and inbox routes affect Communication Suite email only; HCK ticket assignments and roles are not changed.', 'helpcenter-communication-suite') . '</p>';
        echo '<section class="hccs-panel"><h2>' . esc_html__('Create an email team', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_team"><label>' . esc_html__('Team name', 'helpcenter-communication-suite') . '<input name="team_name" type="text" maxlength="100" placeholder="Customer Support" required></label><button class="hccs-button" type="submit">' . esc_html__('Create team', 'helpcenter-communication-suite') . '</button></form></section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Inbox routing', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Choose which email team receives each inbox, use a shared agent pool, or keep assignment manual. Saving a route changes only future routing configuration; it does not move existing threads.', 'helpcenter-communication-suite') . '</p>';
        if (!$inboxes) echo '<p class="hccs-muted">' . esc_html__('Register an inbox before configuring its route.', 'helpcenter-communication-suite') . '</p>';
        foreach ($inboxes as $inbox) {
            $iid = (int) $inbox['inbox_id'];
            $route = $routes[$iid] ?? array('route_mode' => $inbox['routing_mode'], 'team_id' => 0, 'pool_key' => '');
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_inbox_route"><input type="hidden" name="inbox_id" value="' . esc_attr((string) $iid) . '"><strong>' . esc_html($inbox['email_address']) . '</strong><select name="route_mode"><option value="team" ' . selected($route['route_mode'], 'team', false) . '>' . esc_html__('Specific team', 'helpcenter-communication-suite') . '</option><option value="pool" ' . selected($route['route_mode'], 'pool', false) . '>' . esc_html__('Named agent pool', 'helpcenter-communication-suite') . '</option><option value="shared_pool" ' . selected($route['route_mode'], 'shared_pool', false) . '>' . esc_html__('Shared agent pool', 'helpcenter-communication-suite') . '</option><option value="manual" ' . selected($route['route_mode'], 'manual', false) . '>' . esc_html__('Manual assignment', 'helpcenter-communication-suite') . '</option></select><select name="team_id"><option value="0">' . esc_html__('Select team', 'helpcenter-communication-suite') . '</option>';
            foreach ($teams as $team) echo '<option value="' . esc_attr((string) $team['team_id']) . '" ' . selected((int) ($route['team_id'] ?? 0), (int) $team['team_id'], false) . '>' . esc_html($team['team_name']) . '</option>';
            echo '</select><select name="pool_key"><option value="">' . esc_html__('Select named pool', 'helpcenter-communication-suite') . '</option>';
            foreach ($pools as $pool) echo '<option value="' . esc_attr($pool['pool_key']) . '" ' . selected((string) ($route['pool_key'] ?? ''), (string) $pool['pool_key'], false) . '>' . esc_html($pool['pool_name']) . '</option>';
            echo '</select><button class="hccs-button" type="submit">' . esc_html__('Save route', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<section class="hccs-panel"><h2>' . esc_html__('Create a named agent pool', 'helpcenter-communication-suite') . '</h2><form method="post" class="hccs-form">';
        wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
        echo '<input type="hidden" name="hccs_portal_action" value="create_pool"><label>' . esc_html__('Pool name', 'helpcenter-communication-suite') . '<input name="pool_name" type="text" maxlength="100" required placeholder="General Support"></label><label>' . esc_html__('Pool key (optional)', 'helpcenter-communication-suite') . '<input name="pool_key" type="text" maxlength="90" placeholder="general-support"></label><button class="hccs-button" type="submit">' . esc_html__('Create pool', 'helpcenter-communication-suite') . '</button></form></section>';
        echo '<h2>' . esc_html__('Named agent pools', 'helpcenter-communication-suite') . '</h2>';
        if (!$pools) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No named pools have been created.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($pools as $pool) {
            echo '<section class="hccs-panel"><h3>' . esc_html($pool['pool_name']) . '</h3><p class="hccs-muted">' . esc_html($pool['pool_key']) . ' · ' . sprintf(esc_html__('%d members', 'helpcenter-communication-suite'), (int) $pool['member_count']) . '</p>';
            if (!empty($pool['members'])) {
                echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
                foreach ($pool['members'] as $member) {
                    echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                    wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                    echo '<input type="hidden" name="hccs_portal_action" value="remove_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_pool_member"><input type="hidden" name="pool_key" value="' . esc_attr($pool['pool_key']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><label class="hccs-checks"><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label><button class="hccs-button" type="submit">' . esc_html__('Add / update pool member', 'helpcenter-communication-suite') . '</button></form></section>';
        }

        echo '<section class="hccs-panel"><h2>' . esc_html__('Agent email availability & capacity', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Only agents marked Available can receive automatic email assignments. Away and Unavailable agents are excluded. Capacity counts open and pending email threads across all inboxes; HCK ticket workload is not included.', 'helpcenter-communication-suite') . '</p>';
        foreach (HCCS_Teams::agent_presence() as $agent_presence) {
            echo '<form method="post" class="hccs-route-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_agent_presence"><input type="hidden" name="user_id" value="' . esc_attr((string) $agent_presence['user_id']) . '"><div><strong>' . esc_html($agent_presence['display_name']) . '</strong><small>' . esc_html($agent_presence['user_email']) . '</small></div><select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select><label class="hccs-capacity-label">' . esc_html__('Max open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form>';
        }
        echo '</section>';

        echo '<h2>' . esc_html__('Email teams', 'helpcenter-communication-suite') . '</h2>';
        if (!$teams) echo '<section class="hccs-panel"><p class="hccs-muted">' . esc_html__('No email teams have been created yet.', 'helpcenter-communication-suite') . '</p></section>';
        foreach ($teams as $team) {
            echo '<section class="hccs-panel"><h3>' . esc_html($team['team_name']) . '</h3><p class="hccs-muted">' . sprintf(esc_html__('%1$d agents · %2$d team managers', 'helpcenter-communication-suite'), (int) $team['member_count'], (int) $team['manager_count']) . '</p>';
            echo '<div class="hccs-table-wrap"><table class="hccs-table"><thead><tr><th>' . esc_html__('Agent', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Workspace presence', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Team role', 'helpcenter-communication-suite') . '</th><th>' . esc_html__('Routing eligible', 'helpcenter-communication-suite') . '</th><th></th></tr></thead><tbody>';
            foreach ($team['members'] as $member) {
                        $agent_presence = $presence_by_user[(int)$member['user_id']] ?? array('online'=>false,'availability_status'=>'unavailable','last_seen_at'=>null);
                $workspace_state = !empty($agent_presence['online']) ? __('Online', 'helpcenter-communication-suite') : __('Offline', 'helpcenter-communication-suite');
                $availability_label = ucfirst((string)$agent_presence['availability_status']);
                echo '<tr><td>' . esc_html($member['display_name']) . '</td><td>' . esc_html($member['user_email']) . '</td><td><span class="hccs-presence-pill ' . (!empty($agent_presence['online']) ? 'online' : 'offline') . '">' . esc_html($workspace_state) . '</span>' . (!empty($agent_presence['last_seen_at']) ? '<small> · ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $agent_presence['last_seen_at'], true)) . '</small>' : '') . '</td><td>' . esc_html($availability_label) . '</td><td>' . (!empty($member['is_manager']) ? esc_html__('Manager', 'helpcenter-communication-suite') : esc_html__('Agent', 'helpcenter-communication-suite')) . '</td><td>' . (!empty($member['is_eligible']) ? esc_html__('Yes', 'helpcenter-communication-suite') : esc_html__('No', 'helpcenter-communication-suite')) . '</td><td><form method="post">';
                wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
                echo '<input type="hidden" name="hccs_portal_action" value="remove_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><input type="hidden" name="user_id" value="' . esc_attr((string) $member['user_id']) . '"><button type="submit" class="hccs-link-button">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form></td></tr>';
            }
            if (!$team['members']) echo '<tr><td colspan="7">' . esc_html__('No agents have been added to this team.', 'helpcenter-communication-suite') . '</td></tr>';
            echo '</tbody></table></div>';
            echo '<form method="post" class="hccs-form hccs-member-form">';
            wp_nonce_field('hccs_portal_team', 'hccs_team_nonce');
            echo '<input type="hidden" name="hccs_portal_action" value="save_team_member"><input type="hidden" name="team_id" value="' . esc_attr((string) $team['team_id']) . '"><label>' . esc_html__('Existing HelpCenter agent', 'helpcenter-communication-suite') . '<select name="user_id" required><option value="">' . esc_html__('Select an agent', 'helpcenter-communication-suite') . '</option>';
            foreach ($agents as $agent) echo '<option value="' . esc_attr((string) $agent->ID) . '">' . esc_html($agent->display_name . ' · ' . $agent->user_email) . '</option>';
            echo '</select></label><div class="hccs-checks"><label><input type="checkbox" name="is_manager" value="1"> ' . esc_html__('Team manager', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" name="is_eligible" value="1" checked> ' . esc_html__('Eligible for automatic assignment', 'helpcenter-communication-suite') . '</label></div><button class="hccs-button" type="submit">' . esc_html__('Add / update agent', 'helpcenter-communication-suite') . '</button></form></section>';
        }
        if (!$agents) echo '<p class="hccs-muted">' . esc_html__('No existing HelpCenter support-agent accounts were found. Create or authorize agents in HelpCenter first; this plugin will not create WordPress users or roles.', 'helpcenter-communication-suite') . '</p>';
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

    private static function agent_workspace(): void {
        $user_id = get_current_user_id();
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'assigned'));
        if (!in_array($tab, array('assigned', 'closed', 'internal'), true)) $tab = 'assigned';
        if ($tab === 'internal') {
            self::internal_chat_workspace($user_id);
            return;
        }
        $thread_id = absint($_GET['thread'] ?? 0);
        $presence_notice = '';
        $presence_error = '';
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
                    wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'presence' => 'saved'), home_url('/communication/agent/')));
                    exit;
                }
            }
        }
        $agent_presence = HCCS_Teams::get_agent_presence($user_id);
        $rows = HCCS_Threads::for_agent($user_id, $tab);
        $thread = null;
        $thread_messages = array();
        $thread_error = '';

        if ($thread_id) {
            $detail = HCCS_Threads::get_for_agent($thread_id, $user_id);
            if (is_wp_error($detail)) {
                $thread_error = $detail->get_error_message();
            } else {
                $thread = $detail['thread'];
                $thread_messages = $detail['messages'];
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
                    } else {
                        wp_safe_redirect(add_query_arg(array('tab' => $tab, 'thread' => $thread_id, 'reply' => 'queued'), home_url('/communication/agent/')));
                        exit;
                    }
                }
            }
        }

        self::html_start(__('Agent workspace', 'helpcenter-communication-suite'));
        self::portal_header('agent');
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a class="' . ($tab === 'assigned' ? 'active' : '') . '" href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a class="' . ($tab === 'closed' ? 'active' : '') . '" href="' . esc_url(add_query_arg('tab', 'closed', home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab', 'internal', home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if (isset($_GET['presence']) && sanitize_key(wp_unslash($_GET['presence'])) === 'saved') echo '<div class="hccs-notice">' . esc_html__('Your email availability has been updated.', 'helpcenter-communication-suite') . '</div>';
        if ($presence_error !== '') echo '<div class="hccs-notice error">' . esc_html($presence_error) . '</div>';
        echo '<section class="hccs-panel hccs-presence-panel"><form method="post" class="hccs-form"><input type="hidden" name="hccs_agent_presence" value="1">';
        wp_nonce_field('hccs_agent_presence_' . $user_id, 'hccs_presence_nonce');
        echo '<label>' . esc_html__('Email availability', 'helpcenter-communication-suite') . '<select name="availability_status"><option value="available" ' . selected($agent_presence['availability_status'], 'available', false) . '>' . esc_html__('Available for email', 'helpcenter-communication-suite') . '</option><option value="away" ' . selected($agent_presence['availability_status'], 'away', false) . '>' . esc_html__('Away', 'helpcenter-communication-suite') . '</option><option value="unavailable" ' . selected($agent_presence['availability_status'], 'unavailable', false) . '>' . esc_html__('Unavailable', 'helpcenter-communication-suite') . '</option></select></label><label>' . esc_html__('Maximum open email threads', 'helpcenter-communication-suite') . '<input type="number" name="max_open_threads" min="1" max="500" value="' . esc_attr((string) $agent_presence['max_open_threads']) . '"></label><button class="hccs-button" type="submit">' . esc_html__('Save availability', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('This setting controls new Communication Suite email assignments only. It does not change your HCK ticket availability or existing assignments.', 'helpcenter-communication-suite') . '</p></section>';
        if (isset($_GET['reply']) && sanitize_key(wp_unslash($_GET['reply'])) === 'queued') echo '<div class="hccs-notice">' . esc_html__('Your reply was saved in the WordPress delivery queue.', 'helpcenter-communication-suite') . '</div>';
        echo '<div class="hccs-agent-layout"><section class="hccs-panel"><h1>' . ($tab === 'closed' ? esc_html__('Closed conversations', 'helpcenter-communication-suite') : esc_html__('Assigned conversations', 'helpcenter-communication-suite')) . '</h1>';
        if (!$rows) echo '<p class="hccs-muted">' . esc_html__('No conversations are currently listed in this view.', 'helpcenter-communication-suite') . '</p>';
        foreach ($rows as $row) {
            $id = absint($row['thread_id']);
            $url = add_query_arg(array('tab' => $tab, 'thread' => $id), home_url('/communication/agent/'));
            $customer = $row['customer_name'] ?: $row['customer_email'];
            echo '<a class="hccs-thread-row" href="' . esc_url($url) . '"><strong>' . esc_html($customer) . '</strong><span>' . esc_html($row['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</span><small>#' . esc_html((string) $id) . ' · ' . esc_html($row['priority']) . ' · ' . esc_html($row['status']) . '</small></a>';
        }
        echo '</section><section class="hccs-panel hccs-thread-detail">';
        if ($thread_error !== '') {
            echo '<div class="hccs-notice error">' . esc_html($thread_error) . '</div>';
        } elseif ($thread) {
            echo '<a class="hccs-back" href="' . esc_url($tab === 'closed' ? add_query_arg('tab', 'closed', home_url('/communication/agent/')) : home_url('/communication/agent/')) . '">← ' . esc_html__('Back to conversations', 'helpcenter-communication-suite') . '</a><h2>' . esc_html($thread['subject'] ?: __('(No subject)', 'helpcenter-communication-suite')) . '</h2><p class="hccs-muted">' . esc_html($thread['customer_name'] ?: $thread['customer_email']) . ' · #' . esc_html((string) $thread_id) . ' · ' . esc_html($thread['inbox_email']) . '</p><div class="hccs-message-list">';
            foreach ($thread_messages as $message) {
                echo '<article class="hccs-message"><small>' . esc_html($message['sender_email']) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['text_body'] ?? '')) . '</div>';
                if (!empty($message['attachments'])) {
                    echo '<div class="hccs-attachments"><strong>' . esc_html__('Attachments', 'helpcenter-communication-suite') . '</strong><ul>';
                    foreach ($message['attachments'] as $attachment) {
                        $attachment_id = absint($attachment['attachment_id']);
                        if ($attachment['scan_status'] === 'clean') {
                            $download_url = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/attachments/' . $attachment_id));
                            echo '<li><a href="' . esc_url($download_url) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int) $attachment['file_size'])) . '</small></li>';
                        } elseif ($attachment['scan_status'] === 'quarantined') {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Quarantined — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        } else {
                            echo '<li>' . esc_html($attachment['file_name']) . ' <small>' . esc_html__('Security scan pending — download blocked', 'helpcenter-communication-suite') . '</small></li>';
                        }
                    }
                    echo '</ul></div>';
                }
                echo '</article>';
            }
            echo '</div>';
            if ($tab !== 'closed' && !empty($thread['sending_enabled']) && $thread['reply_policy'] === 'allowed') {
                echo '<form class="hccs-reply-form" method="post" enctype="multipart/form-data">';
                wp_nonce_field('hccs_reply_' . $thread_id, 'hccs_reply_nonce');
                echo '<label>' . esc_html__('Reply to customer', 'helpcenter-communication-suite') . '<textarea name="reply_text" rows="5" maxlength="200000"></textarea></label><label>' . esc_html__('Attach a file (PDF, image, TXT, CSV, DOC/DOCX, XLS/XLSX; max 10 MB)', 'helpcenter-communication-suite') . '<input type="file" name="reply_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button type="submit" name="hccs_agent_reply" value="1">' . esc_html__('Queue reply', 'helpcenter-communication-suite') . '</button></form><p class="hccs-muted">' . esc_html__('Replies and attachments are stored in WordPress. Attachments are sent only after a trusted scanner marks them clean and SMTP2GO is configured.', 'helpcenter-communication-suite') . '</p>';
            } else {
                echo '<p class="hccs-muted">' . esc_html__('Replies are disabled for this inbox or this closed conversation.', 'helpcenter-communication-suite') . '</p>';
            }
        } else {
            echo '<h2>' . esc_html__('Conversation preview', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select one of your assigned conversations to review its customer-visible message history.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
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
                    $result = HCCS_Internal_Messaging::send($conversation_id, $user_id, (string) wp_unslash($_POST['message_body'] ?? ''), isset($_FILES['internal_attachment']) ? $_FILES['internal_attachment'] : array());
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'sent'=>'1'), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'direct') {
                    $result = HCCS_Internal_Messaging::create_direct($user_id, absint($_POST['other_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group') {
                    $ids = array_map('absint', (array) ($_POST['participant_ids'] ?? array()));
                    $result = HCCS_Internal_Messaging::create_group($user_id, sanitize_text_field(wp_unslash($_POST['group_title'] ?? '')), $ids);
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else {
                        wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>(int)$result), home_url('/communication/agent/')));
                        exit;
                    }
                } elseif ($action === 'group_add') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::add_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
                } elseif ($action === 'group_remove') {
                    $conversation_id = absint($_POST['conversation_id'] ?? 0);
                    $result = HCCS_Internal_Messaging::remove_group_participant($conversation_id, absint($_POST['member_user_id'] ?? 0));
                    if (is_wp_error($result)) $error = $result->get_error_message();
                    else { wp_safe_redirect(add_query_arg(array('tab'=>'internal','conversation'=>$conversation_id,'members_updated'=>'1'), home_url('/communication/agent/'))); exit; }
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
        echo '<main class="hccs-workspace"><nav class="hccs-nav"><a href="' . esc_url(home_url('/communication/agent/')) . '">' . esc_html__('Assigned to me', 'helpcenter-communication-suite') . '</a><a href="' . esc_url(add_query_arg('tab','closed',home_url('/communication/agent/'))) . '">' . esc_html__('Closed conversations', 'helpcenter-communication-suite') . '</a><a class="active" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal chat', 'helpcenter-communication-suite') . '</a></nav>';
        if ($error !== '') echo '<div class="hccs-notice error">' . esc_html($error) . '</div>';
        if (isset($_GET['sent'])) echo '<div class="hccs-notice">' . esc_html__('Internal message sent.', 'helpcenter-communication-suite') . '</div>';
        if (isset($_GET['members_updated'])) echo '<div class="hccs-notice">' . esc_html__('Group membership updated.', 'helpcenter-communication-suite') . '</div>';
        echo '<section id="hccs-internal-notifications" class="hccs-panel hccs-internal-notifications"><h2>' . esc_html__('Unread internal notifications', 'helpcenter-communication-suite') . ' <span id="hccs-unread-total" class="hccs-unread-total">' . esc_html((string)count($notifications)) . '</span> <button type="button" id="hccs-enable-desktop-notifications" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button></h2>';
        if (!$notifications) echo '<p class="hccs-muted" id="hccs-notification-empty">' . esc_html__('You are all caught up.', 'helpcenter-communication-suite') . '</p>';
        echo '<ul id="hccs-notification-list">';
        foreach ($notifications as $notification) {
            $target_id = (int)$notification['conversation_id'];
            $label = $notification['conversation_type'] === 'group' ? $notification['title'] : self::direct_conversation_title($target_id, $user_id);
            $target_url = add_query_arg(array('tab'=>'internal','conversation'=>$target_id), home_url('/communication/agent/'));
            $preview = wp_trim_words((string)$notification['message_body'], 14);
            echo '<li><a href="' . esc_url($target_url) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($notification['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ': ' . esc_html($preview) . '</span><small>' . esc_html($notification['created_at']) . '</small></a></li>';
        }
        echo '</ul>';
        echo '</section>';
        $notification_api = array('history'=>rest_url('hccs/v1/agent/notification-history'),'read'=>rest_url('hccs/v1/agent/notification-read'),'preferences'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
        echo '<section class="hccs-panel hccs-notification-center" id="hccs-notification-center"><div class="hccs-notification-center-head"><div><h2>' . esc_html__('Notification settings & history', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Manage your internal alerts and review previous notifications.', 'helpcenter-communication-suite') . '</p></div><button type="button" class="hccs-button" id="hccs-notification-mark-all">' . esc_html__('Mark all as read', 'helpcenter-communication-suite') . '</button></div><div class="hccs-notification-preferences"><label><input type="checkbox" id="hccs-pref-in-app" checked> ' . esc_html__('Show in-app internal notifications', 'helpcenter-communication-suite') . '</label><label><input type="checkbox" id="hccs-pref-desktop" checked> ' . esc_html__('Allow desktop notifications', 'helpcenter-communication-suite') . '</label><button type="button" class="hccs-button" id="hccs-pref-save">' . esc_html__('Save preferences', 'helpcenter-communication-suite') . '</button><span id="hccs-pref-status" role="status" aria-live="polite"></span></div><div class="hccs-notification-history-head"><h3>' . esc_html__('Notification history', 'helpcenter-communication-suite') . '</h3><span id="hccs-history-count" class="hccs-muted"></span></div><ol id="hccs-notification-history" class="hccs-history-list"><li class="hccs-muted">' . esc_html__('Loading notification history…', 'helpcenter-communication-suite') . '</li></ol><div class="hccs-history-pagination"><button type="button" class="hccs-button" id="hccs-history-prev" disabled>' . esc_html__('Previous', 'helpcenter-communication-suite') . '</button><span id="hccs-history-page" class="hccs-muted">1</span><button type="button" class="hccs-button" id="hccs-history-next" disabled>' . esc_html__('Next', 'helpcenter-communication-suite') . '</button></div></section>';
        echo '<script type="application/json" id="hccs-notification-center-config">' . wp_json_encode($notification_api) . '</script>';
        echo '<div class="hccs-internal-layout"><aside class="hccs-panel"><h2>' . esc_html__('Team conversations', 'helpcenter-communication-suite') . '</h2>';
        if (!$conversations) echo '<p class="hccs-muted">' . esc_html__('No internal conversations yet. Start a direct message below.', 'helpcenter-communication-suite') . '</p>';
        foreach ($conversations as $conversation) {
            $id = (int) $conversation['conversation_id'];
            $label = $conversation['conversation_type'] === 'group' ? $conversation['title'] : self::direct_conversation_title($id, $user_id);
            $url = add_query_arg(array('tab'=>'internal','conversation'=>$id), home_url('/communication/agent/'));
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
                echo '<section class="hccs-group-members"><strong>' . esc_html__('Group members', 'helpcenter-communication-suite') . '</strong><ul>';
                foreach ($members as $member) {
                    echo '<li><span>' . esc_html($member['display_name'] ?: $member['user_email']) . ($member['role'] === 'owner' ? ' · ' . esc_html__('Creator', 'helpcenter-communication-suite') : '') . '</span>';
                    if (HCCS_Authorization::can_manage_suite() && $member['role'] !== 'owner') {
                        echo '<form method="post">';
                        wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                        echo '<input type="hidden" name="hccs_internal_action" value="group_remove"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><input type="hidden" name="member_user_id" value="' . esc_attr((string)$member['user_id']) . '"><button class="hccs-link-button" type="submit">' . esc_html__('Remove', 'helpcenter-communication-suite') . '</button></form>';
                    }
                    echo '</li>';
                }
                echo '</ul>';
                if (HCCS_Authorization::can_manage_suite()) {
                    $member_ids = array_map(static function($member) { return (int)$member['user_id']; }, $members);
                    echo '<form method="post" class="hccs-internal-form"><input type="hidden" name="hccs_internal_action" value="group_add"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '">';
                    wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
                    echo '<label>' . esc_html__('Add an agent', 'helpcenter-communication-suite') . '<select name="member_user_id" required><option value="">' . esc_html__('Choose an agent', 'helpcenter-communication-suite') . '</option>';
                    foreach ($agents as $agent) {
                        if (in_array((int)$agent->ID, $member_ids, true)) continue;
                        echo '<option value="' . esc_attr((string)$agent->ID) . '">' . esc_html($agent->display_name) . '</option>';
                    }
                    echo '</select></label><button class="hccs-button" type="submit">' . esc_html__('Add to group', 'helpcenter-communication-suite') . '</button></form>';
                }
                echo '</section>';
            }
            $last_message_id = $messages ? (int) end($messages)['message_id'] : 0;
            echo '<div class="hccs-message-list" id="hccs-message-list" data-last-message-id="' . esc_attr((string)$last_message_id) . '">';
            if (!$messages) echo '<p class="hccs-muted">' . esc_html__('No messages yet. Send the first message.', 'helpcenter-communication-suite') . '</p>';
            foreach ($messages as $message) {
                $mine = (int)$message['sender_user_id'] === $user_id;
                echo '<article class="hccs-message ' . ($mine ? 'mine' : '') . '"><small>' . esc_html($message['display_name'] ?: __('Former user', 'helpcenter-communication-suite')) . ' · ' . esc_html($message['created_at']) . '</small><div>' . nl2br(esc_html($message['message_body'])) . '</div>';
                foreach (($message['attachments'] ?? array()) as $attachment) {
                    if ($attachment['scan_status'] === 'clean') {
                        $download = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url('hccs/v1/agent/internal-attachments/' . (int)$attachment['attachment_id']));
                        echo '<p class="hccs-internal-attachment"><a href="' . esc_url($download) . '">' . esc_html($attachment['file_name']) . '</a> <small>' . esc_html(size_format((int)$attachment['file_size'])) . '</small></p>';
                    } else {
                        echo '<p class="hccs-internal-attachment hccs-attachment-pending">' . esc_html($attachment['file_name']) . ' · ' . esc_html($attachment['scan_status'] === 'quarantined' ? __('Quarantined — download blocked', 'helpcenter-communication-suite') : __('Security scan pending — download blocked', 'helpcenter-communication-suite')) . '</p>';
                    }
                }
                echo '</article>';
            }
            echo '</div><form method="post" enctype="multipart/form-data" class="hccs-internal-compose">';
            wp_nonce_field('hccs_internal_chat_' . $user_id, 'hccs_internal_nonce');
            echo '<input type="hidden" name="hccs_internal_action" value="send"><input type="hidden" name="conversation_id" value="' . esc_attr((string)$conversation_id) . '"><textarea name="message_body" rows="4" maxlength="20000" placeholder="' . esc_attr__('Write an internal message…', 'helpcenter-communication-suite') . '"></textarea><label class="hccs-internal-file-label">' . esc_html__('Attach a file (maximum 5 MB)', 'helpcenter-communication-suite') . '<input type="file" name="internal_attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx"></label><button class="hccs-button" type="submit">' . esc_html__('Send message', 'helpcenter-communication-suite') . '</button></form>';
        } else {
            echo '<h2>' . esc_html__('Internal messages', 'helpcenter-communication-suite') . '</h2><p class="hccs-muted">' . esc_html__('Select a conversation or start a direct message with another HelpCenter agent. Internal messages are visible only to conversation participants.', 'helpcenter-communication-suite') . '</p>';
        }
        echo '</section></div></main>';
        if ($conversation_error === '') {
            $config = array(
                'endpoint'=>rest_url('hccs/v1/agent/internal-updates'),
                'nonce'=>wp_create_nonce('wp_rest'),
                'conversationId'=>$conversation_id,
                'userId'=>$user_id,
                'lastMessageId'=>isset($last_message_id)?$last_message_id:0,
                'lastNotificationId'=>$notifications ? max(array_map(static function($item){return (int)$item['notification_id'];},$notifications)) : 0,
                'labels'=>array('former'=>__('Former user','helpcenter-communication-suite'),'pending'=>__('Security scan pending — download blocked','helpcenter-communication-suite'),'quarantined'=>__('Quarantined — download blocked','helpcenter-communication-suite'))
            );
            echo '<script type="application/json" id="hccs-internal-live-config">' . wp_json_encode($config) . '</script>';
            $live_script = <<<'HCCSJS'
(function(){const cfgNode=document.getElementById("hccs-internal-live-config");if(!cfgNode)return;let cfg;try{cfg=JSON.parse(cfgNode.textContent)}catch(e){return}const list=document.getElementById("hccs-message-list"),noticeList=document.getElementById("hccs-notification-list"),total=document.getElementById("hccs-unread-total"),enable=document.getElementById("hccs-enable-desktop-notifications");let lastId=Number((list&&list.dataset.lastMessageId)||cfg.lastMessageId||0),lastNotice=Number(cfg.lastNotificationId||0),busy=false;const esc=(v)=>String(v==null?"":v);function appendMessage(m){const article=document.createElement("article");article.className="hccs-message"+(Number(m.sender_user_id)===Number(cfg.userId)?" mine":"");const meta=document.createElement("small");meta.textContent=esc(m.display_name||cfg.labels.former)+" · "+esc(m.created_at);article.appendChild(meta);const body=document.createElement("div");body.textContent=esc(m.message_body);article.appendChild(body);(m.attachments||[]).forEach(a=>{const p=document.createElement("p");p.className="hccs-internal-attachment";if(a.scan_status==="clean"){const link=document.createElement("a");link.textContent=esc(a.file_name);link.href=cfg.endpoint.replace(/agent\/internal-updates.*/,"agent/internal-attachments/"+Number(a.attachment_id))+"?_wpnonce="+encodeURIComponent(cfg.nonce);p.appendChild(link)}else{p.textContent=esc(a.file_name)+" · "+(a.scan_status==="quarantined"?cfg.labels.quarantined:cfg.labels.pending)}article.appendChild(p)});if(list)list.appendChild(article);}function renderNotices(items){if(!noticeList)return;noticeList.replaceChildren();const emptyNotice=document.getElementById("hccs-notification-empty");if(emptyNotice)emptyNotice.remove();items.forEach(n=>{const li=document.createElement("li"),a=document.createElement("a"),strong=document.createElement("strong"),span=document.createElement("span"),small=document.createElement("small");a.href=location.pathname+"?tab=internal&conversation="+Number(n.conversation_id);strong.textContent=esc(n.conversation_label||n.title||"Internal conversation");span.textContent=esc(n.display_name||cfg.labels.former)+": "+esc(n.message_body).slice(0,120);small.textContent=esc(n.created_at);a.append(strong,span,small);li.appendChild(a);noticeList.appendChild(li);const id=Number(n.notification_id);lastNotice=Math.max(lastNotice,id)})}async function poll(){if(busy||document.hidden)return;busy=true;try{const url=new URL(cfg.endpoint,location.href);url.searchParams.set("conversation_id",String(cfg.conversationId));url.searchParams.set("after_message_id",String(lastId));const response=await fetch(url.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":cfg.nonce,"Accept":"application/json"}});if(response.status===401||response.status===403)return;if(!response.ok)return;const data=await response.json();const wasAtBottom=list?list.scrollHeight-list.scrollTop-list.clientHeight<80:false;(data.messages||[]).forEach(m=>{appendMessage(m);lastId=Math.max(lastId,Number(m.message_id)||0)});if(list)list.dataset.lastMessageId=String(lastId);renderNotices(data.notifications||[]);if(total)total.textContent=String(data.unread_total||0);if(list&&(data.messages||[]).length){const empty=list.querySelector(".hccs-muted");if(empty)empty.remove();if(wasAtBottom)list.scrollTop=list.scrollHeight}}catch(e){}finally{busy=false}}if(enable){enable.addEventListener("click",async()=>{if(!("Notification"in window)){enable.textContent="Desktop alerts unavailable";return}try{const permission=await Notification.requestPermission();enable.textContent=permission==="granted"?"Desktop alerts enabled": "Desktop alerts not enabled"}catch(e){enable.textContent="Desktop alerts unavailable"}});if(window.Notification&&Notification.permission==="granted")enable.textContent="Desktop alerts enabled"}document.addEventListener("visibilitychange",()=>{if(!document.hidden)poll()});poll();window.setInterval(poll,7000)})();
HCCSJS;
            echo '<script>' . $live_script . '</script>';
        }
        $notification_center_script = <<<'HCCSNOTICES'
(function(){const node=document.getElementById("hccs-notification-center-config");if(!node)return;let cfg;try{cfg=JSON.parse(node.textContent)}catch(e){return}const byId=id=>document.getElementById(id),historyList=byId("hccs-notification-history"),count=byId("hccs-history-count"),pageLabel=byId("hccs-history-page"),prev=byId("hccs-history-prev"),next=byId("hccs-history-next"),inApp=byId("hccs-pref-in-app"),desktop=byId("hccs-pref-desktop"),status=byId("hccs-pref-status");let page=1,pages=1,busy=false;const headers={"X-WP-Nonce":cfg.nonce,"Accept":"application/json"};function request(url,options){return fetch(url,Object.assign({credentials:"same-origin",headers},options||{}))}function setText(el,value){if(el)el.textContent=value==null?"":String(value)}async function loadPreferences(){try{const r=await request(cfg.preferences);if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app}catch(e){setText(status,"Could not load preferences.")}}async function savePreferences(){const button=byId("hccs-pref-save");button.disabled=true;setText(status,"Saving…");try{const r=await request(cfg.preferences,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({internal_in_app:inApp.checked,desktop:desktop.checked})});if(!r.ok)throw new Error();const p=await r.json();inApp.checked=!!p.internal_in_app;desktop.checked=!!p.desktop;const panel=byId("hccs-internal-notifications");if(panel)panel.hidden=!p.internal_in_app;setText(status,"Preferences saved. Refresh the workspace for desktop alert changes to take effect.")}catch(e){setText(status,"Could not save preferences. Please retry.")}finally{button.disabled=false}}function render(items){historyList.replaceChildren();if(!items.length){const li=document.createElement("li");li.className="hccs-muted";li.textContent="No notification history yet.";historyList.appendChild(li);return}items.forEach(item=>{const li=document.createElement("li");li.className="hccs-history-item"+(Number(item.is_read)?" read":" unread");const top=document.createElement("div"),strong=document.createElement("strong"),state=document.createElement("span"),preview=document.createElement("p"),meta=document.createElement("small"),link=document.createElement("a");strong.textContent=item.conversation_label||item.title||"Internal conversation";state.textContent=Number(item.is_read)?"Read":"Unread";state.className="hccs-history-state";top.append(strong,state);preview.textContent=(item.display_name||"Teammate")+": "+String(item.message_body||"").slice(0,180);meta.textContent=item.created_at||"";link.href=location.pathname+"?tab=internal&conversation="+Number(item.conversation_id);link.textContent="Open conversation";li.append(top,preview,meta,link);historyList.appendChild(li)})}async function loadHistory(target){if(busy)return;busy=true;historyList.textContent="Loading…";try{const url=new URL(cfg.history,location.href);url.searchParams.set("page",String(target));url.searchParams.set("per_page","20");const r=await request(url.toString());if(!r.ok)throw new Error();const data=await r.json();page=Number(data.page)||target;pages=Number(data.pages)||1;render(data.items||[]);setText(count,(Number(data.total)||0)+" notifications");setText(pageLabel,"Page "+page+" of "+Math.max(1,pages));prev.disabled=page<=1;next.disabled=page>=pages}catch(e){historyList.textContent="Notification history could not be loaded. Refresh to retry."}finally{busy=false}}async function markAll(){const button=byId("hccs-notification-mark-all");button.disabled=true;try{const r=await request(cfg.read,{method:"POST",headers:Object.assign({},headers,{"Content-Type":"application/json"}),body:JSON.stringify({all:true})});if(!r.ok)throw new Error();await loadHistory(page);const badge=byId("hccs-unread-total");if(badge)badge.textContent="0";const list=byId("hccs-notification-list");if(list)list.textContent="You are all caught up.";setText(status,"All notifications marked as read.")}catch(e){setText(status,"Could not mark notifications as read.")}finally{button.disabled=false}}byId("hccs-pref-save").addEventListener("click",savePreferences);byId("hccs-notification-mark-all").addEventListener("click",markAll);prev.addEventListener("click",()=>loadHistory(page-1));next.addEventListener("click",()=>loadHistory(page+1));loadPreferences();loadHistory(1)})();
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

    private static function portal_header(string $area): void {
        $title = $area === 'admin' ? __('Administration', 'helpcenter-communication-suite') : __('Agent workspace', 'helpcenter-communication-suite');
        echo '<header class="hccs-top"><strong>' . esc_html__('Communication Suite', 'helpcenter-communication-suite') . '</strong><span>' . esc_html($title) . ' · ' . esc_html(wp_get_current_user()->display_name) . '</span>';
        if ($area === 'agent') {
            echo '<span id="hccs-live-presence" class="hccs-live-presence" aria-live="polite"><i></i>' . esc_html__('Connecting…', 'helpcenter-communication-suite') . '</span><a class="hccs-header-alerts" href="' . esc_url(add_query_arg('tab','internal',home_url('/communication/agent/'))) . '">' . esc_html__('Internal alerts', 'helpcenter-communication-suite') . ' <b id="hccs-header-unread">0</b></a><button type="button" id="hccs-header-enable-alerts" class="hccs-link-button">' . esc_html__('Enable desktop alerts', 'helpcenter-communication-suite') . '</button>';
        }
        echo '<a href="' . esc_url(wp_logout_url(home_url('/communication/' . $area . '/login/'))) . '">' . esc_html__('Sign out', 'helpcenter-communication-suite') . '</a></header>';
        if ($area === 'agent') {
            $config = array('presenceEndpoint'=>rest_url('hccs/v1/agent/presence-heartbeat'),'updatesEndpoint'=>rest_url('hccs/v1/agent/internal-updates'),'preferencesEndpoint'=>rest_url('hccs/v1/agent/notification-preferences'),'nonce'=>wp_create_nonce('wp_rest'));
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
            .hccs-presence-panel{margin-top:0}.hccs-presence-panel .hccs-form{grid-template-columns:minmax(200px,1fr) minmax(200px,1fr) auto;align-items:end}.hccs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}.hccs-stats .hccs-panel{margin:0}.hccs-stats small,.hccs-stats strong{display:block}.hccs-stats strong{font-size:30px;margin-top:8px}.hccs-muted{color:#68778d;line-height:1.6}.hccs-button{display:inline-flex;align-items:center;justify-content:center;background:#175cd3;color:#fff!important;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font-weight:650;cursor:pointer}.hccs-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;align-items:end}.hccs-form>label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-form input:not([type=checkbox]),.hccs-form select{height:43px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font:inherit;width:100%;background:#fff}.hccs-checks{grid-column:1/-1;display:flex;gap:18px;flex-wrap:wrap}.hccs-form button{justify-self:start}.hccs-route-form{display:grid;grid-template-columns:minmax(180px,1.4fr) minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;padding:12px 0;border-bottom:1px solid #edf1f6}.hccs-route-form select,.hccs-member-form select,.hccs-capacity-label input{height:42px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;background:#fff;font:inherit;min-width:0}.hccs-capacity-label{display:flex;align-items:center;gap:8px;font-size:13px}.hccs-capacity-label input{width:76px;height:40px;border:1px solid #cbd5e1;border-radius:8px;padding:0 8px}.hccs-route-form small{display:block;color:#64748b;margin-top:3px}.hccs-member-form{margin-top:18px;padding-top:16px;border-top:1px solid #edf1f6}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer}@media(max-width:760px){.hccs-route-form{grid-template-columns:1fr}.hccs-route-form button{justify-self:start}}.hccs-table-wrap{overflow:auto}.hccs-table{width:100%;border-collapse:collapse;min-width:620px}.hccs-table th,.hccs-table td{text-align:left;padding:12px;border-bottom:1px solid #edf1f6}.hccs-table th{font-size:12px;color:#68778d}.hccs-table small{display:block;color:#718096;margin-top:4px}.hccs-notice{padding:12px 15px;border-radius:9px;margin:16px 0;background:#eaf7ef;color:#17623a}.hccs-notice.error{background:#fff0ef;color:#a42620}
            .hccs-agent-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:18px;align-items:start}.hccs-thread-row{display:block;padding:13px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-thread-row:hover{background:#f7f9fc}.hccs-thread-row strong,.hccs-thread-row span,.hccs-thread-row small{display:block}.hccs-thread-row span{margin:5px 0;color:#4b5b70}.hccs-thread-row small,.hccs-message small{font-size:11px;color:#7a8798}.hccs-notification-center{margin-top:18px}.hccs-notification-center-head,.hccs-notification-history-head,.hccs-history-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px}.hccs-notification-center-head h2,.hccs-notification-history-head h3{margin:0}.hccs-notification-preferences{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 0;border-top:1px solid #edf1f6;border-bottom:1px solid #edf1f6;margin:16px 0}.hccs-notification-preferences label{display:flex;align-items:center;gap:7px;font-size:13px;color:#40516b}.hccs-notification-preferences input{accent-color:#175cd3}.hccs-notification-preferences #hccs-pref-status{font-size:12px;color:#64748b}.hccs-notification-history-head{margin:8px 0}.hccs-history-list{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-history-item{padding:13px;border:1px solid #e5ebf3;border-radius:9px}.hccs-history-item>div{display:flex;justify-content:space-between;gap:12px}.hccs-history-item p{margin:7px 0;color:#53647a;overflow-wrap:anywhere}.hccs-history-item small{display:block;color:#7a8798;margin-bottom:5px}.hccs-history-item a{font-size:12px;color:#175cd3;text-decoration:none}.hccs-history-state{font-size:11px;color:#64748b}.hccs-history-item.unread{border-left:3px solid #175cd3}.hccs-history-pagination{justify-content:flex-end;margin-top:14px}.hccs-history-pagination .hccs-button{padding:8px 12px;font-size:12px}.hccs-history-pagination button:disabled{opacity:.45;cursor:not-allowed}.hccs-internal-notifications{margin-top:0;margin-bottom:20px;padding:18px 22px}.hccs-internal-notifications h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}.hccs-unread-total{display:inline-flex;align-items:center;justify-content:center;min-width:23px;height:23px;padding:0 7px;border-radius:20px;background:#eaf2ff;color:#175cd3;font-size:12px}.hccs-internal-notifications ul{list-style:none;padding:0;margin:0;display:grid;gap:8px}.hccs-internal-notifications li a{display:grid;gap:3px;padding:10px 12px;border:1px solid #e6edf6;border-radius:9px;text-decoration:none;color:#26364d}.hccs-internal-notifications li a:hover{background:#f7faff}.hccs-internal-notifications li span,.hccs-internal-notifications li small{color:#64748b;font-size:12px}.hccs-internal-layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:18px;align-items:start}.hccs-internal-row{display:block;padding:12px 4px;border-bottom:1px solid #edf1f6;color:#26364d;text-decoration:none}.hccs-internal-row.active{background:#eef4ff;border-radius:8px;padding-left:10px}.hccs-internal-row strong,.hccs-internal-row span,.hccs-internal-row small{display:block}.hccs-internal-row span{margin:5px 0;color:#65748a;font-size:13px}.hccs-internal-row small{font-size:11px;color:#7a8798}.hccs-unread{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;border-radius:12px;background:#175cd3;color:#fff;font-size:11px;font-style:normal;margin-left:6px}.hccs-internal-form{display:grid;gap:9px;margin:10px 0 20px}.hccs-internal-form input,.hccs-internal-form select,.hccs-internal-compose textarea,.hccs-internal-file-label input{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit}.hccs-internal-file-label{display:grid;gap:6px;color:#65748a;font-size:12px}.hccs-internal-attachment{margin:8px 0 0;padding:8px 10px;border:1px solid #e1e8f2;border-radius:8px;background:#fff;font-size:13px}.hccs-internal-attachment a{color:#175cd3;text-decoration:none}.hccs-attachment-pending{color:#8a4b08}.hccs-internal-detail{min-height:460px}.hccs-group-members{padding:14px;margin:0 0 16px;border:1px solid #e1e8f2;border-radius:10px;background:#fafcff}.hccs-group-members ul{list-style:none;padding:0;margin:8px 0}.hccs-group-members li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #edf1f6}.hccs-group-members li:last-child{border-bottom:0}.hccs-group-members .hccs-internal-form{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px}.hccs-group-members label{display:grid;gap:6px;font-size:13px}.hccs-link-button{border:0;background:transparent;color:#b42318;cursor:pointer;font:inherit;font-size:13px}.hccs-internal-compose{display:grid;gap:10px}.hccs-internal-compose button{justify-self:end}.hccs-message.mine{background:#f0f6ff;border-color:#d7e5ff}@media(max-width:760px){.hccs-internal-layout{grid-template-columns:1fr}}.hccs-thread-detail{min-height:360px}.hccs-back{display:inline-block;margin-bottom:16px;text-decoration:none}.hccs-message-list{display:flex;flex-direction:column;gap:12px;margin:20px 0}.hccs-message{border:1px solid #e6ebf2;border-radius:10px;padding:13px}.hccs-message div{margin-top:8px;white-space:normal;overflow-wrap:anywhere}.hccs-attachments{margin-top:12px;padding-top:10px;border-top:1px solid #edf1f6}.hccs-attachments ul{margin:7px 0 0;padding-left:20px}.hccs-attachments li{margin:5px 0}.hccs-attachments a{color:#175cd3;text-decoration:none}.hccs-attachments small{color:#7a8798}.hccs-reply-form{display:grid;gap:12px;margin-top:18px}.hccs-reply-form label{display:grid;gap:7px;font-size:13px;font-weight:650}.hccs-reply-form textarea{width:100%;min-height:120px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;resize:vertical}.hccs-reply-form button{justify-self:start;border:0;border-radius:9px;background:#175cd3;color:#fff;padding:11px 17px;font-weight:700;cursor:pointer}.hccs-reply-form button:hover{background:#124aa8}@media(max-width:760px){.hccs-presence-panel .hccs-form{grid-template-columns:1fr}.hccs-agent-layout{grid-template-columns:1fr}.hccs-nav span{margin-left:0}}


            @media(max-width:600px){.hccs-auth{padding:25px;margin-top:6vh}.hccs-top{padding:0 16px;gap:12px}.hccs-workspace{margin:28px auto}}
        </style></head><body>';
    }

    private static function html_end(): void {
        echo '</body></html>';
    }
}

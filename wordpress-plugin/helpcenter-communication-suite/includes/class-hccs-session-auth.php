<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Bridges scoped Communication Suite sessions into WordPress request identity.
 * The opaque session cookie is HttpOnly; REST mutations retain WordPress's
 * request nonce and additionally enforce same-origin requests.
 */
final class HCCS_Session_Auth {
    private const ADMIN_COOKIE = 'hccs_admin_session';
    private const AGENT_COOKIE = 'hccs_agent_session';
    private static $resolved_session = null;

    public static function init(): void {
        add_filter('determine_current_user', array(__CLASS__, 'determine_current_user'), 99);
        // Run before core's cookie-auth nonce handler so scoped sessions do not
        // require or inherit a WordPress logged-in cookie.
        add_filter('rest_authentication_errors', array(__CLASS__, 'authenticate_rest_session'), 9);
    }

    public static function issue_cookie(string $scope, string $token, bool $remember = false): bool {
        if (!in_array($scope, array('admin', 'agent'), true) || headers_sent()) return false;
        $name = $scope === 'admin' ? self::ADMIN_COOKIE : self::AGENT_COOKIE;
        $ttl = $remember ? HCCS_Sessions::REMEMBER_TTL : HCCS_Sessions::DEFAULT_TTL;
        return setcookie($name, $token, array(
            'expires' => time() + $ttl,
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ));
    }

    public static function clear_cookie(string $scope): void {
        if (!in_array($scope, array('admin', 'agent'), true)) return;
        $name = $scope === 'admin' ? self::ADMIN_COOKIE : self::AGENT_COOKIE;
        // Clear the in-request cookie state even when headers have already
        // been sent (for example, during a test or a late logout handler).
        unset($_COOKIE[$name]);
        if (headers_sent()) return;
        setcookie($name, '', array(
            'expires' => time() - HOUR_IN_SECONDS,
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ));
    }

    public static function has_session_for_scope(string $scope): bool {
        if (!is_array(self::$resolved_session)) return false;
        if ($scope === 'staff') return in_array(self::$resolved_session['scope'] ?? '', array('admin', 'agent'), true);
        return ($self_scope = (string) (self::$resolved_session['scope'] ?? '')) === $scope;
    }

    public static function create_rest_nonce(): string {
        if (!is_array(self::$resolved_session) || empty(self::$resolved_session['session_id'])) return '';
        return wp_create_nonce('hccs_session_' . (int) self::$resolved_session['session_id']);
    }

    public static function current_cookie_token(string $scope): string {
        $name = $scope === 'admin' ? self::ADMIN_COOKIE : self::AGENT_COOKIE;
        $token = isset($_COOKIE[$name]) ? (string) wp_unslash($_COOKIE[$name]) : '';
        return preg_match('/^[A-Za-z0-9_-]{40,64}$/', $token) ? $token : '';
    }

    public static function revoke_current(string $scope): bool {
        $token = self::current_cookie_token($scope);
        $revoked = $token !== '' ? HCCS_Sessions::revoke($token) : false;
        self::clear_cookie($scope);
        self::$resolved_session = null;
        return $revoked;
    }

    public static function determine_current_user($user_id) {
        $scope = self::request_scope();
        if ($scope === null) return $user_id;
        self::$resolved_session = null;

        $admin_token = self::current_cookie_token('admin');
        $agent_token = self::current_cookie_token('agent');
        if ($scope === 'admin') {
            if ($admin_token === '') return 0;
            $resolved = HCCS_Sessions::resolve($admin_token, 'admin');
        } elseif ($scope === 'agent') {
            if ($agent_token === '') return 0;
            $resolved = HCCS_Sessions::resolve($agent_token, 'agent');
        } else {
            // Staff-only routes accept either authorized staff scope. Try the
            // agent session if an admin cookie is present but stale/revoked.
            $resolved = $admin_token !== '' ? HCCS_Sessions::resolve($admin_token, 'admin') : false;
            if (!$resolved && $agent_token !== '') {
                $resolved = HCCS_Sessions::resolve($agent_token, 'agent');
            }
            if (!$resolved) return 0;
        }

        if (!$resolved) {
            self::$resolved_session = null;
            return 0;
        }
        self::$resolved_session = $resolved;
        return (int) $resolved['user_id'];
    }

    public static function authenticate_rest_session($result) {
        if ($result instanceof WP_Error) return $result;
        if (self::request_scope() === null) return $result;

        $user_id = self::determine_current_user(0);
        if (!$user_id || !self::$resolved_session) {
            return new WP_Error('hccs_session_required', __('Sign in to the Communication Suite to continue.', 'helpcenter-communication-suite'), array('status' => 401));
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (in_array($method, array('POST', 'PUT', 'PATCH', 'DELETE'), true)) {
            $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
            if ($origin === '' || !self::same_origin($origin)) {
                return new WP_Error('hccs_csrf_origin', __('The request origin could not be verified.', 'helpcenter-communication-suite'), array('status' => 403));
            }
            $nonce = (string) ($_SERVER['HTTP_X_WP_NONCE'] ?? ($_REQUEST['_wpnonce'] ?? ''));
            $nonce_action = 'hccs_session_' . (int) self::$resolved_session['session_id'];
            if ($nonce === '' || !wp_verify_nonce($nonce, $nonce_action)) {
                return new WP_Error('hccs_csrf_nonce', __('The security token is missing or expired. Refresh and try again.', 'helpcenter-communication-suite'), array('status' => 403));
            }
        }
        return true;
    }

    private static function same_origin(string $origin): bool {
        $expected = wp_parse_url(home_url('/'));
        $actual = wp_parse_url($origin);
        if (!is_array($expected) || !is_array($actual)) return false;
        $expected_host = strtolower((string) ($expected['host'] ?? ''));
        $actual_host = strtolower((string) ($actual['host'] ?? ''));
        $expected_scheme = strtolower((string) ($expected['scheme'] ?? ''));
        $actual_scheme = strtolower((string) ($actual['scheme'] ?? ''));
        $expected_port = (int) ($expected['port'] ?? ($expected_scheme === 'https' ? 443 : 80));
        $actual_port = (int) ($actual['port'] ?? ($actual_scheme === 'https' ? 443 : 80));
        return $expected_host !== '' && hash_equals($expected_host, $actual_host)
            && hash_equals($expected_scheme, $actual_scheme) && $expected_port === $actual_port;
    }

    private static function request_scope(): ?string {
        $path = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        // WordPress can expose REST routes through ?rest_route= when pretty
        // permalinks are unavailable; prefer that canonical route when present.
        if (isset($_GET['rest_route'])) $path = (string) wp_unslash($_GET['rest_route']);
        if (preg_match('~/(?:control)(?:/|$)~', $path)) return 'admin';
        if (preg_match('~/(?:workspace)(?:/|$)~', $path)) return 'agent';
        if (strpos($path, '/hccs/v1/admin/') !== false || strpos($path, '/hccs/v1/admin') !== false) return 'admin';
        if (strpos($path, '/hccs/v1/agent/internal-') !== false
            || strpos($path, '/hccs/v1/agent/notification-') !== false) return 'staff';
        if (strpos($path, '/hccs/v1/agent/') !== false) return 'agent';
        return null;
    }
}

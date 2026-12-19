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
        add_filter('rest_request_before_callbacks', array(__CLASS__, 'protect_rest_mutations'), 10, 3);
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
        if (!in_array($scope, array('admin', 'agent'), true) || headers_sent()) return;
        $name = $scope === 'admin' ? self::ADMIN_COOKIE : self::AGENT_COOKIE;
        setcookie($name, '', array(
            'expires' => time() - HOUR_IN_SECONDS,
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ));
        unset($_COOKIE[$name]);
    }

    public static function has_session_for_scope(string $scope): bool {
        if (!is_array(self::$resolved_session)) return false;
        if ($scope === 'staff') return in_array(self::$resolved_session['scope'] ?? '', array('admin', 'agent'), true);
        return ($self_scope = (string) (self::$resolved_session['scope'] ?? '')) === $scope;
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
            if ($admin_token !== '') {
                $resolved = HCCS_Sessions::resolve($admin_token, 'admin');
            } elseif ($agent_token !== '') {
                $resolved = HCCS_Sessions::resolve($agent_token, 'agent');
            } else {
                return 0;
            }
        }

        if (!$resolved) {
            self::$resolved_session = null;
            return 0;
        }
        self::$resolved_session = $resolved;
        return (int) $resolved['user_id'];
    }

    public static function protect_rest_mutations($response, array $handler, WP_REST_Request $request) {
        if ($response instanceof WP_Error) return $response;
        if (!in_array(strtoupper($request->get_method()), array('POST', 'PUT', 'PATCH', 'DELETE'), true)) return $response;
        if (strpos($request->get_route(), '/hccs/v1/') !== 0 || !self::$resolved_session) return $response;

        $origin = (string) $request->get_header('origin');
        if ($origin === '' || !self::same_origin($origin)) {
            return new WP_Error('hccs_csrf_origin', __('The request origin could not be verified.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        $nonce = (string) $request->get_header('x-wp-nonce');
        if ($nonce === '' || !wp_verify_nonce($nonce, 'wp_rest')) {
            return new WP_Error('hccs_csrf_nonce', __('The security token is missing or expired. Refresh and try again.', 'helpcenter-communication-suite'), array('status' => 403));
        }
        return $response;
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
        if ($path === '' && isset($_GET['rest_route'])) $path = (string) wp_unslash($_GET['rest_route']);
        if (preg_match('~/(?:control)(?:/|$)~', $path)) return 'admin';
        if (preg_match('~/(?:workspace)(?:/|$)~', $path)) return 'agent';
        if (strpos($path, '/hccs/v1/admin/') !== false || strpos($path, '/hccs/v1/admin') !== false) return 'admin';
        if (strpos($path, '/hccs/v1/agent/internal-') !== false
            || strpos($path, '/hccs/v1/agent/notification-') !== false) return 'staff';
        if (strpos($path, '/hccs/v1/agent/') !== false) return 'agent';
        return null;
    }
}

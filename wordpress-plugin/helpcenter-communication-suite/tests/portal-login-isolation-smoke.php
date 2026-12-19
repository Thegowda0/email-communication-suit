<?php
/**
 * Dependency-free regression checks for portal login side effects.
 *
 * These source-level guards ensure a rejected portal-area login cannot issue
 * a suite cookie or destroy an existing WordPress session.
 */
function hccs_portal_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$portal = file_get_contents(dirname(__DIR__) . '/includes/class-hccs-portal.php');
hccs_portal_assert(is_string($portal), 'portal source is readable');

$start = strpos($portal, 'private static function login_page(string $area): void');
$end = strpos($portal, 'private static function workspace_page(string $area): void', $start === false ? 0 : $start);
hccs_portal_assert($start !== false && $end !== false, 'login method boundaries are present');
$login = substr($portal, $start, $end - $start);

hccs_portal_assert(str_contains($login, 'wp_authenticate('), 'credentials are checked without signing in first');
hccs_portal_assert(!str_contains($login, 'wp_signon('), 'login does not issue a WordPress cookie before area authorization');
hccs_portal_assert(!str_contains($login, 'wp_logout('), 'rejected portal login never logs out an existing session');

$auth_check = strpos($login, 'HCCS_Authorization::can_manage_suite($user)');
$agent_check = strpos($login, 'HCCS_Authorization::can_access_agent_workspace($user)');
$cookie_issue = strpos($login, 'wp_set_auth_cookie(');
hccs_portal_assert($auth_check !== false && $agent_check !== false, 'admin and agent area permissions are both checked');
hccs_portal_assert($cookie_issue !== false, 'successful login issues the WordPress compatibility cookie');
hccs_portal_assert(strpos($login, 'wp_authenticate(') < min($auth_check, $agent_check), 'credential authentication precedes area authorization');
hccs_portal_assert(max($auth_check, $agent_check) < $cookie_issue, 'area authorization precedes cookie issuance');

echo "Portal login isolation smoke tests passed (8 assertions).\n";

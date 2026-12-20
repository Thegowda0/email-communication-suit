<?php
/**
 * Dependency-free regression checks for scoped portal login side effects.
 */
function hccs_portal_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\\n");
        exit(1);
    }
}

$portal = file_get_contents(dirname(__DIR__) . '/includes/class-hccs-portal.php');
hccs_portal_assert(is_string($portal), 'portal source is readable');
$start = strpos($portal, 'private static function login_page(string $area): void');
$end = strpos($portal, 'private static function workspace_page(string $area', $start === false ? 0 : $start);
hccs_portal_assert($start !== false && $end !== false, 'login method boundaries are present');
$login = substr($portal, $start, $end - $start);

hccs_portal_assert(str_contains($login, 'wp_authenticate('), 'credentials are authenticated before a session is issued');
hccs_portal_assert(str_contains($portal, "hccs_portal=agent-mail") && str_contains($portal, "hccs_portal=agent-team"), 'Mail and Team routes are registered separately');
hccs_portal_assert(!str_contains($login, 'wp_signon('), 'login does not use the WordPress cookie flow');
hccs_portal_assert(!str_contains($login, 'wp_set_auth_cookie('), 'portal login does not issue a WordPress authentication cookie');
hccs_portal_assert(!str_contains($login, 'wp_logout('), 'rejected portal login never logs out another session');

$admin_check = strpos($login, 'HCCS_Authorization::can_manage_suite($user)');
$agent_check = strpos($login, 'HCCS_Authorization::can_access_agent_workspace($user)');
$create = strpos($login, 'HCCS_Sessions::create(');
$issue = strpos($login, 'HCCS_Session_Auth::issue_cookie(');
hccs_portal_assert($admin_check !== false && $agent_check !== false, 'both portal scopes have explicit authorization checks');
hccs_portal_assert($create !== false && $issue !== false, 'successful login creates and issues a scoped session');
hccs_portal_assert(strpos($login, 'wp_authenticate(') < min($admin_check, $agent_check), 'credential authentication precedes area authorization');
hccs_portal_assert(max($admin_check, $agent_check) < $create, 'area authorization precedes session creation');
hccs_portal_assert($create < $issue, 'session storage precedes cookie issuance');

echo "Portal scoped-session login smoke tests passed (11 assertions).\\n";

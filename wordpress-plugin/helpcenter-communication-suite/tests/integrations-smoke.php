<?php
/**
 * Dependency-free coverage for dashboard-managed provider settings and mail routing.
 */
define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);

$GLOBALS['hccs_test_options'] = array('active_plugins' => array());
$GLOBALS['hccs_test_installed_plugins'] = array(
    'wp-mail-smtp/wp_mail_smtp.php' => array('Name'=>'WP Mail SMTP'),
    'fluent-smtp/fluent-smtp.php' => array('Name'=>'FluentSMTP'),
    'smtp2go/smtp2go.php' => array('Name'=>'SMTP2GO for WordPress'),
);
$GLOBALS['hccs_test_site_options'] = array();
$GLOBALS['hccs_test_http'] = array();
$GLOBALS['hccs_test_mail'] = array();
$GLOBALS['hccs_test_cloudflare_mx'] = array();
$GLOBALS['hccs_test_cloudflare_mx_error'] = false;
$GLOBALS['hccs_test_cloudflare_routing_enabled'] = false;
$GLOBALS['hccs_test_cloudflare_rules'] = array();

function __($text, $domain = null) { return $text; }
function wp_salt($scheme = 'auth') { return 'test-wordpress-salt-' . $scheme . '-that-is-long-enough'; }
function home_url($path = '/') { return 'https://example.test' . $path; }
function rest_url($path = '') { return 'https://example.test/wp-json/' . ltrim($path, '/'); }
function get_option($key, $default = false) { return array_key_exists($key, $GLOBALS['hccs_test_options']) ? $GLOBALS['hccs_test_options'][$key] : $default; }
function update_option($key, $value, $autoload = null) {
    $old = get_option($key, null);
    $GLOBALS['hccs_test_options'][$key] = $value;
    return $old !== $value;
}
function get_site_option($key, $default = false) { return $GLOBALS['hccs_test_site_options'][$key] ?? $default; }
function get_plugins() { return $GLOBALS['hccs_test_installed_plugins']; }
function is_multisite() { return false; }
function absint($value) { return abs((int) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value)); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_email($value) { return filter_var((string) $value, FILTER_SANITIZE_EMAIL); }
function is_email($value) { return (bool) filter_var((string) $value, FILTER_VALIDATE_EMAIL); }
function esc_url_raw($value) { return filter_var((string) $value, FILTER_SANITIZE_URL); }
function sanitize_file_name($value) { return preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $value); }
function sanitize_mime_type($value) { return preg_replace('/[^A-Za-z0-9.+-\/]/', '', (string) $value); }
function wp_json_encode($value) { return json_encode($value); }
function current_time($type, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
function wp_remote_retrieve_response_code($response) { return (int) ($response['response']['code'] ?? 0); }
function wp_remote_retrieve_body($response) { return (string) ($response['body'] ?? ''); }
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function wp_strip_all_tags($text) { return strip_tags((string) $text); }
function wp_tempnam($name = '') { return tempnam(sys_get_temp_dir(), 'hccs-'); }
function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('A', (int) $length); }
function wp_remote_post($url, $args) {
    $GLOBALS['hccs_test_http'][] = array('url' => $url, 'args' => $args);
    if (str_ends_with($url, '/webhook/view')) {
        return array('response' => array('code' => 200), 'body' => '{"data":[]}');
    }
    if (str_ends_with($url, '/webhook/add')) {
        return array('response' => array('code' => 200), 'body' => '{"data":{"id":77}}');
    }
    if (str_ends_with($url, '/webhook/edit')) {
        return array('response' => array('code' => 200), 'body' => '{"data":{"id":77}}');
    }
    if (str_ends_with($url, '/email/send')) {
        return array('response' => array('code' => 200), 'body' => '{"data":{"succeeded":1,"failed":0,"email_id":"smtp-id-123"}}');
    }
    if (str_ends_with($url, '/domain/view')) {
        return array('response' => array('code' => 200), 'body' => '{"data":{"domains":[]}}');
    }
    return array('response' => array('code' => 200), 'body' => '{"data":[]}');
}
function wp_remote_request($url, $args) {
    $GLOBALS['hccs_test_http'][] = array('url' => $url, 'args' => $args);
    if (str_ends_with($url, '/user/tokens/verify')) {
        return array('response' => array('code' => 200), 'body' => '{"success":true,"result":{"status":"active"}}');
    }
    if (str_ends_with($url, '/accounts/0123456789abcdef0123456789abcdef')) {
        return array('response' => array('code' => 200), 'body' => '{"success":true,"result":{"id":"0123456789abcdef0123456789abcdef","name":"Test Cloudflare Account"}}');
    }
    if (strpos($url, '/zones?name=example.test') !== false) {
        return array('response' => array('code' => 200), 'body' => '{"success":true,"result":[{"id":"fedcba9876543210fedcba9876543210","name":"example.test","account":{"id":"0123456789abcdef0123456789abcdef"}}]}');
    }
    if (str_ends_with($url, '/workers/subdomain')) {
        return array('response' => array('code' => 200), 'body' => '{"success":true,"result":{"subdomain":"test-account"}}');
    }
    if (strpos($url, '/dns_records?type=MX') !== false) {
        if (!empty($GLOBALS['hccs_test_cloudflare_mx_error'])) {
            return new WP_Error('mock_dns_read_error', 'mock DNS permission error');
        }
        return array('response' => array('code' => 200), 'body' => wp_json_encode(array('success' => true, 'result' => $GLOBALS['hccs_test_cloudflare_mx'])));
    }
    if (str_ends_with($url, '/email/routing')) {
        return array('response' => array('code' => 200), 'body' => wp_json_encode(array('success'=>true,'result'=>array('enabled'=>$GLOBALS['hccs_test_cloudflare_routing_enabled'],'status'=>$GLOBALS['hccs_test_cloudflare_routing_enabled'] ? 'ready' : 'unconfigured'))));
    }
    if (strpos($url, '/email/routing/rules') !== false) {
        if (strtoupper((string) ($args['method'] ?? 'GET')) === 'POST') {
            $rule = json_decode((string) ($args['body'] ?? ''), true);
            $rule['id'] = 'test-route-' . (count($GLOBALS['hccs_test_cloudflare_rules']) + 1);
            $GLOBALS['hccs_test_cloudflare_rules'][] = $rule;
            return array('response' => array('code' => 200), 'body' => wp_json_encode(array('success'=>true,'result'=>$rule)));
        }
        return array('response' => array('code' => 200), 'body' => wp_json_encode(array('success'=>true,'result'=>$GLOBALS['hccs_test_cloudflare_rules'])));
    }
    if (str_ends_with($url, '/email/routing/dns')) {
        $GLOBALS['hccs_test_cloudflare_routing_enabled'] = true;
        return array('response' => array('code' => 200), 'body' => '{"success":true,"result":{"enabled":true,"status":"ready"}}');
    }
    if (strpos($url, '/workers/scripts/hccs-email-ingress') !== false) {
        return array('response' => array('code' => 200), 'body' => '{"success":true,"result":{"id":"worker-version-1"}}');
    }
    return array('response' => array('code' => 200), 'body' => '{"success":true,"result":[]}');
}
function wp_remote_get($url, $args = array()) {
    $GLOBALS['hccs_test_http'][] = array('url' => $url, 'args' => $args);
    return array('response' => array('code' => 200), 'body' => '{"status":"ok"}');
}
function wp_mail($to, $subject, $message, $headers = array(), $attachments = array()) {
    $file_data = array();
    foreach ((array) $attachments as $file) $file_data[] = is_file($file) ? file_get_contents($file) : false;
    $GLOBALS['hccs_test_mail'][] = array(
        'to' => $to, 'subject' => $subject, 'message' => $message,
        'headers' => $headers, 'attachments' => $file_data,
    );
    return true;
}
function hccs_integrations_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
}
final class WP_Error {
    private string $code;
    private string $message;
    public function __construct($code = '', $message = '') { $this->code = (string) $code; $this->message = (string) $message; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
final class HCCS_Inboxes {
    public static array $audit = array();
    public static function audit($event, $object = '', $id = 0, $details = array()) {
        self::$audit[] = array($event, $object, $id, $details);
    }
}

final class HCCS_Integration_Test_WPDB {
    public string $prefix = 'wp_';
    public function prepare($query, ...$args) {
        foreach ($args as $arg) {
            $value = is_int($arg) ? (string) $arg : "'" . addslashes((string) $arg) . "'";
            $query = preg_replace('/%[ds]/', $value, $query, 1);
        }
        return $query;
    }
    public function get_col($query) {
        return array('support@example.test');
    }
}

require_once dirname(__DIR__) . '/includes/class-hccs-integrations.php';

$result = HCCS_Integrations::save_from_admin(array(
    'mail_transport' => 'auto',
    'smtp2go_api_key' => 'api-secret-value-for-tests-123456',
    'cloudflare_api_token' => 'cloudflare-secret-value-for-tests-123456',
    'cloudflare_account_id' => '0123456789abcdef0123456789abcdef',
    'cloudflare_domain' => 'example.test',
    'cloudflare_worker_name' => 'hccs-email-ingress',
));
hccs_integrations_assert($result === true, 'integration settings save succeeds');
$stored = get_option('hccs_integrations_v1', array());
hccs_integrations_assert(strpos((string) ($stored['smtp2go_api_key'] ?? ''), 'api-secret-value-for-tests') === false, 'SMTP2GO key is not stored as plaintext');
hccs_integrations_assert(strpos((string) ($stored['cloudflare_api_token'] ?? ''), 'cloudflare-secret-value-for-tests') === false, 'Cloudflare token is not stored as plaintext');
hccs_integrations_assert(str_starts_with((string) ($stored['smtp2go_api_key'] ?? ''), 'hccs1:'), 'SMTP2GO key uses authenticated encrypted storage');
$public = HCCS_Integrations::settings();
hccs_integrations_assert(!isset($public['smtp2go_api_key']) && !isset($public['cloudflare_api_token']), 'settings view never exposes secret values');
hccs_integrations_assert(!empty($public['smtp2go_api_key_configured']) && !empty($public['cloudflare_api_token_configured']), 'settings view exposes configuration state only');
hccs_integrations_assert(strlen(HCCS_Integrations::inbound_secret()) >= 32, 'inbound HMAC secret is created automatically');
hccs_integrations_assert(strlen(HCCS_Integrations::smtp2go_webhook_token()) >= 32, 'SMTP2GO webhook token is created automatically');
hccs_integrations_assert(!empty($stored['clamav_enabled']) && $stored['clamav_socket'] === '/run/clamav/clamd.ctl' && (int) $stored['clamav_timeout'] === 15, 'default ClamAV settings remain enabled after an unrelated initial integration save');

$mail = HCCS_Integrations::mail_transport_status();
hccs_integrations_assert($mail['selected'] === 'smtp2go', 'automatic mode chooses direct SMTP2GO when no mailer plugin is active and a key is saved');
$installed_mailers = HCCS_Integrations::installed_mailer_plugins();
$inactive_mailers = array_values(array_filter($installed_mailers, static function ($plugin) { return empty($plugin['active']); }));
hccs_integrations_assert(count($inactive_mailers) === 3, 'installed but inactive mailer plugins are inventoried separately');
hccs_integrations_assert(count($mail['plugins']) === 0, 'inactive SMTP plugins are not selected as an active transport');

$GLOBALS['hccs_test_options']['active_plugins'] = array('wp-mail-smtp/wp_mail_smtp.php');
$mail = HCCS_Integrations::mail_transport_status();
hccs_integrations_assert($mail['selected'] === 'wordpress', 'automatic mode reuses an active supported SMTP plugin through wp_mail');

$GLOBALS['hccs_test_options']['active_plugins'] = array('smtp2go/smtp2go.php');
$mail = HCCS_Integrations::mail_transport_status();
hccs_integrations_assert($mail['selected'] === 'wordpress', 'the official SMTP2GO WordPress plugin is detected and reused through wp_mail');
hccs_integrations_assert(count($mail['plugins']) === 1 && $mail['plugins'][0]['name'] === 'SMTP2GO for WordPress', 'the official SMTP2GO plugin is represented once in the detected mailer list');

$GLOBALS['hccs_test_options']['active_plugins'] = array('wp-mail-smtp/wp_mail_smtp.php', 'fluent-smtp/fluent-smtp.php');
$mail = HCCS_Integrations::mail_transport_status();
hccs_integrations_assert($mail['selected'] === 'unconfigured', 'automatic mode fails closed when multiple supported SMTP plugins may conflict');

$GLOBALS['hccs_test_options']['active_plugins'] = array('wp-mail-smtp/wp_mail_smtp.php');
$save_mode_result = HCCS_Integrations::save_from_admin(array('mail_transport' => 'wordpress'));
hccs_integrations_assert($save_mode_result === true, 'saving only the WordPress transport does not require unrelated ClamAV fields');
$after_transport_save = get_option('hccs_integrations_v1', array());
hccs_integrations_assert(!empty($after_transport_save['clamav_enabled']) && $after_transport_save['clamav_socket'] === '/run/clamav/clamd.ctl', 'saving the mail transport preserves existing ClamAV settings');
$mail_result = HCCS_Integrations::send_customer_email(array(
    'to' => 'customer@example.test',
    'from' => 'support@example.test',
    'from_name' => 'Support Team',
    'subject' => 'Test WordPress SMTP plugin routing',
    'text_body' => 'Hello',
    'html_body' => '<p>Hello</p>',
    'custom_headers' => array(array('header' => 'Message-ID', 'value' => '<test@example.test>')),
    'attachments' => array(array('filename' => 'proof.txt', 'mime_type' => 'text/plain', 'bytes' => 'attachment bytes')),
));
hccs_integrations_assert(!is_wp_error($mail_result) && $mail_result['transport'] === 'wordpress', 'WordPress SMTP plugin transport sends through wp_mail');
hccs_integrations_assert(count($GLOBALS['hccs_test_mail']) === 1 && $GLOBALS['hccs_test_mail'][0]['attachments'][0] === 'attachment bytes', 'WordPress mailer receives attachment bytes through a temporary file');
hccs_integrations_assert(count(array_filter($GLOBALS['hccs_test_mail'][0]['headers'], static function ($header) { return strpos($header, 'Message-ID:') === 0; })) === 1, 'WordPress mailer preserves RFC Message-ID headers');

HCCS_Integrations::save_from_admin(array('mail_transport' => 'smtp2go'));
$test = HCCS_Integrations::test_smtp2go();
hccs_integrations_assert(!is_wp_error($test) && !empty($test['ok']), 'SMTP2GO account connection can be tested');
$webhook = HCCS_Integrations::register_smtp2go_webhook();
hccs_integrations_assert(!is_wp_error($webhook) && $webhook['action'] === 'registered', 'SMTP2GO delivery webhook is registered');
$webhook_calls = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/webhook/add'); }));
hccs_integrations_assert(count($webhook_calls) === 1, 'webhook registration creates one provider endpoint');
$webhook_args = json_decode($webhook_calls[0]['args']['body'], true);
hccs_integrations_assert(($webhook_args['auth_header_type'] ?? '') === 'bearer' && strlen((string) ($webhook_args['auth_header_value'] ?? '')) >= 32, 'provider webhook receives an authenticated bearer token');
$webhook_again = HCCS_Integrations::register_smtp2go_webhook();
hccs_integrations_assert(!is_wp_error($webhook_again) && $webhook_again['action'] === 'updated' && $webhook_again['webhook_id'] === '77', 'repeated SMTP2GO setup updates the saved webhook ID instead of adding a duplicate');
$webhook_add_calls = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/webhook/add'); }));
$webhook_edit_calls = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/webhook/edit'); }));
hccs_integrations_assert(count($webhook_add_calls) === 1 && count($webhook_edit_calls) === 1, 'SMTP2GO registration is idempotent across repeated setup attempts');

$direct = HCCS_Integrations::send_customer_email(array(
    'to' => 'customer@example.test',
    'from' => 'support@example.test',
    'from_name' => 'Support Team',
    'subject' => 'Test direct SMTP2GO delivery',
    'text_body' => 'Hello',
    'html_body' => '<p>Hello</p>',
    'custom_headers' => array(array('header' => 'Message-ID', 'value' => '<direct@example.test>')),
    'attachments' => array(array('filename' => 'proof.txt', 'mime_type' => 'text/plain', 'bytes' => 'attachment bytes')),
));
hccs_integrations_assert(!is_wp_error($direct) && $direct['transport'] === 'smtp2go' && $direct['provider_email_id'] === 'smtp-id-123', 'direct SMTP2GO transport returns provider message identifiers');
$send_calls = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/email/send'); }));
hccs_integrations_assert(count($send_calls) === 1, 'direct SMTP2GO sends through the provider API');
$send_args = json_decode($send_calls[0]['args']['body'], true);
hccs_integrations_assert(($send_args['attachments'][0]['fileblob'] ?? '') === base64_encode('attachment bytes'), 'direct SMTP2GO transport encodes attachments for the provider');


$GLOBALS['wpdb'] = new HCCS_Integration_Test_WPDB();
$cf_connection = HCCS_Integrations::connect_cloudflare();
hccs_integrations_assert(!is_wp_error($cf_connection) && $cf_connection['zone_id'] === 'fedcba9876543210fedcba9876543210', 'Cloudflare account token and matching zone connection are verified without changing DNS');
$dns_before_confirmation = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/email/routing/dns'); }));
hccs_integrations_assert(count($dns_before_confirmation) === 0, 'Cloudflare connection verification does not enable Email Routing or alter MX records');
$no_consent = HCCS_Integrations::setup_cloudflare_email_routing(false);
hccs_integrations_assert(is_wp_error($no_consent), 'Cloudflare Email Routing refuses to start without explicit DNS confirmation');
$dns_after_refusal = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/email/routing/dns'); }));
hccs_integrations_assert(count($dns_after_refusal) === 0, 'refusing DNS confirmation does not call the Cloudflare Email Routing enable endpoint');

$GLOBALS['hccs_test_cloudflare_mx'] = array(array('name'=>'example.test','content'=>'aspmx.l.google.com','priority'=>1));
$external_mx = HCCS_Integrations::setup_cloudflare_email_routing(true);
hccs_integrations_assert(is_wp_error($external_mx) && $external_mx->get_error_code() === 'hccs_cloudflare_external_mx_present', 'Cloudflare setup blocks a domain that still uses external MX records');
$worker_before_external_mx = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return strpos($call['url'], '/workers/scripts/hccs-email-ingress') !== false; }));
$dns_before_external_mx = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/email/routing/dns'); }));
hccs_integrations_assert(count($worker_before_external_mx) === 0 && count($dns_before_external_mx) === 0, 'external MX preflight blocks setup before Worker deployment or DNS changes');

$GLOBALS['hccs_test_cloudflare_mx'] = array();
$GLOBALS['hccs_test_cloudflare_mx_error'] = true;
$mx_read_error = HCCS_Integrations::setup_cloudflare_email_routing(true);
hccs_integrations_assert(is_wp_error($mx_read_error) && $mx_read_error->get_error_code() === 'hccs_cloudflare_mx_read_failed', 'Cloudflare DNS read permission errors fail closed');
$worker_before_mx_read = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return strpos($call['url'], '/workers/scripts/hccs-email-ingress') !== false; }));
hccs_integrations_assert(count($worker_before_mx_read) === 0, 'a failed MX preflight does not upload a Worker');
$GLOBALS['hccs_test_cloudflare_mx_error'] = false;

$cf_setup = HCCS_Integrations::setup_cloudflare_email_routing(true);
hccs_integrations_assert(!is_wp_error($cf_setup) && $cf_setup['created'] === array('support@example.test'), 'confirmed setup deploys the inbound Worker and creates the matching receiving route');
hccs_integrations_assert($cf_setup['worker_url'] === 'https://hccs-email-ingress.test-account.workers.dev', 'Worker URL is discovered and stored from the connected Cloudflare account');
$worker_uploads = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return strpos($call['url'], '/workers/scripts/hccs-email-ingress') !== false && strtoupper((string) ($call['args']['method'] ?? 'GET')) === 'PUT'; }));
hccs_integrations_assert(count($worker_uploads) === 2, 'Cloudflare setup uploads Worker module and installs its private HMAC secret');
hccs_integrations_assert(strpos((string) $worker_uploads[0]['args']['body'], 'INBOUND_WORDPRESS_URL') !== false, 'Worker upload binds the authenticated WordPress inbound endpoint');
$dns_changes = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/email/routing/dns'); }));
hccs_integrations_assert(count($dns_changes) === 1, 'explicitly confirmed Cloudflare setup enables Email Routing exactly once');
$route_calls = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/email/routing/rules') && strtoupper((string) ($call['args']['method'] ?? 'GET')) === 'POST'; }));
hccs_integrations_assert(count($route_calls) === 1, 'Cloudflare setup creates one route for each active receiving inbox on the selected domain');
$route_payload = json_decode((string) $route_calls[0]['args']['body'], true);
hccs_integrations_assert(($route_payload['matchers'][0]['value'] ?? '') === 'support@example.test' && ($route_payload['actions'][0]['type'] ?? '') === 'worker', 'the receiving address is routed to the deployed Worker');


$dns_before_rerun = count($dns_changes);
$routes_before_rerun = count($route_calls);
$rerun = HCCS_Integrations::setup_cloudflare_email_routing(true);
hccs_integrations_assert(!is_wp_error($rerun) && $rerun['already_configured'] === array('support@example.test'), 'rerunning Cloudflare setup recognises an already configured Worker route');
$dns_after_rerun = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/email/routing/dns'); }));
$route_posts_after_rerun = array_values(array_filter($GLOBALS['hccs_test_http'], static function ($call) { return str_ends_with($call['url'], '/email/routing/rules') && strtoupper((string) ($call['args']['method'] ?? 'GET')) === 'POST'; }));
hccs_integrations_assert(count($dns_after_rerun) === $dns_before_rerun, 'rerunning setup does not re-enable Email Routing or repeat MX changes');
hccs_integrations_assert(count($route_posts_after_rerun) === $routes_before_rerun, 'rerunning setup does not create duplicate recipient rules');

echo "Integration smoke tests passed (45 assertions).\n";
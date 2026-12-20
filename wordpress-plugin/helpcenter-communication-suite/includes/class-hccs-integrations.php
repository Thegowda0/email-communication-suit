<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Central integration manager for the isolated Communication Suite control centre.
 *
 * Provider credentials are encrypted at rest with keys derived from WordPress salts.
 * Existing wp-config.php constants take precedence for backward compatibility.
 */
final class HCCS_Integrations {
    private const OPTION = 'hccs_integrations_v1';
    private const SMTP2GO_URL = 'https://api.smtp2go.com/v3/';
    private const CLOUDFLARE_URL = 'https://api.cloudflare.com/client/v4/';

    private static function defaults(): array {
        return array(
            'mail_transport' => 'auto',
            'smtp2go_api_key' => '',
            'smtp2go_webhook_token' => '',
            'smtp2go_webhook_id' => '',
            'smtp2go_webhook_status' => 'not_configured',
            'inbound_hmac_secret' => '',
            'cloudflare_api_token' => '',
            'cloudflare_account_id' => '',
            'cloudflare_zone_id' => '',
            'cloudflare_domain' => '',
            'cloudflare_worker_name' => 'hccs-email-ingress',
            'cloudflare_worker_url' => '',
            'cloudflare_worker_status' => 'not_deployed',
            'cloudflare_worker_deployed_at' => '',
            'cloudflare_routes' => array(),
            'cloudflare_last_setup_at' => '',
            'last_smtp2go_test_at' => '',
            'last_cloudflare_test_at' => '',
            'last_mail_test_at' => '',
            'clamav_enabled' => true,
            'clamav_socket' => '/run/clamav/clamd.ctl',
            'clamav_timeout' => 15,
        );
    }

    private static function raw_settings(): array {
        $saved = get_option(self::OPTION, array());
        return is_array($saved) ? array_merge(self::defaults(), $saved) : self::defaults();
    }

    private static function save_raw(array $settings): bool {
        $merged = array_merge(self::defaults(), $settings);
        if (get_option(self::OPTION, null) === $merged) return true;
        update_option(self::OPTION, $merged, false);
        return get_option(self::OPTION, null) === $merged;
    }

    private static function encryption_key(): string {
        $parts = array(
            function_exists('wp_salt') ? wp_salt('auth') : '',
            function_exists('wp_salt') ? wp_salt('secure_auth') : '',
            function_exists('wp_salt') ? wp_salt('logged_in') : '',
            function_exists('home_url') ? home_url('/') : '',
        );
        return hash('sha256', implode('|', $parts), true);
    }

    private static function encrypt_secret(string $plain): string {
        if ($plain === '' || !function_exists('openssl_encrypt')) return '';
        try {
            $iv = random_bytes(12);
        } catch (Throwable $error) {
            return '';
        }
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
        if (!is_string($cipher) || strlen($tag) !== 16) return '';
        return 'hccs1:' . base64_encode($iv . $tag . $cipher);
    }

    private static function decrypt_secret(string $stored): string {
        if ($stored === '' || strpos($stored, 'hccs1:') !== 0 || !function_exists('openssl_decrypt')) return '';
        $blob = base64_decode(substr($stored, 6), true);
        if (!is_string($blob) || strlen($blob) < 29) return '';
        $iv = substr($blob, 0, 12);
        $tag = substr($blob, 12, 16);
        $cipher = substr($blob, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
        return is_string($plain) ? $plain : '';
    }

    public static function settings(): array {
        $settings = self::raw_settings();
        foreach (array('smtp2go_api_key', 'smtp2go_webhook_token', 'inbound_hmac_secret', 'cloudflare_api_token') as $key) {
            $settings[$key . '_configured'] = self::secret_value($key) !== '';
            unset($settings[$key]);
        }
        return $settings;
    }

    private static function secret_value(string $key): string {
        $settings = self::raw_settings();
        if ($key === 'smtp2go_api_key' && defined('HCCS_SMTP2GO_API_KEY') && is_string(HCCS_SMTP2GO_API_KEY) && trim(HCCS_SMTP2GO_API_KEY) !== '') {
            return trim(HCCS_SMTP2GO_API_KEY);
        }
        if ($key === 'smtp2go_webhook_token' && defined('HCCS_SMTP2GO_WEBHOOK_TOKEN') && is_string(HCCS_SMTP2GO_WEBHOOK_TOKEN) && trim(HCCS_SMTP2GO_WEBHOOK_TOKEN) !== '') {
            return trim(HCCS_SMTP2GO_WEBHOOK_TOKEN);
        }
        if ($key === 'inbound_hmac_secret' && defined('HCCS_INBOUND_WEBHOOK_SECRET') && is_string(HCCS_INBOUND_WEBHOOK_SECRET) && trim(HCCS_INBOUND_WEBHOOK_SECRET) !== '') {
            return trim(HCCS_INBOUND_WEBHOOK_SECRET);
        }
        return self::decrypt_secret((string) ($settings[$key] ?? ''));
    }

    private static function store_secret(array &$settings, string $key, string $value): bool {
        if ($value === '') return true;
        $encrypted = self::encrypt_secret($value);
        if ($encrypted === '') return false;
        $settings[$key] = $encrypted;
        return true;
    }

    public static function save_from_admin(array $input) {
        $settings = self::raw_settings();
        $mode = sanitize_key((string) ($input['mail_transport'] ?? $settings['mail_transport']));
        if (!in_array($mode, array('auto', 'wordpress', 'smtp2go'), true)) {
            return new WP_Error('hccs_invalid_mail_transport', __('Choose Automatic, WordPress mailer, or SMTP2GO API.', 'helpcenter-communication-suite'));
        }
        $settings['mail_transport'] = $mode;

        $api_key = trim((string) ($input['smtp2go_api_key'] ?? ''));
        if ($api_key !== '') {
            if (strlen($api_key) < 20 || preg_match('/\s/', $api_key)) {
                return new WP_Error('hccs_invalid_smtp2go_key', __('The SMTP2GO API key format is invalid.', 'helpcenter-communication-suite'));
            }
            if (!self::store_secret($settings, 'smtp2go_api_key', $api_key)) {
                return new WP_Error('hccs_secret_storage_failed', __('The SMTP2GO key could not be encrypted. Check that OpenSSL is available on the server.', 'helpcenter-communication-suite'));
            }
        }

        $account_id = strtolower(trim((string) ($input['cloudflare_account_id'] ?? $settings['cloudflare_account_id'])));
        if ($account_id !== '' && !preg_match('/^[a-f0-9]{32}$/', $account_id)) {
            return new WP_Error('hccs_invalid_cloudflare_account', __('The Cloudflare account ID must contain 32 hexadecimal characters.', 'helpcenter-communication-suite'));
        }
        $domain = strtolower(rtrim(trim((string) ($input['cloudflare_domain'] ?? $settings['cloudflare_domain'])), '.'));
        if ($domain !== '' && (strlen($domain) > 253 || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $domain))) {
            return new WP_Error('hccs_invalid_cloudflare_domain', __('Enter the domain used by your receiving email addresses, such as example.com.', 'helpcenter-communication-suite'));
        }
        $worker_name = sanitize_key((string) ($input['cloudflare_worker_name'] ?? $settings['cloudflare_worker_name']));
        if ($worker_name === '') $worker_name = 'hccs-email-ingress';
        $settings['cloudflare_account_id'] = $account_id;
        $settings['cloudflare_domain'] = $domain;
        $settings['cloudflare_worker_name'] = $worker_name;

        if (array_key_exists('clamav_enabled', $input)) {
            $settings['clamav_enabled'] = (string) $input['clamav_enabled'] === '1';
        }
        $clamav_socket = trim((string) ($input['clamav_socket'] ?? $settings['clamav_socket']));
        if ($clamav_socket !== '' && strpos($clamav_socket, '/run/clamav/') !== 0 && strpos($clamav_socket, '/var/run/clamav/') !== 0) {
            return new WP_Error('hccs_invalid_clamav_socket', __('The ClamAV socket must be under /run/clamav/ or /var/run/clamav/.', 'helpcenter-communication-suite'));
        }
        if ($clamav_socket !== '' && preg_match('/[\\r\\n\\0]/', $clamav_socket)) {
            return new WP_Error('hccs_invalid_clamav_socket', __('The ClamAV socket path contains invalid characters.', 'helpcenter-communication-suite'));
        }
        $clamav_timeout = absint($input['clamav_timeout'] ?? $settings['clamav_timeout']);
        if ($clamav_timeout < 3 || $clamav_timeout > 60) {
            return new WP_Error('hccs_invalid_clamav_timeout', __('The ClamAV timeout must be between 3 and 60 seconds.', 'helpcenter-communication-suite'));
        }
        $settings['clamav_socket'] = $clamav_socket !== '' ? $clamav_socket : '/run/clamav/clamd.ctl';
        $settings['clamav_timeout'] = $clamav_timeout;

        $cf_token = trim((string) ($input['cloudflare_api_token'] ?? ''));
        if ($cf_token !== '') {
            if (strlen($cf_token) < 20 || !self::store_secret($settings, 'cloudflare_api_token', $cf_token)) {
                return new WP_Error('hccs_invalid_cloudflare_token', __('The Cloudflare API token could not be encrypted or does not look valid.', 'helpcenter-communication-suite'));
            }
            $settings['cloudflare_worker_status'] = 'not_tested';
        }
        if (!self::save_raw($settings)) {
            return new WP_Error('hccs_integration_save_failed', __('The integration settings could not be saved.', 'helpcenter-communication-suite'));
        }
        return true;
    }

    public static function smtp2go_api_key(): string {
        return self::secret_value('smtp2go_api_key');
    }

    public static function clamav_socket(): string {
        if (defined('HCCS_CLAMAV_SOCKET') && is_string(HCCS_CLAMAV_SOCKET) && trim(HCCS_CLAMAV_SOCKET) !== '') {
            return trim(HCCS_CLAMAV_SOCKET);
        }
        $settings = self::raw_settings();
        return !empty($settings['clamav_enabled']) ? (string) $settings['clamav_socket'] : '';
    }

    public static function clamav_timeout(): int {
        if (defined('HCCS_CLAMAV_TIMEOUT')) return max(3, min(60, absint(HCCS_CLAMAV_TIMEOUT)));
        $settings = self::raw_settings();
        return max(3, min(60, absint($settings['clamav_timeout'] ?? 15)));
    }


    public static function inbound_secret(bool $create = true): string {
        $secret = self::secret_value('inbound_hmac_secret');
        if (strlen($secret) >= 32 || !$create) return $secret;
        $settings = self::raw_settings();
        try {
            $secret = bin2hex(random_bytes(32));
        } catch (Throwable $error) {
            return '';
        }
        if (!self::store_secret($settings, 'inbound_hmac_secret', $secret) || !self::save_raw($settings)) return '';
        return $secret;
    }

    public static function smtp2go_webhook_token(bool $create = true): string {
        $token = self::secret_value('smtp2go_webhook_token');
        if (strlen($token) >= 32 || !$create) return $token;
        $settings = self::raw_settings();
        try {
            $token = bin2hex(random_bytes(32));
        } catch (Throwable $error) {
            return '';
        }
        if (!self::store_secret($settings, 'smtp2go_webhook_token', $token) || !self::save_raw($settings)) return '';
        return $token;
    }

    /**
     * Detect common SMTP plugins which integrate through WordPress's wp_mail().
     * Their SMTP credentials are intentionally not copied or read by this plugin.
     */
    /**
     * Inventory installed mail transports without reading their private options.
     * The custom Control Centre is a front-end workspace, so load WordPress's
     * plugin metadata helper when it has not already been included.
     */
    public static function installed_mailer_plugins(): array {
        $active = get_option('active_plugins', array());
        if (!is_array($active)) $active = array();
        if (function_exists('is_multisite') && is_multisite()) {
            $network = get_site_option('active_sitewide_plugins', array());
            if (is_array($network)) $active = array_merge($active, array_keys($network));
        }
        $active = array_values(array_unique(array_map('strval', $active)));

        if (!function_exists('get_plugins')) {
            $plugin_api = ABSPATH . 'wp-admin/includes/plugin.php';
            if (is_file($plugin_api)) require_once $plugin_api;
        }
        $installed = function_exists('get_plugins') ? get_plugins() : array();
        if (!is_array($installed)) $installed = array();

        $known = array(
            'wp-mail-smtp/wp_mail_smtp.php' => 'WP Mail SMTP',
            'fluent-smtp/fluent-smtp.php' => 'FluentSMTP',
            'post-smtp/postman-smtp.php' => 'Post SMTP',
            'easy-wp-smtp/easy-wp-smtp.php' => 'Easy WP SMTP',
            'smtp-mailer/smtp-mailer.php' => 'SMTP Mailer',
            'wp-smtp/wp-smtp.php' => 'WP SMTP',
            'sendgrid-email-delivery-simplified/wpsendgrid.php' => 'SendGrid',
            'mailgun/mailgun.php' => 'Mailgun',
            'amazon-ses-and-smtp-mailer/amazon-ses-and-smtp-mailer.php' => 'Amazon SES Mailer',
            'smtp2go/smtp2go.php' => 'SMTP2GO for WordPress',
        );
        $mail_transport_pattern = '/(?:smtp|mailgun|sendgrid|postmark|brevo|sendinblue|mailjet|sparkpost|mailersend|amazon[\s_-]*ses|email[\s_-]*delivery|mail[\s_-]*delivery)/i';
        $inventory = array();

        // If plugin metadata is unavailable (for example in a minimal CLI test),
        // still identify supported providers from their active plugin paths.
        if (!$installed) {
            foreach ($active as $plugin_file) {
                $name = $known[$plugin_file] ?? '';
                if ($name === '' && preg_match($mail_transport_pattern, $plugin_file)) {
                    $name = sanitize_text_field(ucwords(str_replace(array('/', '-', '_'), ' ', dirname($plugin_file))));
                }
                if ($name !== '') {
                    $inventory[$plugin_file] = array(
                        'name' => $name,
                        'file' => $plugin_file,
                        'active' => true,
                    );
                }
            }
            return array_values($inventory);
        }

        foreach ($installed as $plugin_file => $headers) {
            $plugin_file = (string) $plugin_file;
            $headers = is_array($headers) ? $headers : array();
            $name = (string) ($known[$plugin_file] ?? '');
            $header_name = sanitize_text_field((string) ($headers['Name'] ?? ''));
            $slug = dirname($plugin_file);
            $matches_smtp2go = stripos($plugin_file, 'smtp2go/') === 0 || stripos($plugin_file, 'smtp2go-') === 0;
            if ($matches_smtp2go) {
                $name = 'SMTP2GO for WordPress';
            } elseif ($name === '' && preg_match($mail_transport_pattern, $plugin_file . ' ' . $header_name)) {
                $name = $header_name !== '' ? $header_name : sanitize_text_field(ucwords(str_replace(array('/', '-', '_'), ' ', $slug)));
            }
            if ($name === '') continue;
            $inventory[$plugin_file] = array(
                'name' => $name,
                'file' => $plugin_file,
                'active' => in_array($plugin_file, $active, true),
            );
        }

        // Preserve the explicit known-provider list if a site uses a plugin
        // bootstrap file not returned by get_plugins() due to unusual packaging.
        foreach ($active as $plugin_file) {
            if (isset($inventory[$plugin_file])) continue;
            $name = $known[$plugin_file] ?? '';
            if ($name === '' && (stripos($plugin_file, 'smtp2go/') === 0 || stripos($plugin_file, 'smtp2go-') === 0)) {
                $name = 'SMTP2GO for WordPress';
            }
            if ($name !== '') {
                $inventory[$plugin_file] = array('name' => $name, 'file' => $plugin_file, 'active' => true);
            }
        }
        return array_values($inventory);
    }

    public static function detected_mailer_plugins(): array {
        return array_values(array_filter(self::installed_mailer_plugins(), static function ($plugin) {
            return !empty($plugin['active']);
        }));
    }

    public static function mail_transport_status(): array {
        $settings = self::raw_settings();
        $mode = in_array($settings['mail_transport'], array('auto', 'wordpress', 'smtp2go'), true) ? $settings['mail_transport'] : 'auto';
        $plugins = self::detected_mailer_plugins();
        $api_key = self::smtp2go_api_key();
        $selected = 'unconfigured';
        $reason = __('No SMTP transport is configured. Connect SMTP2GO or select an installed WordPress SMTP plugin.', 'helpcenter-communication-suite');
        if ($mode === 'wordpress') {
            if (count($plugins) > 1) {
                $selected = 'unconfigured';
                $reason = __('More than one supported SMTP plugin is active. Disable duplicates so WordPress has one mail transport, then test it again.', 'helpcenter-communication-suite');
            } else {
                $selected = 'wordpress';
                $reason = $plugins
                    ? sprintf(__('Using WordPress mailer through %s. Its existing credentials and settings remain untouched.', 'helpcenter-communication-suite'), (string) $plugins[0]['name'])
                    : __('WordPress mailer selected. This uses the server mail function unless another plugin supplies SMTP; send a test email before use.', 'helpcenter-communication-suite');
            }
        } elseif ($mode === 'smtp2go') {
            if ($api_key !== '') {
                $selected = 'smtp2go';
                $reason = __('Using the SMTP2GO API directly from the WordPress server.', 'helpcenter-communication-suite');
            } else {
                $reason = __('SMTP2GO is selected, but no API key is saved. Enter the key or choose WordPress mailer.', 'helpcenter-communication-suite');
            }
        } elseif (count($plugins) > 1) {
            $selected = 'unconfigured';
            $reason = __('Automatic mode detected multiple active SMTP plugins. Disable duplicates, or explicitly select SMTP2GO API as the transport.', 'helpcenter-communication-suite');
        } elseif ($plugins) {
            $selected = 'wordpress';
            $reason = sprintf(__('Automatic mode detected %s and will reuse it through wp_mail(). No SMTP settings are copied.', 'helpcenter-communication-suite'), (string) $plugins[0]['name']);
        } elseif ($api_key !== '') {
            $selected = 'smtp2go';
            $reason = __('No supported SMTP plugin was detected, so Automatic mode uses the saved SMTP2GO API connection.', 'helpcenter-communication-suite');
        }
        return array(
            'mode' => $mode,
            'selected' => $selected,
            'reason' => $reason,
            'plugins' => $plugins,
            'installed_plugins' => self::installed_mailer_plugins(),
            'smtp2go_configured' => $api_key !== '',
            'smtp2go_webhook_configured' => strlen(self::smtp2go_webhook_token(false)) >= 32,
        );
    }

    private static function smtp2go_request(string $path, array $body = array()) {
        $key = self::smtp2go_api_key();
        if ($key === '') return new WP_Error('hccs_smtp2go_not_configured', __('Save an SMTP2GO API key in Communication Suite → Integrations first.', 'helpcenter-communication-suite'));
        $response = wp_remote_post(self::SMTP2GO_URL . ltrim($path, '/'), array(
            'timeout' => 25,
            'redirection' => 0,
            'headers' => array(
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-Smtp2go-Api-Key' => $key,
            ),
            'body' => wp_json_encode($body),
        ));
        if (is_wp_error($response)) return new WP_Error('hccs_smtp2go_network_error', __('Could not reach SMTP2GO. Check outbound HTTPS connectivity and try again.', 'helpcenter-communication-suite'));
        $status = (int) wp_remote_retrieve_response_code($response);
        $payload = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($payload) || !empty($payload['error']) || !empty($payload['data']['error'])) {
            $message = is_array($payload) ? (string) ($payload['data']['error'] ?? $payload['error'] ?? '') : '';
            return new WP_Error('hccs_smtp2go_api_error', $message !== '' ? sanitize_text_field($message) : sprintf(__('SMTP2GO returned HTTP %d. Verify the API key and its permissions.', 'helpcenter-communication-suite'), $status), array('status' => $status));
        }
        return $payload;
    }

    public static function test_smtp2go() {
        $result = self::smtp2go_request('domain/view', array());
        if (is_wp_error($result)) return $result;
        $settings = self::raw_settings();
        $settings['last_smtp2go_test_at'] = current_time('mysql', true);
        self::save_raw($settings);
        return array('ok' => true, 'message' => __('SMTP2GO authenticated successfully. The account API is reachable.', 'helpcenter-communication-suite'));
    }

    private static function find_smtp2go_webhook_id(array $payload, string $url): string {
        $stack = array($payload);
        while ($stack) {
            $node = array_pop($stack);
            if (!is_array($node)) continue;
            $candidate_url = (string) ($node['url'] ?? $node['webhook_url'] ?? '');
            $candidate_id = $node['id'] ?? $node['webhook_id'] ?? '';
            if ($candidate_url === $url && (is_int($candidate_id) || (is_string($candidate_id) && ctype_digit($candidate_id)))) {
                return (string) $candidate_id;
            }
            foreach ($node as $value) if (is_array($value)) $stack[] = $value;
        }
        return '';
    }

    private static function find_smtp2go_result_id(array $payload): string {
        $stack = array($payload);
        while ($stack) {
            $node = array_pop($stack);
            if (!is_array($node)) continue;
            $candidate_id = $node['id'] ?? $node['webhook_id'] ?? '';
            if (is_int($candidate_id) || (is_string($candidate_id) && ctype_digit($candidate_id))) return (string) $candidate_id;
            foreach ($node as $value) if (is_array($value)) $stack[] = $value;
        }
        return '';
    }

    public static function register_smtp2go_webhook() {
        $token = self::smtp2go_webhook_token();
        if (strlen($token) < 32) return new WP_Error('hccs_webhook_token_missing', __('The webhook security token could not be generated.', 'helpcenter-communication-suite'));
        $url = rest_url('hccs/v1/webhooks/smtp2go');
        $events = array('processed', 'delivered', 'bounce', 'reject', 'spam', 'unsubscribe', 'open', 'click');
        $settings = self::raw_settings();
        $existing_id = (string) ($settings['smtp2go_webhook_id'] ?? '');
        $body = array(
            'url' => $url,
            'events' => $events,
            'output_format' => 'json',
            'auth_header_type' => 'bearer',
            'auth_header_value' => $token,
        );

        // Reuse the ID saved after the first successful registration. This makes
        // repeated clicks update the same provider webhook instead of consuming
        // another webhook slot or creating duplicates.
        $payload = null;
        $action = 'updated';
        if ($existing_id !== '' && ctype_digit($existing_id)) {
            $body['id'] = (int) $existing_id;
            $payload = self::smtp2go_request('webhook/edit', $body);
        }

        // If no provider ID is stored (first setup or an older release), inspect
        // the provider list before adding. Never add blindly when inspection fails.
        if ($existing_id === '' || !ctype_digit($existing_id)) {
            $view = self::smtp2go_request('webhook/view', array());
            if (is_wp_error($view)) {
                return new WP_Error('hccs_smtp2go_webhook_inspection_failed', __('Could not inspect existing SMTP2GO webhooks. No new webhook was created; verify that this API key can view and manage webhooks.', 'helpcenter-communication-suite'));
            }
            $existing_id = self::find_smtp2go_webhook_id($view, $url);
            if ($existing_id !== '') {
                $body['id'] = (int) $existing_id;
                $payload = self::smtp2go_request('webhook/edit', $body);
                $action = 'updated';
            } else {
                $payload = self::smtp2go_request('webhook/add', $body);
                $action = 'registered';
            }
        } elseif (is_wp_error($payload)) {
            // A saved ID can be stale if the webhook was removed in SMTP2GO.
            // Refresh the provider list before deciding whether to create a new one.
            $view = self::smtp2go_request('webhook/view', array());
            if (is_wp_error($view)) return $payload;
            $refreshed_id = self::find_smtp2go_webhook_id($view, $url);
            if ($refreshed_id !== '' && $refreshed_id !== $existing_id) {
                $body['id'] = (int) $refreshed_id;
                $payload = self::smtp2go_request('webhook/edit', $body);
                $existing_id = $refreshed_id;
                $action = 'updated';
            } elseif ($refreshed_id === '') {
                unset($body['id']);
                $payload = self::smtp2go_request('webhook/add', $body);
                $existing_id = '';
                $action = 'registered';
            }
        }
        if (is_wp_error($payload)) return $payload;

        $response_id = self::find_smtp2go_result_id(is_array($payload) ? $payload : array());
        if ($response_id !== '') $existing_id = $response_id;
        if ($existing_id === '' || !ctype_digit($existing_id)) {
            // Some response envelopes omit the ID; read it back before calling
            // registration complete so the next run can still be idempotent.
            $view = self::smtp2go_request('webhook/view', array());
            if (is_wp_error($view)) {
                return new WP_Error('hccs_smtp2go_webhook_id_missing', __('SMTP2GO accepted the webhook request but did not return its ID, and the webhook list could not be read back. Verify the provider webhook list before retrying.', 'helpcenter-communication-suite'));
            }
            $existing_id = self::find_smtp2go_webhook_id($view, $url);
        }

        $settings = self::raw_settings();
        $settings['smtp2go_webhook_id'] = $existing_id;
        $settings['smtp2go_webhook_status'] = $existing_id !== '' ? $action : 'registered_id_unconfirmed';
        self::save_raw($settings);
        HCCS_Inboxes::audit('integration.smtp2go_webhook_' . $action, 'integration', 0, array(
            'webhook_id' => $existing_id,
            'url' => $url,
            'id_confirmed' => $existing_id !== '',
        ));
        return array('ok' => true, 'action' => $action, 'webhook_id' => $existing_id, 'id_confirmed' => $existing_id !== '');
    }

    public static function test_wordpress_mailer(string $to) {
        $to = sanitize_email($to);
        if (!is_email($to)) return new WP_Error('hccs_invalid_test_recipient', __('Enter a valid email address for the test message.', 'helpcenter-communication-suite'));
        $subject = sprintf(__('Communication Suite mailer test from %s', 'helpcenter-communication-suite'), wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES));
        $body = '<p>' . esc_html__('This is a test message from the HelpCenter Communication Suite WordPress mailer integration.', 'helpcenter-communication-suite') . '</p>';
        $sent = wp_mail($to, $subject, $body, array('Content-Type: text/html; charset=UTF-8'));
        if (!$sent) return new WP_Error('hccs_wordpress_mailer_test_failed', __('WordPress wp_mail() returned false. Check the active SMTP plugin log and mailer configuration.', 'helpcenter-communication-suite'));
        $settings = self::raw_settings();
        $settings['last_mail_test_at'] = current_time('mysql', true);
        self::save_raw($settings);
        return array('ok' => true, 'message' => __('WordPress accepted the test message. Check the recipient mailbox and the installed SMTP plugin delivery log.', 'helpcenter-communication-suite'));
    }

    public static function selected_transport() {
        $status = self::mail_transport_status();
        if ($status['selected'] === 'unconfigured') return new WP_Error('hccs_mail_transport_not_configured', $status['reason']);
        if ($status['selected'] === 'smtp2go' && self::smtp2go_api_key() === '') return new WP_Error('hccs_smtp2go_not_configured', $status['reason']);
        return $status['selected'];
    }

    /**
     * Deliver one customer-facing email via either the existing WordPress mailer
     * (and its SMTP plugin) or SMTP2GO's API. Attachments are passed as bytes.
     */
    public static function send_customer_email(array $email) {
        $transport=self::selected_transport(); if(is_wp_error($transport)) return $transport;
        $to_input=$email['to']??''; $to_input=is_array($to_input)?$to_input:array($to_input);
        $cc_input=$email['cc']??array(); $cc_input=is_array($cc_input)?$cc_input:array($cc_input);
        $to_addresses=array(); $cc_addresses=array(); $seen=array();
        foreach(array($to_input,$cc_input) as $list_index=>$list) foreach($list as $address) {
            if(!is_scalar($address)) return new WP_Error('hccs_invalid_outbound_recipient',__('A To or Cc recipient is invalid.','helpcenter-communication-suite'));
            $normalized=sanitize_email(trim((string)$address));
            if(!is_email($normalized)) return new WP_Error('hccs_invalid_outbound_recipient',__('A To or Cc recipient is invalid.','helpcenter-communication-suite'));
            $key=strtolower($normalized); if(isset($seen[$key])) continue; $seen[$key]=true;
            if($list_index===0) $to_addresses[]=$normalized; else $cc_addresses[]=$normalized;
        }
        $from=sanitize_email((string)($email['from']??'')); $subject=sanitize_text_field((string)($email['subject']??''));
        if(!$to_addresses || count($to_addresses)+count($cc_addresses)>20 || !is_email($from) || $subject==='') return new WP_Error('hccs_invalid_outbound_email',__('The email sender, recipient or subject is invalid.','helpcenter-communication-suite'));
        $body=(string)($email['text_body']??''); $html=(string)($email['html_body']??nl2br(esc_html($body),false));
        $headers=is_array($email['custom_headers']??null)?$email['custom_headers']:array();
        $attachments=is_array($email['attachments']??null)?$email['attachments']:array();
        if($transport==='wordpress') {
            $paths=array();
            try {
                foreach($attachments as $attachment) {
                    $bytes=(string)($attachment['bytes']??''); if($bytes==='') continue;
                    $name=sanitize_file_name((string)($attachment['filename']??'attachment.bin')); $path=wp_tempnam($name);
                    if(!is_string($path)||$path==='') return new WP_Error('hccs_mail_attachment_temp_failed',__('A secure temporary file could not be prepared.','helpcenter-communication-suite'));
                    $paths[]=$path; @chmod($path,0600);
                    if(file_put_contents($path,$bytes,LOCK_EX)===false) return new WP_Error('hccs_mail_attachment_temp_failed',__('A secure temporary attachment file could not be written.','helpcenter-communication-suite'));
                }
                $mail_headers=array(!empty($email['from_name'])?'From: '.sanitize_text_field((string)$email['from_name']).' <'.$from.'>':'From: '.$from,'Content-Type: text/html; charset=UTF-8');
                if($cc_addresses) $mail_headers[]='Cc: '.implode(', ',$cc_addresses);
                foreach($headers as $header) {
                    $name=preg_replace('/[^A-Za-z0-9-]/','',(string)($header['header']??''));
                    $value=trim(str_replace(array("\r","\n"),'',(string)($header['value']??'')));
                    if($name!==''&&$value!=='') $mail_headers[]=$name.': '.$value;
                }
                $sent=wp_mail($to_addresses,$subject,$html!==''?$html:esc_html($body),$mail_headers,$paths);
                if(!$sent) return new WP_Error('hccs_wordpress_mail_failed',__('The installed WordPress mailer rejected the message. Check the configured SMTP plugin delivery log.','helpcenter-communication-suite'));
                return array('transport'=>'wordpress','provider_email_id'=>'','provider_delivery_status'=>'unknown');
            } finally { foreach($paths as $path) if(is_string($path)&&is_file($path)) @unlink($path); }
        }
        $smtp_attachments=array(); $total_bytes=0;
        foreach($attachments as $attachment) {
            $bytes=(string)($attachment['bytes']??''); $total_bytes+=strlen($bytes);
            if($total_bytes>40*1024*1024) return new WP_Error('hccs_attachment_limit',__('Combined email attachments exceed the 40 MB SMTP2GO limit.','helpcenter-communication-suite'));
            $smtp_attachments[]=array('filename'=>sanitize_file_name((string)($attachment['filename']??'attachment.bin')),'fileblob'=>base64_encode($bytes),'mimetype'=>sanitize_mime_type((string)($attachment['mime_type']??'application/octet-stream')));
        }
        $payload=array(
            'sender'=>!empty($email['from_name'])?sanitize_text_field((string)$email['from_name']).' <'.$from.'>':$from,
            'to'=>$to_addresses,'cc'=>$cc_addresses,'subject'=>$subject,
            'text_body'=>$body!==''?$body:wp_strip_all_tags($html),'html_body'=>$html,
            'attachments'=>$smtp_attachments,'custom_headers'=>$headers,'fastaccept'=>true
        );
        $response=wp_remote_post(self::SMTP2GO_URL.'email/send',array(
            'timeout'=>25,'redirection'=>0,
            'headers'=>array('Content-Type'=>'application/json','Accept'=>'application/json','X-Smtp2go-Api-Key'=>self::smtp2go_api_key()),
            'body'=>wp_json_encode($payload)
        ));
        if(is_wp_error($response)) return new WP_Error('hccs_smtp2go_network_error',$response->get_error_message());
        $http=(int)wp_remote_retrieve_response_code($response); $result=json_decode((string)wp_remote_retrieve_body($response),true);
        $data=is_array($result)?($result['data']??array()):array();
        $failed=$http<200||$http>=300||!is_array($data)||!empty($data['failed'])||empty($data['succeeded'])||!empty($data['error']);
        if($failed) {
            $reason='SMTP2GO rejected the message (HTTP '.$http.').';
            if(!empty($data['failures'])&&is_array($data['failures'])) $reason.=' '.implode('; ',array_map('sanitize_text_field',$data['failures']));
            elseif(!empty($data['error'])) $reason.=' '.sanitize_text_field((string)$data['error']);
            return new WP_Error('hccs_smtp2go_send_failed',$reason,array('status'=>$http));
        }
        return array('transport'=>'smtp2go','provider_email_id'=>sanitize_text_field((string)($data['email_id']??'')),'provider_delivery_status'=>'processed');
    }

    private static function cloudflare_token(): string {
        return self::secret_value('cloudflare_api_token');
    }

    private static function cloudflare_request(string $method, string $path, ?array $body = null) {
        $token = self::cloudflare_token();
        if ($token === '') return new WP_Error('hccs_cloudflare_not_configured', __('Save a Cloudflare API token in Communication Suite → Integrations first.', 'helpcenter-communication-suite'));
        $url = self::CLOUDFLARE_URL . ltrim($path, '/');
        $args = array(
            'method' => strtoupper($method),
            'timeout' => 40,
            'redirection' => 0,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ),
        );
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) return new WP_Error('hccs_cloudflare_network_error', __('Cloudflare could not be reached over HTTPS. Check outbound network access.', 'helpcenter-communication-suite'));
        $http = (int) wp_remote_retrieve_response_code($response);
        $payload = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($http < 200 || $http >= 300 || !is_array($payload) || empty($payload['success'])) {
            $messages = array();
            if (is_array($payload['errors'] ?? null)) {
                foreach ($payload['errors'] as $error) {
                    if (!empty($error['message'])) $messages[] = sanitize_text_field((string) $error['message']);
                }
            }
            $message = $messages ? implode('; ', $messages) : sprintf(__('Cloudflare API returned HTTP %d. Check token permissions and zone/account IDs.', 'helpcenter-communication-suite'), $http);
            return new WP_Error('hccs_cloudflare_api_error', $message, array('status' => $http, 'errors' => $payload['errors'] ?? array()));
        }
        return is_array($payload['result'] ?? null) ? $payload['result'] : array();
    }

    private static function cloudflare_context(): array {
        $settings = self::raw_settings();
        return array(
            'account_id' => (string) $settings['cloudflare_account_id'],
            'zone_id' => (string) $settings['cloudflare_zone_id'],
            'domain' => (string) $settings['cloudflare_domain'],
            'worker_name' => (string) $settings['cloudflare_worker_name'],
        );
    }

    public static function connect_cloudflare() {
        $context = self::cloudflare_context();
        if (!preg_match('/^[a-f0-9]{32}$/i', $context['account_id']) || $context['domain'] === '') {
            return new WP_Error('hccs_cloudflare_settings_missing', __('Enter the Cloudflare Account ID and the email domain, then save this page.', 'helpcenter-communication-suite'));
        }
        $verify = self::cloudflare_request('GET', '/user/tokens/verify');
        if (is_wp_error($verify)) return $verify;
        if (strtolower((string) ($verify['status'] ?? '')) !== 'active') return new WP_Error('hccs_cloudflare_token_inactive', __('Cloudflare reports this API token is not active.', 'helpcenter-communication-suite'));
        $account = self::cloudflare_request('GET', '/accounts/' . rawurlencode($context['account_id']));
        if (is_wp_error($account)) return $account;
        $zones = self::cloudflare_request('GET', '/zones?name=' . rawurlencode($context['domain']) . '&status=active&per_page=50');
        if (is_wp_error($zones)) return $zones;
        $zone_id = '';
        foreach ($zones as $zone) {
            if (!is_array($zone) || strtolower((string) ($zone['name'] ?? '')) !== strtolower($context['domain'])) continue;
            $zone_account = strtolower((string) ($zone['account']['id'] ?? ''));
            if ($zone_account !== '' && $zone_account !== strtolower($context['account_id'])) continue;
            $zone_id = (string) ($zone['id'] ?? '');
            break;
        }
        if ($zone_id === '') return new WP_Error('hccs_cloudflare_zone_missing', __('The domain was not found as an active zone in the connected Cloudflare account.', 'helpcenter-communication-suite'));
        $settings = self::raw_settings();
        $settings['cloudflare_zone_id'] = $zone_id;
        $settings['last_cloudflare_test_at'] = current_time('mysql', true);
        $settings['cloudflare_worker_status'] = $settings['cloudflare_worker_status'] === 'deployed' ? 'deployed' : 'connected';
        self::save_raw($settings);
        return array('ok' => true, 'zone_id' => $zone_id, 'domain' => $context['domain'], 'account_name' => (string) ($account['name'] ?? ''));
    }

    private static function cloudflare_worker_source(): string {
        return <<<'JS'
const MAX_RAW = 15 * 1024 * 1024;
function base64Bytes(bytes) {
  let binary = "";
  for (let i = 0; i < bytes.length; i += 0x8000) {
    binary += String.fromCharCode(...bytes.subarray(i, Math.min(i + 0x8000, bytes.length)));
  }
  return btoa(binary);
}
async function sign(timestamp, body, secret) {
  const key = await crypto.subtle.importKey("raw", new TextEncoder().encode(secret), {name:"HMAC",hash:"SHA-256"}, false, ["sign"]);
  const digest = new Uint8Array(await crypto.subtle.sign("HMAC", key, new TextEncoder().encode(timestamp + "." + body)));
  return "sha256=" + Array.from(digest, b => b.toString(16).padStart(2, "0")).join("");
}
export default {
  async email(message, env) {
    if (!env.INBOUND_WORDPRESS_URL || !env.INBOUND_WEBHOOK_SECRET) {
      message.setReject("Inbound forwarding is not configured.");
      return;
    }
    if (message.rawSize <= 0 || message.rawSize > MAX_RAW) {
      message.setReject("Message exceeds the supported 15 MB receiving limit.");
      return;
    }
    const raw = await new Response(message.raw).arrayBuffer();
    if (!raw.byteLength || raw.byteLength > MAX_RAW) {
      message.setReject("Message exceeds the supported 15 MB receiving limit.");
      return;
    }
    const body = JSON.stringify({
      raw_mime: base64Bytes(new Uint8Array(raw)),
      envelope_recipient: message.to.trim().toLowerCase()
    });
    const timestamp = Math.floor(Date.now() / 1000).toString();
    const signature = await sign(timestamp, body, env.INBOUND_WEBHOOK_SECRET);
    let response;
    try {
      response = await fetch(env.INBOUND_WORDPRESS_URL, {
        method: "POST",
        headers: {
          "content-type": "application/json",
          "x-hccs-timestamp": timestamp,
          "x-hccs-signature": signature
        },
        body,
        signal: AbortSignal.timeout(20000)
      });
    } catch (error) {
      console.error(JSON.stringify({event:"wordpress_transport_failed", message:String(error)}));
      throw error;
    }
    if (response.ok) return;
    const status = response.status;
    if (status >= 400 && status < 500 && ![408,425,429].includes(status)) {
      message.setReject("WordPress rejected the inbound email (HTTP " + status + ").");
      return;
    }
    throw new Error("WordPress inbound endpoint returned HTTP " + status + ".");
  },
  async fetch(request) {
    const url = new URL(request.url);
    if (url.pathname === "/health") {
      return Response.json({service:"hccs-email-ingress",status:"ok"});
    }
    return new Response("Not found", {status:404});
  }
};
JS;
    }

    private static function cloudflare_upload_worker(string $account_id, string $worker_name, string $wordpress_url) {
        $boundary = '----HCCS' . wp_generate_password(24, false, false);
        $metadata = array(
            'main_module' => 'index.mjs',
            'compatibility_date' => gmdate('Y-m-d'),
            'workers_dev' => true,
            'bindings' => array(array(
                'type' => 'plain_text',
                'name' => 'INBOUND_WORDPRESS_URL',
                'text' => $wordpress_url,
            )),
        );
        $body = '';
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Disposition: form-data; name=\"metadata\"; filename=\"metadata.json\"\r\n";
        $body .= "Content-Type: application/json\r\n\r\n";
        $body .= wp_json_encode($metadata) . "\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Disposition: form-data; name=\"index.mjs\"; filename=\"index.mjs\"\r\n";
        $body .= "Content-Type: application/javascript+module\r\n\r\n";
        $body .= self::cloudflare_worker_source() . "\r\n";
        $body .= '--' . $boundary . "--\r\n";

        $url = self::CLOUDFLARE_URL . 'accounts/' . rawurlencode($account_id) . '/workers/scripts/' . rawurlencode($worker_name);
        $response = wp_remote_request($url, array(
            'method' => 'PUT',
            'timeout' => 60,
            'redirection' => 0,
            'headers' => array(
                'Authorization' => 'Bearer ' . self::cloudflare_token(),
                'Accept' => 'application/json',
                'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
            ),
            'body' => $body,
        ));
        if (is_wp_error($response)) return new WP_Error('hccs_cloudflare_worker_upload', __('Could not upload the inbound Worker to Cloudflare.', 'helpcenter-communication-suite'));
        $status = (int) wp_remote_retrieve_response_code($response);
        $payload = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($payload) || empty($payload['success'])) {
            $message = '';
            foreach (($payload['errors'] ?? array()) as $error) if (!empty($error['message'])) $message .= sanitize_text_field((string) $error['message']) . ' ';
            return new WP_Error('hccs_cloudflare_worker_upload_failed', $message !== '' ? trim($message) : sprintf(__('Cloudflare Worker upload failed (HTTP %d).', 'helpcenter-communication-suite'), $status));
        }
        return $payload['result'] ?? array();
    }

    public static function deploy_cloudflare_worker() {
        $connected = self::connect_cloudflare();
        if (is_wp_error($connected)) return $connected;
        $context = self::cloudflare_context();
        $secret = self::inbound_secret();
        if (strlen($secret) < 32) return new WP_Error('hccs_inbound_secret_missing', __('The inbound signing secret could not be generated.', 'helpcenter-communication-suite'));
        $url = rest_url('hccs/v1/inbound');
        $uploaded = self::cloudflare_upload_worker($context['account_id'], $context['worker_name'], $url);
        if (is_wp_error($uploaded)) return $uploaded;
        $secret_result = self::cloudflare_request('PUT', '/accounts/' . rawurlencode($context['account_id']) . '/workers/scripts/' . rawurlencode($context['worker_name']) . '/secrets', array(
            'name' => 'INBOUND_WEBHOOK_SECRET',
            'text' => $secret,
            'type' => 'secret_text',
        ));
        if (is_wp_error($secret_result)) {
            $settings = self::raw_settings();
            $settings['cloudflare_worker_status'] = 'uploaded_secret_missing';
            self::save_raw($settings);
            return new WP_Error('hccs_cloudflare_worker_secret_failed', __('The Worker code uploaded, but its HMAC secret could not be installed. Inbound routing has not been enabled.', 'helpcenter-communication-suite'));
        }
        $subdomain = self::cloudflare_request('GET', '/accounts/' . rawurlencode($context['account_id']) . '/workers/subdomain');
        $worker_url = '';
        if (!is_wp_error($subdomain) && !empty($subdomain['subdomain'])) {
            $worker_url = 'https://' . $context['worker_name'] . '.' . sanitize_key((string) $subdomain['subdomain']) . '.workers.dev';
        }
        $settings = self::raw_settings();
        $settings['cloudflare_worker_status'] = 'deployed';
        $settings['cloudflare_worker_url'] = $worker_url;
        $settings['cloudflare_worker_deployed_at'] = current_time('mysql', true);
        self::save_raw($settings);
        HCCS_Inboxes::audit('integration.cloudflare_worker_deployed', 'integration', 0, array(
            'worker_name' => $context['worker_name'],
            'worker_url' => $worker_url,
            'wordpress_endpoint' => $url,
        ));
        return array('ok' => true, 'worker_name' => $context['worker_name'], 'worker_url' => $worker_url);
    }

    public static function test_cloudflare_worker() {
        $settings = self::raw_settings();
        $worker_url = rtrim(esc_url_raw((string) ($settings['cloudflare_worker_url'] ?? '')), '/');
        if ($worker_url === '') return new WP_Error('hccs_cloudflare_worker_not_deployed', __('Deploy the inbound Worker before testing it.', 'helpcenter-communication-suite'));
        $response = wp_remote_get($worker_url . '/health', array(
            'timeout' => 15,
            'redirection' => 0,
            'headers' => array('Accept' => 'application/json'),
        ));
        if (is_wp_error($response)) return new WP_Error('hccs_cloudflare_worker_unreachable', __('The deployed Worker health endpoint could not be reached over HTTPS.', 'helpcenter-communication-suite'));
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code !== 200 || !is_array($data) || ($data['status'] ?? '') !== 'ok') {
            return new WP_Error('hccs_cloudflare_worker_unhealthy', sprintf(__('Worker health check returned an unexpected response (HTTP %d).', 'helpcenter-communication-suite'), $code));
        }
        $settings['last_cloudflare_test_at'] = current_time('mysql', true);
        $settings['cloudflare_worker_status'] = 'deployed';
        self::save_raw($settings);
        return array('ok' => true, 'worker_url' => $worker_url, 'message' => __('Cloudflare inbound Worker is responding to health checks.', 'helpcenter-communication-suite'));
    }

    public static function test_clamav() {
        if (!class_exists('HCCS_Scanner') || !HCCS_Scanner::clamav_configured()) {
            return new WP_Error('hccs_clamav_not_ready', __('A local ClamAV socket was not detected. Install/start clamd on the WordPress host and verify the socket path and PHP access permissions.', 'helpcenter-communication-suite'));
        }
        $eicar = 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
        $result = HCCS_Scanner::clamav_scan('pending', $eicar, array(
            'attachment_id' => 0,
            'kind' => 'test',
            'file_name' => 'eicar-test.txt',
            'mime_type' => 'text/plain',
            'file_size' => strlen($eicar),
        ));
        if ($result !== 'quarantined') {
            return new WP_Error('hccs_clamav_test_failed', __('ClamAV did not return the expected malware-test verdict. Check the clamd socket, permissions, daemon logs and StreamMaxLength. The test file was not stored.', 'helpcenter-communication-suite'));
        }
        return array('ok' => true, 'message' => __('ClamAV connection test passed: the daemon detected the standard EICAR test signature. No attachment was stored.', 'helpcenter-communication-suite'));
    }

    public static function cloudflare_mx_records() {
        $context = self::cloudflare_context();
        if ($context['zone_id'] === '' || $context['domain'] === '') {
            return new WP_Error('hccs_cloudflare_zone_missing', __('Connect the Cloudflare zone and email domain before reading MX records.', 'helpcenter-communication-suite'));
        }
        $query = '/zones/' . rawurlencode($context['zone_id']) . '/dns_records?type=MX&name=' . rawurlencode($context['domain']) . '&per_page=100';
        $records = self::cloudflare_request('GET', $query);
        if (is_wp_error($records)) {
            return new WP_Error('hccs_cloudflare_mx_read_failed', __('Could not read the current MX records. Check that the Cloudflare token has DNS Read permission. Email Routing will not be enabled until this check succeeds.', 'helpcenter-communication-suite'));
        }
        $output = array();
        foreach ($records as $record) {
            if (!is_array($record) || strtolower((string) ($record['name'] ?? '')) !== strtolower($context['domain'])) continue;
            $output[] = array(
                'name' => (string) ($record['name'] ?? ''),
                'target' => rtrim(strtolower((string) ($record['content'] ?? '')), '.'),
                'priority' => (int) ($record['priority'] ?? 0),
            );
        }
        return $output;
    }

    public static function setup_cloudflare_email_routing(bool $confirm_dns_change = false) {
        if (!$confirm_dns_change) return new WP_Error('hccs_cloudflare_dns_confirmation', __('Confirm the DNS change checkbox before enabling Cloudflare Email Routing.', 'helpcenter-communication-suite'));
        $connected = self::connect_cloudflare();
        if (is_wp_error($connected)) return $connected;
        $context = self::cloudflare_context();
        global $wpdb;
        $addresses = $wpdb->get_col($wpdb->prepare(
            "SELECT email_address FROM {$wpdb->prefix}hccs_inboxes
             WHERE status='active' AND receiving_enabled=1 AND LOWER(SUBSTRING_INDEX(email_address,'@',-1))=%s
             ORDER BY inbox_id ASC",
            strtolower($context['domain'])
        ));
        $addresses = is_array($addresses) ? array_values(array_unique(array_filter(array_map('sanitize_email', $addresses), 'is_email'))) : array();
        if (!$addresses) return new WP_Error('hccs_cloudflare_no_inboxes', __('No active receiving inboxes match the Cloudflare email domain. Add or enable an inbox on this domain first.', 'helpcenter-communication-suite'));

        // Cloudflare Email Routing onboarding fails if non-Cloudflare MX records
        // already exist. Do not upload a Worker or attempt an MX migration over
        // a live Google Workspace, Microsoft 365 or other provider configuration.
        $mx = self::cloudflare_mx_records();
        if (is_wp_error($mx)) return $mx;
        $external_mx = array_values(array_filter($mx, static function ($record) {
            $target = rtrim(strtolower((string) ($record['target'] ?? '')), '.');
            return $target !== '' && substr($target, -strlen('.mx.cloudflare.net')) !== '.mx.cloudflare.net';
        }));
        if ($external_mx) {
            return new WP_Error(
                'hccs_cloudflare_external_mx_present',
                __('Existing non-Cloudflare MX records are present for this domain. Cloudflare Email Routing cannot be onboarded until the existing inbound mail provider has been migrated. No Worker was deployed and no DNS or routing records were changed. Use a dedicated receiving subdomain or complete a planned mail migration first.', 'helpcenter-communication-suite'),
                array('records' => $external_mx)
            );
        }

        // Read zone-level Email Routing state first. Re-running setup on a zone
        // already enabled must not repeat the DNS onboarding operation.
        $routing_state = self::cloudflare_request('GET', '/zones/' . rawurlencode($context['zone_id']) . '/email/routing');
        if (is_wp_error($routing_state)) {
            return new WP_Error('hccs_cloudflare_routing_status_unavailable', __('Could not read the current Cloudflare Email Routing state. The setup wizard will not attempt to enable or alter DNS until this status check succeeds.', 'helpcenter-communication-suite'));
        }
        $routing_enabled = !empty($routing_state['enabled']);
        if ($routing_enabled && strtolower((string) ($routing_state['status'] ?? '')) !== 'ready') {
            return new WP_Error('hccs_cloudflare_routing_misconfigured', __('Cloudflare Email Routing is enabled but its zone status is not ready. Resolve the Cloudflare DNS/routing warning before creating or changing recipient rules.', 'helpcenter-communication-suite'));
        }

        $deployment = self::deploy_cloudflare_worker();
        if (is_wp_error($deployment)) return $deployment;
        if (!$routing_enabled) {
            $dns = self::cloudflare_request('POST', '/zones/' . rawurlencode($context['zone_id']) . '/email/routing/dns', array('name' => $context['domain']));
            if (is_wp_error($dns)) return $dns;
            if (empty($dns['enabled']) || strtolower((string) ($dns['status'] ?? '')) !== 'ready') {
                return new WP_Error('hccs_cloudflare_email_routing_not_enabled', __('Cloudflare did not confirm Email Routing as enabled and ready. No recipient rules were created.', 'helpcenter-communication-suite'));
            }
        }

        $existing = self::cloudflare_request('GET', '/zones/' . rawurlencode($context['zone_id']) . '/email/routing/rules?per_page=100');
        if (is_wp_error($existing)) return $existing;
        $rules = array();
        foreach ($existing as $rule) if (is_array($rule)) $rules[strtolower((string) ($rule['matchers'][0]['value'] ?? ''))] = $rule;
        $created = array();
        $already = array();
        $conflicts = array();
        foreach ($addresses as $address) {
            $key = strtolower($address);
            if (isset($rules[$key])) {
                $rule = $rules[$key];
                $actions = is_array($rule['actions'] ?? null) ? $rule['actions'] : array();
                $routes_here = false;
                foreach ($actions as $action) {
                    if (($action['type'] ?? '') === 'worker' && in_array($context['worker_name'], (array) ($action['value'] ?? array()), true)) $routes_here = true;
                }
                if ($routes_here) $already[] = $address;
                else $conflicts[] = $address;
                continue;
            }
            $rule = self::cloudflare_request('POST', '/zones/' . rawurlencode($context['zone_id']) . '/email/routing/rules', array(
                'actions' => array(array('type' => 'worker', 'value' => array($context['worker_name']))),
                'matchers' => array(array('type' => 'literal', 'field' => 'to', 'value' => $address)),
                'enabled' => true,
                'name' => 'HelpCenter Communication Suite — ' . $address,
                'source' => 'api',
            ));
            if (is_wp_error($rule)) {
                $conflicts[] = $address . ' (' . $rule->get_error_message() . ')';
            } else {
                $created[] = $address;
            }
        }
        $settings = self::raw_settings();
        $settings['cloudflare_routes'] = array_values(array_unique(array_merge((array) $settings['cloudflare_routes'], $created, $already)));
        $settings['cloudflare_last_setup_at'] = current_time('mysql', true);
        self::save_raw($settings);
        HCCS_Inboxes::audit('integration.cloudflare_email_routing_configured', 'integration', 0, array(
            'domain' => $context['domain'],
            'created_count' => count($created),
            'existing_count' => count($already),
            'conflict_count' => count($conflicts),
            'external_mx_count_before_enable' => count($external_mx),
        ));
        return array(
            'ok' => true,
            'created' => $created,
            'already_configured' => $already,
            'conflicts' => $conflicts,
            'previous_mx_records' => $mx,
            'external_mx_records_before_enable' => $external_mx,
            'domain' => $context['domain'],
            'worker_url' => $deployment['worker_url'],
        );
    }
}

<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Private, assignment-authorized attachment downloads.
 * Files remain encrypted at rest and are never served from the uploads URL.
 */
final class HCCS_Attachments {
    public static function register_routes(): void {
        register_rest_route('hccs/v1', '/agent/attachments/(?P<attachment_id>\d+)', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'download'),
            'permission_callback' => array(__CLASS__, 'can_download'),
            'args' => array(
                'attachment_id' => array('required' => true, 'type' => 'integer', 'minimum' => 1),
            ),
        ));
    }

    public static function can_download(WP_REST_Request $request): bool {
        $user_id = get_current_user_id();
        if (!$user_id || !HCCS_Authorization::can_access_agent_workspace()) return false;
        $attachment = self::get_record(absint($request['attachment_id']));
        if (!$attachment) return false;
        return !is_wp_error(HCCS_Threads::get_for_agent((int) $attachment['thread_id'], $user_id));
    }

    public static function download(WP_REST_Request $request) {
        $attachment = self::get_record(absint($request['attachment_id']));
        if (!$attachment) {
            return new WP_Error('hccs_attachment_missing', __('The requested attachment was not found.', 'helpcenter-communication-suite'), array('status' => 404));
        }
        if ($attachment['scan_status'] !== 'clean') {
            return new WP_Error(
                'hccs_attachment_not_cleared',
                $attachment['scan_status'] === 'quarantined'
                    ? __('This attachment has been quarantined and cannot be downloaded.', 'helpcenter-communication-suite')
                    : __('This attachment is awaiting security scanning and cannot be downloaded yet.', 'helpcenter-communication-suite'),
                array('status' => 423)
            );
        }

        $key = (string) $attachment['object_key'];
        if (!preg_match('/^local:enc1:([a-zA-Z0-9]{32})\.enc$/', $key, $match)) {
            return new WP_Error('hccs_attachment_key', __('The attachment storage reference is invalid.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) return new WP_Error('hccs_attachment_storage', __('Private attachment storage is unavailable.', 'helpcenter-communication-suite'), array('status' => 500));
        $base = realpath(trailingslashit($upload['basedir']) . 'hccs-private');
        $path = $base ? realpath($base . DIRECTORY_SEPARATOR . $match[1] . '.enc') : false;
        if (!$base || !$path || strpos($path, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($path) || !is_readable($path)) {
            return new WP_Error('hccs_attachment_file_missing', __('The private attachment file is unavailable.', 'helpcenter-communication-suite'), array('status' => 404));
        }

        $encrypted = file_get_contents($path);
        if (!is_string($encrypted) || strlen($encrypted) < 33 || substr($encrypted, 0, 5) !== 'HCCS1' || !function_exists('openssl_decrypt')) {
            return new WP_Error('hccs_attachment_decrypt', __('The attachment could not be decrypted.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        $nonce = substr($encrypted, 5, 12);
        $tag = substr($encrypted, 17, 16);
        $ciphertext = substr($encrypted, 33);
        $key_material = hash('sha256', wp_salt('auth') . (defined('HCCS_ATTACHMENT_ENCRYPTION_KEY') ? HCCS_ATTACHMENT_ENCRYPTION_KEY : ''), true);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key_material, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plain === false) {
            return new WP_Error('hccs_attachment_decrypt', __('The attachment failed its integrity check.', 'helpcenter-communication-suite'), array('status' => 500));
        }

        $filename = sanitize_file_name((string) $attachment['file_name']);
        if ($filename === '') $filename = 'attachment.bin';
        $mime = sanitize_mime_type((string) $attachment['mime_type']);
        if (!$mime || $mime === 'text/html' || $mime === 'image/svg+xml' || $mime === 'application/xhtml+xml') $mime = 'application/octet-stream';

        nocache_headers();
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . strlen($plain));
        header('Content-Disposition: attachment; filename="' . str_replace(array('"', "\\", "\r", "\n"), '', $filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox');
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        echo $plain;
        exit;
    }

    /**
     * Returns decrypted bytes only to trusted server-side scanner integrations.
     * Do not expose this method through a public REST or frontend endpoint.
     */
    public static function read_for_scanner(int $attachment_id) {
        $attachment = self::get_record($attachment_id);
        if (!$attachment) return new WP_Error('hccs_attachment_missing', __('Attachment not found.', 'helpcenter-communication-suite'));
        $key = (string) $attachment['object_key'];
        if (!preg_match('/^local:enc1:([a-zA-Z0-9]{32})\\.enc$/', $key, $match)) return new WP_Error('hccs_attachment_key', __('Invalid attachment storage reference.', 'helpcenter-communication-suite'));
        $upload = wp_upload_dir();
        $base = empty($upload['error']) ? realpath(trailingslashit($upload['basedir']) . 'hccs-private') : false;
        $path = $base ? realpath($base . DIRECTORY_SEPARATOR . $match[1] . '.enc') : false;
        if (!$base || !$path || strpos($path, $base . DIRECTORY_SEPARATOR) !== 0 || !is_readable($path)) return new WP_Error('hccs_attachment_file_missing', __('Private attachment file unavailable.', 'helpcenter-communication-suite'));
        $encrypted = file_get_contents($path);
        if (!is_string($encrypted) || strlen($encrypted) < 33 || substr($encrypted, 0, 5) !== 'HCCS1' || !function_exists('openssl_decrypt')) return new WP_Error('hccs_attachment_decrypt', __('Attachment decryption unavailable.', 'helpcenter-communication-suite'));
        $key_material = hash('sha256', wp_salt('auth') . (defined('HCCS_ATTACHMENT_ENCRYPTION_KEY') ? HCCS_ATTACHMENT_ENCRYPTION_KEY : ''), true);
        $plain = openssl_decrypt(substr($encrypted, 33), 'aes-256-gcm', $key_material, OPENSSL_RAW_DATA, substr($encrypted, 5, 12), substr($encrypted, 17, 16));
        if ($plain === false) return new WP_Error('hccs_attachment_decrypt', __('Attachment integrity check failed.', 'helpcenter-communication-suite'));
        return array('data' => $plain, 'file_name' => $attachment['file_name'], 'mime_type' => $attachment['mime_type']);
    }

    /**
     * Scanner integrations may call this method after inspecting the encrypted
     * object through a trusted server-side integration. Unknown states fail closed.
     */
    public static function set_scan_status(int $attachment_id, string $status): bool {
        if (!in_array($status, array('pending', 'clean', 'quarantined'), true)) return false;
        global $wpdb;
        return $wpdb->update(
            $wpdb->prefix . 'hccs_attachments',
            array('scan_status' => $status),
            array('attachment_id' => $attachment_id),
            array('%s'),
            array('%d')
        ) !== false;
    }

    private static function get_record(int $attachment_id): ?array {
        if ($attachment_id < 1) return null;
        global $wpdb;
        $sql = $wpdb->prepare(
            "SELECT a.attachment_id, a.object_key, a.file_name, a.mime_type, a.file_size, a.scan_status, m.thread_id
             FROM {$wpdb->prefix}hccs_attachments a
             INNER JOIN {$wpdb->prefix}hccs_messages m ON m.message_id=a.message_id
             WHERE a.attachment_id=%d LIMIT 1",
            $attachment_id
        );
        $record = $wpdb->get_row($sql, ARRAY_A);
        return $record ?: null;
    }
}

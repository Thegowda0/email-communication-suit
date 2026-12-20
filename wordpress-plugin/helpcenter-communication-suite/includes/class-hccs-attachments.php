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
                'view' => array('required' => false, 'type' => 'string', 'enum' => array('download', 'preview'), 'default' => 'download'),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/attachments/(?P<attachment_id>\d+)', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'download'),
            'permission_callback' => array(__CLASS__, 'can_download_admin'),
            'args' => array('attachment_id' => array('required' => true, 'type' => 'integer', 'minimum' => 1)),
        ));
        register_rest_route('hccs/v1', '/agent/internal-attachments/(?P<attachment_id>\d+)', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'download_internal'),
            'permission_callback' => array(__CLASS__, 'can_download_internal'),
            'args' => array('attachment_id' => array('required'=>true,'type'=>'integer','minimum'=>1)),
        ));
    }

    public static function can_download_admin(WP_REST_Request $request): bool {
        if (!HCCS_Authorization::can_manage_suite()) return false;
        return (bool) self::get_record(absint($request['attachment_id']));
    }

    public static function can_download(WP_REST_Request $request): bool {
        $user_id = get_current_user_id();
        if (!$user_id || !HCCS_Authorization::can_access_agent_workspace()) return false;
        $attachment = self::get_record(absint($request['attachment_id']));
        if (!$attachment) return false;
        return !is_wp_error(HCCS_Threads::get_for_agent((int) $attachment['thread_id'], $user_id));
    }

    /**
     * Only raster images and PDFs are safe for inline preview.
     * Office documents and active or ambiguous content remain download-only.
     */
    public static function can_preview_mime(string $mime): bool {
        return in_array(strtolower(trim($mime)), array(
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'application/pdf',
        ), true);
    }

    public static function preview_payload_matches(string $mime, string $bytes): bool {
        $mime = strtolower(trim($mime));
        switch ($mime) {
            case 'image/jpeg':
                return strlen($bytes) >= 3 && substr($bytes, 0, 3) === "\\xFF\\xD8\\xFF";
            case 'image/png':
                return strlen($bytes) >= 8 && substr($bytes, 0, 8) === "\\x89PNG\\r\\n\\x1a\\n";
            case 'image/gif':
                return in_array(substr($bytes, 0, 6), array('GIF87a', 'GIF89a'), true);
            case 'image/webp':
                return strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP';
            case 'application/pdf':
                return strpos(substr($bytes, 0, 1024), '%PDF-') !== false;
            default:
                return false;
        }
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

        $view = sanitize_key((string) $request->get_param('view'));
        $preview = $view === 'preview';
        if ($preview && !self::can_preview_mime((string) $attachment['mime_type'])) {
            return new WP_Error(
                'hccs_attachment_preview_type',
                __('Inline preview is available only for scanned-clean images and PDF documents. Download this file instead.', 'helpcenter-communication-suite'),
                array('status' => 415)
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
        $key_material = hash('sha256', HCCS_ATTACHMENT_ENCRYPTION_KEY, true);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key_material, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plain === false) {
            return new WP_Error('hccs_attachment_decrypt', __('The attachment failed its integrity check.', 'helpcenter-communication-suite'), array('status' => 500));
        }
        if ($preview && !self::preview_payload_matches((string) $attachment['mime_type'], $plain)) {
            return new WP_Error('hccs_attachment_preview_content', __('This file does not match its declared preview type, so inline preview was blocked.', 'helpcenter-communication-suite'), array('status' => 415));
        }

        $filename = sanitize_file_name((string) $attachment['file_name']);
        if ($filename === '') $filename = 'attachment.bin';
        $mime = sanitize_mime_type((string) $attachment['mime_type']);
        if (!$mime || $mime === 'text/html' || $mime === 'image/svg+xml' || $mime === 'application/xhtml+xml') $mime = 'application/octet-stream';

        nocache_headers();
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . strlen($plain));
        header('Content-Disposition: ' . ($preview ? 'inline' : 'attachment') . '; filename="' . str_replace(array('"', "\\", "\r", "\n"), '', $filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        HCCS_Inboxes::audit($preview ? 'attachment.previewed' : 'attachment.downloaded', 'attachment', (int)$attachment['attachment_id'], array(
            'file_name' => $filename,
            'file_size' => strlen($plain),
            'thread_id' => (int)$attachment['thread_id'],
        ));
        echo $plain;
        exit;
    }

    /**
     * Returns decrypted bytes only to trusted server-side scanner integrations.
     * Do not expose this method through a public REST or frontend endpoint.
     */
    /**
     * Store one customer-facing outbound reply attachment encrypted at rest.
     * The caller holds the thread transaction/assignment lock and has inserted
     * the outbound message row. Delivery remains blocked until scan_status=clean.
     */
    public static function store_outbound_upload(int $message_id, int $thread_id, int $user_id, array $file, bool $is_supervisor = false) {
        if ($message_id < 1 || $thread_id < 1 || $user_id < 1) return new WP_Error('hccs_outbound_attachment_context', __('Invalid outbound attachment context.', 'helpcenter-communication-suite'));
        if (!isset($file['error'],$file['tmp_name'],$file['name'],$file['size']) || (int)$file['error'] !== UPLOAD_ERR_OK) return new WP_Error('hccs_outbound_attachment_upload', __('The attachment upload did not complete successfully.', 'helpcenter-communication-suite'));
        $size = (int)$file['size'];
        if ($size < 1 || $size > 10 * MB_IN_BYTES) return new WP_Error('hccs_outbound_attachment_size', __('Customer reply attachments must be 10 MB or smaller.', 'helpcenter-communication-suite'));
        if (!defined('HCCS_ATTACHMENT_ENCRYPTION_KEY') || strlen((string)HCCS_ATTACHMENT_ENCRYPTION_KEY) < 32 || !function_exists('openssl_encrypt')) return new WP_Error('hccs_outbound_attachment_crypto', __('Private attachment encryption is not configured.', 'helpcenter-communication-suite'));
        global $wpdb;
        $p = $wpdb->prefix . 'hccs_';
        $context = $wpdb->get_row($wpdb->prepare(
            "SELECT m.message_id FROM {$p}messages m
             INNER JOIN {$p}threads t ON t.thread_id=m.thread_id
             WHERE m.message_id=%d AND m.thread_id=%d AND m.direction='outbound' AND m.visibility='customer' AND (t.assigned_user_id=%d OR %d=1)",
            $message_id,$thread_id,$user_id,$is_supervisor ? 1 : 0
        ));
        if (!$context) return new WP_Error('hccs_outbound_attachment_forbidden', __('You cannot attach files to this customer reply.', 'helpcenter-communication-suite'), array('status'=>403));
        $tmp = (string)$file['tmp_name'];
        if (!is_uploaded_file($tmp) || !is_readable($tmp)) return new WP_Error('hccs_outbound_attachment_upload', __('The uploaded file could not be verified.', 'helpcenter-communication-suite'));
        $allowed = array(
            'pdf'=>array('application/pdf'),
            'jpg'=>array('image/jpeg'),'jpeg'=>array('image/jpeg'),
            'png'=>array('image/png'),'gif'=>array('image/gif'),'webp'=>array('image/webp'),
            'txt'=>array('text/plain'),'csv'=>array('text/csv','text/plain'),
            'doc'=>array('application/msword'),
            'docx'=>array('application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip'),
            'xls'=>array('application/vnd.ms-excel'),
            'xlsx'=>array('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/zip')
        );
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
        $mime = $finfo ? (string)finfo_file($finfo,$tmp) : '';
        if ($finfo) finfo_close($finfo);
        $extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        if (!isset($allowed[$extension]) || !in_array($mime,$allowed[$extension],true)) return new WP_Error('hccs_outbound_attachment_type', __('This file type is not allowed for customer replies.', 'helpcenter-communication-suite'));
        if ($extension === 'csv') $mime = 'text/csv';
        if ($extension === 'docx') $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        if ($extension === 'xlsx') $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $bytes = file_get_contents($tmp);
        if (!is_string($bytes) || strlen($bytes) !== $size) return new WP_Error('hccs_outbound_attachment_read', __('The uploaded file could not be read completely.', 'helpcenter-communication-suite'));
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) return new WP_Error('hccs_outbound_attachment_storage', __('Private attachment storage is unavailable.', 'helpcenter-communication-suite'));
        $base = trailingslashit($upload['basedir']) . 'hccs-private';
        if (!wp_mkdir_p($base)) return new WP_Error('hccs_outbound_attachment_storage', __('Private attachment storage could not be created.', 'helpcenter-communication-suite'));
        if (!file_exists(trailingslashit($base).'index.php')) file_put_contents(trailingslashit($base).'index.php', "<?php\\n// Private encrypted HelpCenter attachment storage.\\n");
        if (!file_exists(trailingslashit($base).'.htaccess')) file_put_contents(trailingslashit($base).'.htaccess', "Deny from all\\nRequire all denied\\n");
        $id = bin2hex(random_bytes(16));
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($bytes,'aes-256-gcm',hash('sha256',HCCS_ATTACHMENT_ENCRYPTION_KEY,true),OPENSSL_RAW_DATA,$nonce,$tag);
        if (!is_string($cipher) || strlen($tag)!==16) return new WP_Error('hccs_outbound_attachment_encrypt', __('The attachment could not be encrypted.', 'helpcenter-communication-suite'));
        $path = trailingslashit($base).$id.'.enc';
        if (file_put_contents($path,'HCCS1'.$nonce.$tag.$cipher,LOCK_EX) === false) return new WP_Error('hccs_outbound_attachment_storage', __('The encrypted attachment could not be saved.', 'helpcenter-communication-suite'));
        @chmod($path,0600);
        $filename = sanitize_file_name((string)$file['name']);
        if ($filename === '') $filename = 'attachment.bin';
        $ok = $wpdb->insert($p.'attachments',array(
            'message_id'=>$message_id,'object_key'=>'local:enc1:'.$id.'.enc',
            'file_name'=>$filename,'mime_type'=>$mime,'file_size'=>$size,
            'scan_status'=>'pending','created_at'=>current_time('mysql',true)
        ),array('%d','%s','%s','%s','%d','%s'));
        if (!$ok) { @unlink($path); return new WP_Error('hccs_outbound_attachment_save', __('Attachment metadata could not be saved.', 'helpcenter-communication-suite')); }
        $attachment_id = (int)$wpdb->insert_id;
        do_action('hccs_attachment_received',$attachment_id,$thread_id,$message_id);
        return array('attachment_id'=>$attachment_id,'file_name'=>$filename,'mime_type'=>$mime,'file_size'=>$size,'scan_status'=>'pending');
    }

    public static function delete_outbound_uploads_for_message(int $message_id): void {
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_attachments';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT attachment_id,object_key FROM {$table} WHERE message_id=%d", $message_id), ARRAY_A);
        foreach ($rows as $row) {
            if (preg_match('/^local:enc1:([a-zA-Z0-9]{32})\\.enc$/', (string)$row['object_key'], $match)) {
                $upload = wp_upload_dir();
                $base = empty($upload['error']) ? realpath(trailingslashit($upload['basedir']).'hccs-private') : false;
                $path = $base ? realpath($base.DIRECTORY_SEPARATOR.$match[1].'.enc') : false;
                if ($base && $path && strpos($path,$base.DIRECTORY_SEPARATOR)===0) @unlink($path);
            }
        }
        $wpdb->delete($table,array('message_id'=>$message_id),array('%d'));
    }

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
        $key_material = hash('sha256', HCCS_ATTACHMENT_ENCRYPTION_KEY, true);
        $plain = openssl_decrypt(substr($encrypted, 33), 'aes-256-gcm', $key_material, OPENSSL_RAW_DATA, substr($encrypted, 5, 12), substr($encrypted, 17, 16));
        if ($plain === false) return new WP_Error('hccs_attachment_decrypt', __('Attachment integrity check failed.', 'helpcenter-communication-suite'));
        return array('data' => $plain, 'file_name' => $attachment['file_name'], 'mime_type' => $attachment['mime_type']);
    }

    /**
     * Scanner integrations may call this method after inspecting the encrypted
     * object through a trusted server-side integration. Unknown states fail closed.
     */
    /**
     * Atomically claim a pending attachment for one scanner worker. A worker
     * that dies leaves a lease which another worker may reclaim after 10 min.
     */
    public static function claim_for_scan(int $attachment_id, string $kind): bool {
        if ($attachment_id < 1 || !in_array($kind, array('customer', 'internal'), true)) return false;
        global $wpdb;
        $table = $kind === 'customer' ? $wpdb->prefix . 'hccs_attachments' : $wpdb->prefix . 'hccs_internal_attachments';
        $now = current_time('mysql', true);
        $stale = gmdate('Y-m-d H:i:s', time() - 600);
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET scan_status='scanning', scan_started_at=%s, scan_attempts=scan_attempts+1, scan_last_error=''
             WHERE attachment_id=%d
               AND (scan_status='pending' OR (scan_status='scanning' AND scan_started_at IS NOT NULL AND scan_started_at < %s))",
            $now, $attachment_id, $stale
        ));
        return $result === 1;
    }

    /**
     * Finish a claimed scan. Pending is retained for recoverable scanner errors;
     * only clean can pass the download/outbound safety gate.
     */
    public static function finish_scan(int $attachment_id, string $kind, string $status, string $error = ''): bool {
        if ($attachment_id < 1 || !in_array($kind, array('customer', 'internal'), true)
            || !in_array($status, array('pending', 'clean', 'quarantined'), true)) return false;
        global $wpdb;
        $table = $kind === 'customer' ? $wpdb->prefix . 'hccs_attachments' : $wpdb->prefix . 'hccs_internal_attachments';
        $updated = $wpdb->update(
            $table,
            array('scan_status' => $status, 'scan_started_at' => null, 'scan_last_error' => sanitize_key($error)),
            array('attachment_id' => $attachment_id, 'scan_status' => 'scanning'),
            array('%s', '%s', '%s'),
            array('%d', '%s')
        );
        return $updated === 1;
    }

    public static function set_scan_status(int $attachment_id, string $status): bool {
        if (!in_array($status, array('pending', 'clean', 'quarantined'), true)) return false;
        global $wpdb;
        return $wpdb->update(
            $wpdb->prefix . 'hccs_attachments',
            array('scan_status' => $status, 'scan_started_at' => null, 'scan_attempts' => 0, 'scan_last_error' => ''),
            array('attachment_id' => $attachment_id),
            array('%s', '%s', '%d', '%s'),
            array('%d')
        ) !== false;
    }


    public static function can_download_internal(WP_REST_Request $request): bool {
        $user_id = get_current_user_id();
        if (!$user_id || !HCCS_Authorization::can_access_internal_messaging()) return false;
        $attachment = self::get_internal_record(absint($request['attachment_id']));
        if (!$attachment) return false;
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT participant_id FROM {$wpdb->prefix}hccs_internal_participants
             WHERE conversation_id=%d AND user_id=%d AND status='active' LIMIT 1",
            (int)$attachment['conversation_id'], $user_id
        ));
    }

    public static function download_internal(WP_REST_Request $request) {
        $attachment = self::get_internal_record(absint($request['attachment_id']));
        if (!$attachment) return new WP_Error('hccs_internal_attachment_missing', __('The internal attachment was not found.', 'helpcenter-communication-suite'), array('status'=>404));
        if ($attachment['scan_status'] !== 'clean') {
            return new WP_Error('hccs_internal_attachment_not_cleared',
                $attachment['scan_status'] === 'quarantined'
                    ? __('This internal attachment has been quarantined.', 'helpcenter-communication-suite')
                    : __('This internal attachment is awaiting security scanning.', 'helpcenter-communication-suite'),
                array('status'=>423));
        }
        $plain = self::decrypt_private_object((string)$attachment['object_key']);
        if (is_wp_error($plain)) return $plain;
        $filename = sanitize_file_name((string)$attachment['file_name']);
        if ($filename === '') $filename = 'attachment.bin';
        $mime = sanitize_mime_type((string)$attachment['mime_type']);
        if (!$mime || in_array($mime, array('text/html','image/svg+xml','application/xhtml+xml'), true)) $mime = 'application/octet-stream';
        nocache_headers();
        header('Content-Type: '.$mime);
        header('Content-Length: '.strlen($plain));
        header('Content-Disposition: attachment; filename="'.str_replace(array('"',"\\","\r","\n"),'',$filename).'"; filename*=UTF-8\'\''.rawurlencode($filename));
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox');
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        HCCS_Inboxes::audit('internal_attachment.downloaded', 'internal_attachment', (int)$attachment['attachment_id'], array(
            'file_name' => $filename,
            'file_size' => strlen($plain),
            'conversation_id' => (int)$attachment['conversation_id'],
        ));
        echo $plain;
        exit;
    }

    /**
     * Store one encrypted internal-message upload. Caller must already have
     * inserted the message; this method verifies that it belongs to the
     * participant's conversation before writing any bytes.
     */
    public static function store_internal_upload(int $message_id, int $conversation_id, int $user_id, array $file) {
        if ($message_id < 1 || $conversation_id < 1 || $user_id < 1) return new WP_Error('hccs_internal_attachment_context', __('Invalid internal attachment context.', 'helpcenter-communication-suite'));
        if (!isset($file['error'],$file['tmp_name'],$file['name'],$file['size']) || (int)$file['error'] !== UPLOAD_ERR_OK) return new WP_Error('hccs_internal_attachment_upload', __('The attachment upload did not complete successfully.', 'helpcenter-communication-suite'));
        $size = (int)$file['size'];
        if ($size < 1 || $size > 5 * MB_IN_BYTES) return new WP_Error('hccs_internal_attachment_size', __('Internal attachments must be 5 MB or smaller.', 'helpcenter-communication-suite'));
        if (!defined('HCCS_ATTACHMENT_ENCRYPTION_KEY') || strlen((string)HCCS_ATTACHMENT_ENCRYPTION_KEY) < 32 || !function_exists('openssl_encrypt')) return new WP_Error('hccs_internal_attachment_crypto', __('Private attachment encryption is not configured.', 'helpcenter-communication-suite'));
        global $wpdb;
        $p = $wpdb->prefix.'hccs_';
        $allowed = array(
            'pdf'=>array('application/pdf'),
            'jpg'=>array('image/jpeg'),'jpeg'=>array('image/jpeg'),
            'png'=>array('image/png'),'gif'=>array('image/gif'),'webp'=>array('image/webp'),
            'txt'=>array('text/plain'),'csv'=>array('text/csv','text/plain'),
            'doc'=>array('application/msword'),
            'docx'=>array('application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip'),
            'xls'=>array('application/vnd.ms-excel'),
            'xlsx'=>array('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/zip')
        );
        $context = $wpdb->get_row($wpdb->prepare(
            "SELECT m.message_id FROM {$p}internal_messages m
             INNER JOIN {$p}internal_participants part ON part.conversation_id=m.conversation_id AND part.user_id=%d AND part.status='active'
             WHERE m.message_id=%d AND m.conversation_id=%d LIMIT 1",
            $user_id,$message_id,$conversation_id
        ));
        if (!$context) return new WP_Error('hccs_internal_attachment_forbidden', __('You cannot attach files to this internal conversation.', 'helpcenter-communication-suite'), array('status'=>403));
        $tmp = (string)$file['tmp_name'];
        if (!is_uploaded_file($tmp) || !is_readable($tmp)) return new WP_Error('hccs_internal_attachment_upload', __('The uploaded file could not be verified.', 'helpcenter-communication-suite'));
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
        $mime = $finfo ? (string)finfo_file($finfo,$tmp) : '';
        if ($finfo) finfo_close($finfo);
        $extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        if (!isset($allowed[$extension]) || !in_array($mime,$allowed[$extension],true)) return new WP_Error('hccs_internal_attachment_type', __('This file type is not allowed for internal messages.', 'helpcenter-communication-suite'));
        if ($extension === 'csv') $mime = 'text/csv';
        if ($extension === 'docx') $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        if ($extension === 'xlsx') $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $bytes = file_get_contents($tmp);
        if (!is_string($bytes) || strlen($bytes) !== $size) return new WP_Error('hccs_internal_attachment_read', __('The uploaded file could not be read completely.', 'helpcenter-communication-suite'));
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) return new WP_Error('hccs_internal_attachment_storage', __('Private attachment storage is unavailable.', 'helpcenter-communication-suite'));
        $base = trailingslashit($upload['basedir']).'hccs-private';
        if (!wp_mkdir_p($base)) return new WP_Error('hccs_internal_attachment_storage', __('Private attachment storage could not be created.', 'helpcenter-communication-suite'));
        if (!file_exists(trailingslashit($base).'index.php')) file_put_contents(trailingslashit($base).'index.php', "<?php\n// Private encrypted HelpCenter attachment storage.\n");
        if (!file_exists(trailingslashit($base).'.htaccess')) file_put_contents(trailingslashit($base).'.htaccess', "Deny from all\nRequire all denied\n");
        $id = bin2hex(random_bytes(16));
        $nonce = random_bytes(12);
        $key = hash('sha256',HCCS_ATTACHMENT_ENCRYPTION_KEY,true);
        $tag = '';
        $cipher = openssl_encrypt($bytes,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag);
        if (!is_string($cipher) || strlen($tag)!==16) return new WP_Error('hccs_internal_attachment_encrypt', __('The attachment could not be encrypted.', 'helpcenter-communication-suite'));
        $path = trailingslashit($base).$id.'.enc';
        $written = file_put_contents($path,'HCCS1'.$nonce.$tag.$cipher,LOCK_EX);
        if ($written === false) return new WP_Error('hccs_internal_attachment_storage', __('The encrypted attachment could not be saved.', 'helpcenter-communication-suite'));
        @chmod($path,0600);
        $filename = sanitize_file_name((string)$file['name']);
        if ($filename === '') $filename = 'attachment.bin';
        $ok = $wpdb->insert($p.'internal_attachments',array(
            'message_id'=>$message_id,'conversation_id'=>$conversation_id,'object_key'=>'local:enc1:'.$id.'.enc',
            'file_name'=>$filename,'mime_type'=>$mime,'file_size'=>$size,'scan_status'=>'pending','created_at'=>current_time('mysql',true)
        ),array('%d','%d','%s','%s','%s','%d','%s'));
        if (!$ok) { @unlink($path); return new WP_Error('hccs_internal_attachment_save', __('Attachment metadata could not be saved.', 'helpcenter-communication-suite')); }
        $attachment_id=(int)$wpdb->insert_id;
        do_action('hccs_internal_attachment_received',$attachment_id,$conversation_id,$message_id);
        return array('attachment_id'=>$attachment_id,'file_name'=>$filename,'mime_type'=>$mime,'file_size'=>$size,'scan_status'=>'pending');
    }

    public static function read_internal_for_scanner(int $attachment_id) {
        $attachment=self::get_internal_record($attachment_id);
        if (!$attachment) return new WP_Error('hccs_internal_attachment_missing', __('Internal attachment not found.', 'helpcenter-communication-suite'));
        $plain=self::decrypt_private_object((string)$attachment['object_key']);
        if (is_wp_error($plain)) return $plain;
        return array('data'=>$plain,'file_name'=>$attachment['file_name'],'mime_type'=>$attachment['mime_type']);
    }

    public static function set_internal_scan_status(int $attachment_id,string $status): bool {
        if (!in_array($status,array('pending','clean','quarantined'),true)) return false;
        global $wpdb;
        return $wpdb->update(
            $wpdb->prefix.'hccs_internal_attachments',
            array('scan_status'=>$status,'scan_started_at'=>null,'scan_attempts'=>0,'scan_last_error'=>''),
            array('attachment_id'=>$attachment_id),
            array('%s','%s','%d','%s'),
            array('%d')
        ) !== false;
    }

    private static function get_internal_record(int $attachment_id): ?array {
        if ($attachment_id < 1) return null;
        global $wpdb;
        $row=$wpdb->get_row($wpdb->prepare(
            "SELECT attachment_id,conversation_id,object_key,file_name,mime_type,file_size,scan_status
             FROM {$wpdb->prefix}hccs_internal_attachments WHERE attachment_id=%d LIMIT 1",
            $attachment_id
        ),ARRAY_A);
        return $row ?: null;
    }

    private static function decrypt_private_object(string $object_key) {
        if (!preg_match('/^local:enc1:([a-zA-Z0-9]{32})\.enc$/',$object_key,$match)) return new WP_Error('hccs_attachment_key', __('The attachment storage reference is invalid.', 'helpcenter-communication-suite'),array('status'=>500));
        if (!defined('HCCS_ATTACHMENT_ENCRYPTION_KEY') || strlen((string)HCCS_ATTACHMENT_ENCRYPTION_KEY)<32 || !function_exists('openssl_decrypt')) return new WP_Error('hccs_attachment_crypto', __('Private attachment decryption is not configured.', 'helpcenter-communication-suite'),array('status'=>500));
        $upload=wp_upload_dir();
        $base=empty($upload['error'])?realpath(trailingslashit($upload['basedir']).'hccs-private'):false;
        $path=$base?realpath($base.DIRECTORY_SEPARATOR.$match[1].'.enc'):false;
        if (!$base || !$path || strpos($path,$base.DIRECTORY_SEPARATOR)!==0 || !is_readable($path)) return new WP_Error('hccs_attachment_file_missing', __('The private attachment file is unavailable.', 'helpcenter-communication-suite'),array('status'=>404));
        $encrypted=file_get_contents($path);
        if (!is_string($encrypted)||strlen($encrypted)<33||substr($encrypted,0,5)!=='HCCS1') return new WP_Error('hccs_attachment_decrypt', __('The attachment could not be decrypted.', 'helpcenter-communication-suite'),array('status'=>500));
        $plain=openssl_decrypt(substr($encrypted,33),'aes-256-gcm',hash('sha256',HCCS_ATTACHMENT_ENCRYPTION_KEY,true),OPENSSL_RAW_DATA,substr($encrypted,5,12),substr($encrypted,17,16));
        return $plain===false?new WP_Error('hccs_attachment_decrypt', __('The attachment failed its integrity check.', 'helpcenter-communication-suite'),array('status'=>500)):$plain;
    }


    /**
     * Permanently remove a quarantined attachment and its encrypted object.
     * Clean and pending files are deliberately ineligible for this operation.
     */

    public static function delete_quarantined(int $attachment_id, string $kind) {
        if ($attachment_id < 1 || !in_array($kind, array('customer', 'internal'), true)) {
            return new WP_Error('hccs_attachment_delete_invalid', __('Invalid attachment reference.', 'helpcenter-communication-suite'));
        }
        global $wpdb;
        $table = $kind === 'customer' ? $wpdb->prefix . 'hccs_attachments' : $wpdb->prefix . 'hccs_internal_attachments';
        $wpdb->query('START TRANSACTION');
        $record = $wpdb->get_row($wpdb->prepare(
            "SELECT attachment_id,object_key,file_name,file_size,scan_status FROM {$table} WHERE attachment_id=%d FOR UPDATE",
            $attachment_id
        ), ARRAY_A);
        if (!$record || $record['scan_status'] !== 'quarantined') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_attachment_delete_state', __('Only existing quarantined attachments can be permanently deleted.', 'helpcenter-communication-suite'));
        }
        if (!preg_match('/^local:enc1:([a-zA-Z0-9]{32})\\.enc$/', (string)$record['object_key'], $match)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_attachment_delete_key', __('The private attachment reference is invalid; nothing was deleted.', 'helpcenter-communication-suite'));
        }
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_attachment_delete_storage', __('Private attachment storage is unavailable.', 'helpcenter-communication-suite'));
        }
        $base = realpath(trailingslashit($upload['basedir']) . 'hccs-private');
        if (!$base) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_attachment_delete_storage', __('Private attachment storage is unavailable.', 'helpcenter-communication-suite'));
        }
        $path = realpath($base . DIRECTORY_SEPARATOR . $match[1] . '.enc');
        if ($path && (strpos($path, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($path))) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_attachment_delete_path', __('The private attachment path is invalid; nothing was deleted.', 'helpcenter-communication-suite'));
        }
        if ($path && (!is_writable($path) || !@unlink($path))) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_attachment_delete_file', __('The encrypted file could not be removed; its record was retained.', 'helpcenter-communication-suite'));
        }
        $deleted = $wpdb->delete($table, array('attachment_id' => $attachment_id, 'scan_status' => 'quarantined'), array('%d', '%s'));
        if ($deleted !== 1) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('hccs_attachment_delete_record', __('The attachment record could not be removed. Check storage for an orphaned encrypted file.', 'helpcenter-communication-suite'));
        }
        HCCS_Inboxes::audit(
            $kind === 'customer' ? 'attachment.quarantine_deleted' : 'internal_attachment.quarantine_deleted',
            $kind === 'customer' ? 'attachment' : 'internal_attachment',
            $attachment_id,
            array('file_name' => sanitize_file_name((string)$record['file_name']), 'file_size' => (int)$record['file_size'])
        );
        $wpdb->query('COMMIT');
        return true;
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

<?php
if (!defined('ABSPATH')) { exit; }

final class HCCS_Sender_Verification {
    private const API_BASE = 'https://api.smtp2go.com/v3/';

    private static function request(string $path, array $body) {
        if (!defined('HCCS_SMTP2GO_API_KEY') || !is_string(HCCS_SMTP2GO_API_KEY) || HCCS_SMTP2GO_API_KEY === '') return new WP_Error('hccs_smtp2go_not_configured', __('Define HCCS_SMTP2GO_API_KEY in wp-config.php.', 'helpcenter-communication-suite'));
        $response=wp_remote_post(self::API_BASE.ltrim($path,'/'),array('timeout'=>25,'headers'=>array('content-type'=>'application/json','accept'=>'application/json','X-Smtp2go-Api-Key'=>HCCS_SMTP2GO_API_KEY),'body'=>wp_json_encode($body)));
        if (is_wp_error($response)) return new WP_Error('hccs_smtp2go_network_error',__('SMTP2GO could not be reached. Retry the request.','helpcenter-communication-suite'));
        $status=(int)wp_remote_retrieve_response_code($response); $payload=json_decode((string)wp_remote_retrieve_body($response),true);
        if ($status<200 || $status>=300 || !is_array($payload) || !empty($payload['error']) || !empty($payload['data']['error'])) {
            $message=is_array($payload)?(string)($payload['data']['error']??$payload['error']??''):'';
            return new WP_Error('hccs_smtp2go_api_error',$message!==''?sanitize_text_field($message):sprintf(__('SMTP2GO request failed (HTTP %d).','helpcenter-communication-suite'),$status),array('status'=>$status));
        }
        return $payload;
    }

    private static function verified_status(array $record): ?bool {
        foreach (array('verified','is_verified') as $key) if (isset($record[$key]) && is_bool($record[$key])) return $record[$key];
        foreach (array('status','verified_status') as $key) if (isset($record[$key]) && is_string($record[$key])) {
            $status=strtolower($record[$key]);
            if (in_array($status,array('verified','active','complete','completed'),true)) return true;
            if (in_array($status,array('pending','unverified','failed','error','awaiting_verification'),true)) return false;
        }
        return null;
    }

    private static function records(array $payload): array {
        $data=isset($payload['data'])&&is_array($payload['data'])?$payload['data']:array();
        foreach (array('domains','sender_domains','single_sender_emails','emails','items') as $key) if (isset($data[$key])&&is_array($data[$key])) return array_values(array_filter($data[$key],'is_array'));
        return array();
    }

    private static function save(string $type,string $value,string $status,$provider_data=null): bool {
        global $wpdb; $table=$wpdb->prefix.'hccs_sender_verifications'; $now=current_time('mysql',true);
        $json=is_array($provider_data)?wp_json_encode($provider_data):null;
        $sql=$wpdb->prepare("INSERT INTO {$table} (sender_type,sender_value,provider_status,provider_data,last_checked_at,created_at,updated_at) VALUES (%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE provider_status=VALUES(provider_status),provider_data=VALUES(provider_data),last_checked_at=VALUES(last_checked_at),updated_at=VALUES(updated_at)",$type,$value,$status,$json,$now,$now,$now);
        return $wpdb->query($sql)!==false;
    }

    private static function domain_value(string $input) {
        $domain=strtolower(rtrim(trim($input),'.'));
        if (strlen($domain)>253 || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,63}$/i',$domain)) return new WP_Error('hccs_invalid_domain',__('Enter a valid sender domain.','helpcenter-communication-suite'));
        return $domain;
    }

    public static function add_domain(string $input) {
        $domain=self::domain_value($input); if (is_wp_error($domain)) return $domain;
        $payload=self::request('domain/add',array('domain'=>$domain,'auto_verify'=>false,'requisition_ssl'=>false)); if (is_wp_error($payload)) return $payload;
        if (!self::save('domain',$domain,'pending_dns',$payload['data']??array())) return new WP_Error('hccs_sender_state_save_failed',__('SMTP2GO accepted the request, but WordPress could not save its status.','helpcenter-communication-suite'));
        return array('sender_type'=>'domain','sender_value'=>$domain,'status'=>'pending_dns','provider'=>$payload['data']??array());
    }

    public static function refresh_domain(string $input) {
        $domain=self::domain_value($input); if (is_wp_error($domain)) return $domain;
        $payload=self::request('domain/view',array('domain'=>$domain)); if (is_wp_error($payload)) return $payload;
        $record=null; foreach (self::records($payload) as $item) if (strtolower((string)($item['domain']??''))===$domain) {$record=$item;break;}
        $verified=is_array($record)?self::verified_status($record):null; $status=$verified===true?'verified':($verified===false?'pending_dns':'unknown');
        if (!self::save('domain',$domain,$status,$record)) return new WP_Error('hccs_sender_state_save_failed',__('Could not save sender domain status.','helpcenter-communication-suite'));
        return array('sender_type'=>'domain','sender_value'=>$domain,'status'=>$status,'verified'=>$verified,'provider'=>$record);
    }

    public static function request_email(string $input) {
        $email=strtolower(trim($input)); if (!is_email($email)||strlen($email)>254) return new WP_Error('hccs_invalid_sender_email',__('Enter a valid sender email address.','helpcenter-communication-suite'));
        $payload=self::request('single_sender_emails/add',array('email_address'=>$email)); if (is_wp_error($payload)) return $payload;
        if (!self::save('email',$email,'pending_verification',$payload['data']??array())) return new WP_Error('hccs_sender_state_save_failed',__('SMTP2GO accepted the request, but WordPress could not save its status.','helpcenter-communication-suite'));
        return array('sender_type'=>'email','sender_value'=>$email,'status'=>'pending_verification','provider'=>$payload['data']??array());
    }

    public static function refresh_email(string $input) {
        $email=strtolower(trim($input)); if (!is_email($email)||strlen($email)>254) return new WP_Error('hccs_invalid_sender_email',__('Enter a valid sender email address.','helpcenter-communication-suite'));
        $payload=self::request('single_sender_emails/view',array('email_address'=>$email)); if (is_wp_error($payload)) return $payload;
        $record=null; foreach (self::records($payload) as $item) if (strtolower((string)($item['email_address']??''))===$email) {$record=$item;break;}
        $verified=is_array($record)?self::verified_status($record):null; $status=$verified===true?'verified':($verified===false?'pending_verification':'unknown');
        if (!self::save('email',$email,$status,$record)) return new WP_Error('hccs_sender_state_save_failed',__('Could not save sender email status.','helpcenter-communication-suite'));
        return array('sender_type'=>'email','sender_value'=>$email,'status'=>$status,'verified'=>$verified,'provider'=>$record);
    }

    /**
     * Fail closed unless SMTP2GO has confirmed this exact sender or its domain.
     * The lookup is deliberately local: delivery workers never make provider
     * API calls while claiming/sending queued messages.
     */
    public static function is_verified_sender(string $email): bool {
        global $wpdb;
        $email = strtolower(trim($email));
        if (!is_email($email) || strlen($email) > 254) return false;
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
        if ($domain === '') return false;
        $table = $wpdb->prefix . 'hccs_sender_verifications';
        $verified = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE provider_status='verified' AND (
                (sender_type='email' AND sender_value=%s) OR
                (sender_type='domain' AND sender_value=%s)
             )",
            $email, $domain
        ));
        return $verified > 0;
    }

    public static function all(): array {
        global $wpdb; $table=$wpdb->prefix.'hccs_sender_verifications';
        return $wpdb->get_results("SELECT sender_type,sender_value,provider_status,last_checked_at FROM {$table} ORDER BY sender_type,sender_value",ARRAY_A)?:array();
    }
}

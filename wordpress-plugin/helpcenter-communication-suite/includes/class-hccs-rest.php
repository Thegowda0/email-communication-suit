<?php
if (!defined('ABSPATH')) { exit; }

final class HCCS_REST {
    public static function init(): void { add_action('rest_api_init', array(__CLASS__, 'register_routes')); }

    public static function register_routes(): void {
        register_rest_route('hccs/v1', '/health', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'health'),
            'permission_callback' => '__return_true',
        ));
        register_rest_route('hccs/v1', '/admin/inboxes', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'list_inboxes'),
                'permission_callback' => static function (): bool { return current_user_can('hccs_manage_inboxes'); },
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'create_inbox'),
                'permission_callback' => static function (): bool { return current_user_can('hccs_manage_inboxes'); },
                'args' => array(
                    'email_address' => array('required' => true, 'type' => 'string', 'format' => 'email'),
                    'display_name' => array('type' => 'string', 'default' => ''),
                    'receiving_enabled' => array('type' => 'boolean', 'default' => true),
                    'sending_enabled' => array('type' => 'boolean', 'default' => true),
                    'routing_mode' => array('type' => 'string', 'enum' => array('team','shared_pool','manual'), 'default' => 'team'),
                ),
            ),
        ));
    }

    public static function health(): WP_REST_Response {
        return new WP_REST_Response(array(
            'service' => 'helpcenter-communication-suite',
            'version' => HCCS_VERSION,
            'status' => 'wordpress_plugin_ready',
        ), 200);
    }

    public static function list_inboxes(): WP_REST_Response {
        return new WP_REST_Response(array('items' => HCCS_Inboxes::all()), 200);
    }

    public static function create_inbox(WP_REST_Request $request) {
        $result = HCCS_Inboxes::create($request->get_json_params() ?: array());
        if (is_wp_error($result)) { return $result; }
        return new WP_REST_Response($result, 201);
    }
}

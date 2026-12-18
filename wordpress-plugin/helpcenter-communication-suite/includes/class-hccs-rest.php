<?php
if (!defined('ABSPATH')) { exit; }

final class HCCS_REST {
    public static function init(): void { add_action('rest_api_init', array(__CLASS__, 'register_routes')); }

    public static function register_routes(): void {
        register_rest_route('hccs/v1', '/agent/internal-updates', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'internal_updates'),
            'permission_callback' => array(__CLASS__, 'internal_updates_permission'),
            'args' => array(
                'conversation_id' => array('type'=>'integer','default'=>0,'minimum'=>0),
                'after_message_id' => array('type'=>'integer','default'=>0,'minimum'=>0),
            ),
        ));
        register_rest_route('hccs/v1', '/agent/presence-heartbeat', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'presence_heartbeat'),
            'permission_callback' => static function (): bool {
                return is_user_logged_in() && HCCS_Authorization::can_access_agent_workspace();
            },
        ));
        register_rest_route('hccs/v1', '/health', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'health'),
            'permission_callback' => '__return_true',
        ));
        register_rest_route('hccs/v1', '/admin/inboxes', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'list_inboxes'),
                'permission_callback' => static function (): bool { return HCCS_Authorization::can_manage_suite(); },
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'create_inbox'),
                'permission_callback' => static function (): bool { return HCCS_Authorization::can_manage_suite(); },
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

    public static function internal_updates_permission(WP_REST_Request $request): bool {
        return is_user_logged_in() && HCCS_Authorization::can_access_agent_workspace();
    }

    public static function internal_updates(WP_REST_Request $request) {
        $user_id = get_current_user_id();
        $result = HCCS_Internal_Messaging::updates_for_user(
            $user_id,
            absint($request->get_param('conversation_id')),
            absint($request->get_param('after_message_id'))
        );
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result,200);
    }

    public static function presence_heartbeat(WP_REST_Request $request): WP_REST_Response {
        $user_id = get_current_user_id();
        $ok = HCCS_Teams::touch_agent_presence($user_id);
        return new WP_REST_Response(array('online'=>$ok,'server_time'=>current_time('mysql',true)), $ok ? 200 : 500);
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

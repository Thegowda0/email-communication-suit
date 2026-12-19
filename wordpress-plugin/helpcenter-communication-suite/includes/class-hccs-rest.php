<?php
if (!defined('ABSPATH')) { exit; }

final class HCCS_REST {
    public static function init(): void { add_action('rest_api_init', array(__CLASS__, 'register_routes')); }

    public static function register_routes(): void {
        HCCS_Attachments::register_routes();
        register_rest_route('hccs/v1', '/agent/threads', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'agent_threads'),
            'permission_callback' => array(__CLASS__, 'agent_permission'),
            'args' => array(
                'page' => array('type' => 'integer', 'minimum' => 1, 'default' => 1),
                'per_page' => array('type' => 'integer', 'enum' => array(10, 25, 50), 'default' => 25),
                'view' => array('type' => 'string', 'enum' => array('assigned', 'closed'), 'default' => 'assigned'),
                'q' => array('type' => 'string', 'maxLength' => 120, 'default' => ''),
                'priority' => array('type' => 'string', 'enum' => array('all', 'low', 'normal', 'high', 'urgent'), 'default' => 'all'),
                'sort' => array('type' => 'string', 'enum' => array('recent', 'oldest', 'priority', 'customer'), 'default' => 'recent'),
                'date_from' => array('type' => 'string', 'default' => ''),
                'date_to' => array('type' => 'string', 'default' => ''),
                'inbox_id' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
            ),
        ));
        register_rest_route('hccs/v1', '/agent/thread-notifications', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'agent_thread_notifications'),
            'permission_callback' => array(__CLASS__, 'agent_permission'),
            'args' => array('after_id' => array('type' => 'integer', 'default' => 0, 'minimum' => 0)),
        ));
        register_rest_route('hccs/v1', '/agent/thread-notifications/read', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'agent_mark_thread_notifications_read'),
            'permission_callback' => array(__CLASS__, 'agent_permission'),
        ));
        register_rest_route('hccs/v1', '/agent/threads/(?P<thread_id>\\d+)/reply', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'agent_thread_reply'),
            'permission_callback' => array(__CLASS__, 'agent_permission'),
            'args' => array(
                'thread_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'body' => array('type' => 'string', 'required' => false, 'maxLength' => 200000),
            ),
        ));
        register_rest_route('hccs/v1', '/agent/threads/(?P<thread_id>\\d+)', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'agent_thread'),
            'permission_callback' => array(__CLASS__, 'agent_permission'),
            'args' => array(
                'thread_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
            ),
        ));
        register_rest_route('hccs/v1', '/agent/threads/(?P<thread_id>\\d+)/close', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'agent_close_thread'),
            'permission_callback' => array(__CLASS__, 'agent_permission'),
            'args' => array('thread_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1)),
        ));
        register_rest_route('hccs/v1', '/agent/internal-updates', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'internal_updates'),
            'permission_callback' => array(__CLASS__, 'internal_messaging_permission'),
            'args' => array(
                'conversation_id' => array('type'=>'integer','default'=>0,'minimum'=>0),
                'after_message_id' => array('type'=>'integer','default'=>0,'minimum'=>0),
            ),
        ));
        register_rest_route('hccs/v1', '/agent/notification-history', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'notification_history'),
                'permission_callback' => array(__CLASS__, 'internal_messaging_permission'),
                'args' => array('page'=>array('type'=>'integer','default'=>1,'minimum'=>1),'per_page'=>array('type'=>'integer','default'=>20,'minimum'=>5,'maximum'=>50)),
            ),
        ));
        register_rest_route('hccs/v1', '/agent/notification-read', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'mark_notifications_read'),
            'permission_callback' => array(__CLASS__, 'internal_messaging_permission'),
            'args' => array('notification_ids'=>array('type'=>'array','items'=>array('type'=>'integer'),'default'=>array()),'all'=>array('type'=>'boolean','default'=>false)),
        ));
        register_rest_route('hccs/v1', '/agent/notification-preferences', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'get_notification_preferences'),
                'permission_callback' => array(__CLASS__, 'internal_messaging_permission'),
            ),
            array(
                'methods' => WP_REST_Server::EDITABLE,
                'callback' => array(__CLASS__, 'save_notification_preferences'),
                'permission_callback' => array(__CLASS__, 'internal_messaging_permission'),
                'args' => array('internal_in_app'=>array('type'=>'boolean'),'desktop'=>array('type'=>'boolean')),
            ),
        ));
        register_rest_route('hccs/v1', '/agent/presence', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'get_agent_presence'),
                'permission_callback' => array(__CLASS__, 'agent_permission'),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'save_agent_presence'),
                'permission_callback' => array(__CLASS__, 'agent_permission'),
                'args' => array(
                    'availability_status' => array('type' => 'string', 'enum' => array('available', 'away', 'unavailable'), 'required' => true),
                    'max_open_threads' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 10),
                ),
            ),
        ));
        register_rest_route('hccs/v1', '/agent/presence-heartbeat', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'presence_heartbeat'),
            'permission_callback' => static function (): bool {
                return is_user_logged_in() && HCCS_Authorization::can_access_agent_workspace();
            },
        ));
        register_rest_route('hccs/v1', '/admin/threads', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'admin_threads'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
            'args' => array(
                'page' => array('type' => 'integer', 'minimum' => 1, 'default' => 1),
                'per_page' => array('type' => 'integer', 'enum' => array(10, 25, 50), 'default' => 25),
                'view' => array('type' => 'string', 'enum' => array('unassigned', 'open', 'closed', 'all'), 'default' => 'unassigned'),
                'q' => array('type' => 'string', 'maxLength' => 120, 'default' => ''),
                'priority' => array('type' => 'string', 'enum' => array('all', 'low', 'normal', 'high', 'urgent'), 'default' => 'all'),
                'sort' => array('type' => 'string', 'enum' => array('recent', 'oldest', 'priority', 'customer'), 'default' => 'recent'),
                'date_from' => array('type' => 'string', 'default' => ''),
                'date_to' => array('type' => 'string', 'default' => ''),
                'inbox_id' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
                'assigned_user_id' => array('type' => 'integer', 'minimum' => 0),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/threads/bulk-assignment', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_bulk_assign_threads'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
            'args' => array(
                'thread_ids' => array(
                    'type' => 'array',
                    'required' => true,
                    'minItems' => 1,
                    'maxItems' => 50,
                    'items' => array('type' => 'integer', 'minimum' => 1),
                ),
                'assigned_user_id' => array('type' => 'integer', 'required' => true, 'minimum' => 0),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/threads/(?P<thread_id>\d+)/assignment', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_assign_thread'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
            'args' => array(
                'thread_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'assigned_user_id' => array('type' => 'integer', 'required' => true, 'minimum' => 0),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/threads/(?P<thread_id>\\d+)/reopen', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_reopen_thread'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
            'args' => array('thread_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1)),
        ));
        register_rest_route('hccs/v1', '/admin/pools', array(
            array('methods'=>WP_REST_Server::READABLE,'callback'=>array(__CLASS__,'admin_pools'),'permission_callback'=>array(__CLASS__,'admin_permission')),
            array('methods'=>WP_REST_Server::CREATABLE,'callback'=>array(__CLASS__,'admin_create_pool'),'permission_callback'=>array(__CLASS__,'admin_permission'),'args'=>array('pool_name'=>array('type'=>'string','required'=>true,'minLength'=>1,'maxLength'=>100),'pool_key'=>array('type'=>'string','maxLength'=>90))),
        ));
        register_rest_route('hccs/v1', '/admin/pools/(?P<pool_key>[a-zA-Z0-9_-]+)', array(
            'methods' => WP_REST_Server::EDITABLE,
            'callback' => array(__CLASS__, 'admin_update_pool'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
            'args' => array(
                'pool_key' => array('type' => 'string', 'required' => true, 'pattern' => '^[a-zA-Z0-9_-]+$'),
                'pool_name' => array('type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 100),
                'status' => array('type' => 'string', 'enum' => array('active', 'inactive'), 'default' => 'active'),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/pools/(?P<pool_key>[a-zA-Z0-9_-]+)/members', array(
            'methods'=>WP_REST_Server::CREATABLE,'callback'=>array(__CLASS__,'admin_save_pool_member'),'permission_callback'=>array(__CLASS__,'admin_permission'),
            'args'=>array('pool_key'=>array('type'=>'string','required'=>true),'user_id'=>array('type'=>'integer','required'=>true,'minimum'=>1),'is_eligible'=>array('type'=>'boolean','default'=>true)),
        ));
        register_rest_route('hccs/v1', '/admin/pools/(?P<pool_key>[a-zA-Z0-9_-]+)/members/(?P<user_id>\\d+)', array(
            'methods'=>WP_REST_Server::DELETABLE,'callback'=>array(__CLASS__,'admin_remove_pool_member'),'permission_callback'=>array(__CLASS__,'admin_permission'),
        ));
        register_rest_route('hccs/v1', '/admin/teams', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'admin_teams'),
                'permission_callback' => array(__CLASS__, 'admin_permission'),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'admin_create_team'),
                'permission_callback' => array(__CLASS__, 'admin_permission'),
                'args' => array('team_name' => array('type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 100)),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/teams/(?P<team_id>\\d+)', array(
            'methods' => WP_REST_Server::EDITABLE,
            'callback' => array(__CLASS__, 'admin_update_team'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
            'args' => array(
                'team_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'team_name' => array('type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 100),
                'status' => array('type' => 'string', 'enum' => array('active', 'inactive'), 'default' => 'active'),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/teams/(?P<team_id>\\d+)/members', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_save_team_member'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
            'args' => array(
                'team_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'user_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'is_manager' => array('type' => 'boolean', 'default' => false),
                'is_eligible' => array('type' => 'boolean', 'default' => true),
                'max_open_threads' => array('type' => 'integer', 'minimum' => 0, 'maximum' => 10000, 'default' => 0),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/teams/(?P<team_id>\\d+)/members/(?P<user_id>\\d+)', array(
            'methods' => WP_REST_Server::DELETABLE,
            'callback' => array(__CLASS__, 'admin_remove_team_member'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
        ));
        register_rest_route('hccs/v1', '/admin/agents', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'admin_agents'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
        ));
        register_rest_route('hccs/v1', '/admin/agents/(?P<user_id>\\d+)/presence', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_save_agent_presence'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
            'args' => array(
                'user_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'availability_status' => array('type' => 'string', 'enum' => array('available', 'away', 'unavailable'), 'required' => true),
                'max_open_threads' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 10),
            ),
        ));
        register_rest_route('hccs/v1', '/health', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'health'),
            'permission_callback' => '__return_true',
        ));
        register_rest_route('hccs/v1', '/admin/inboxes/(?P<inbox_id>\\d+)/route', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'save_inbox_route'),
            'permission_callback' => static function (): bool { return HCCS_Authorization::can_manage_suite(); },
            'args' => array(
                'inbox_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'routing_mode' => array('type' => 'string', 'required' => true, 'enum' => array('team', 'pool', 'shared_pool', 'manual')),
                'team_id' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
                'pool_key' => array('type' => 'string', 'maxLength' => 90, 'default' => ''),
            ),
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
                    'pool_key' => array('type' => 'string', 'maxLength' => 90, 'default' => ''),
                    'routing_mode' => array('type' => 'string', 'enum' => array('team','pool','shared_pool','manual'), 'default' => 'team'),
                    'team_id' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
                ),
            ),
        ));
    }

    public static function agent_permission(): bool {
        return is_user_logged_in() && HCCS_Authorization::can_access_agent_workspace();
    }

    public static function agent_threads(WP_REST_Request $request): WP_REST_Response {
        $view = $request->get_param('view') === 'closed' ? 'closed' : 'assigned';
        $filters = array();
        foreach (array('q', 'priority', 'sort', 'date_from', 'date_to', 'inbox_id') as $key) {
            $filters[$key] = $request->get_param($key);
        }
        $page_data = HCCS_Threads::for_agent_page(
            get_current_user_id(),
            $view,
            $filters,
            absint($request->get_param('page') ?: 1),
            absint($request->get_param('per_page') ?: 25)
        );
        return new WP_REST_Response(array(
            'items' => $page_data['items'],
            'view' => $view,
            'filters' => $filters,
            'pagination' => array(
                'page' => $page_data['page'],
                'per_page' => $page_data['per_page'],
                'total' => $page_data['total'],
                'total_pages' => $page_data['total_pages'],
            ),
        ), 200);
    }

    /**
     * Queue a customer-facing email reply from the authenticated agent session.
     * The thread service rechecks assignment while holding its transaction lock.
     */
    public static function agent_thread_reply(WP_REST_Request $request) {
        $thread_id = absint($request->get_param('thread_id'));
        if ($thread_id < 1) {
            return new WP_Error('hccs_invalid_thread_id', __('A valid conversation ID is required.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $body = (string) $request->get_param('body');
        $files = $request->get_file_params();
        $file = isset($files['attachment']) && is_array($files['attachment']) ? $files['attachment'] : array();
        $result = HCCS_Threads::queue_reply($thread_id, get_current_user_id(), $body, $file);
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 202);
    }

    public static function agent_close_thread(WP_REST_Request $request) {
        $thread_id = absint($request->get_param('thread_id'));
        $result = HCCS_Threads::close_for_agent($thread_id, get_current_user_id());
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 200);
    }

    public static function agent_thread_notifications(WP_REST_Request $request): WP_REST_Response {
        $user_id=get_current_user_id();
        $items=HCCS_Thread_Notifications::unread_for_user($user_id,20);
        $after_id=absint($request->get_param('after_id'));
        $new_items=array_values(array_filter($items,static function(array $item)use($after_id):bool{return (int)$item['notification_id']>$after_id;}));
        return new WP_REST_Response(array('items'=>$items,'new_items'=>$new_items,'unread_total'=>HCCS_Thread_Notifications::unread_count($user_id),'latest_id'=>HCCS_Thread_Notifications::latest_id($user_id)),200);
    }

    public static function agent_mark_thread_notifications_read(WP_REST_Request $request) {
        $params=$request->get_json_params();if(!is_array($params))$params=array();
        $updated=HCCS_Thread_Notifications::mark_read(get_current_user_id(),
            isset($params['notification_ids'])&&is_array($params['notification_ids'])?$params['notification_ids']:array(),
            !empty($params['all']),absint($params['thread_id']??0));
        if(is_wp_error($updated))return $updated;
        return new WP_REST_Response(array('updated'=>$updated,'unread_total'=>HCCS_Thread_Notifications::unread_count(get_current_user_id())),200);
    }

    public static function agent_thread(WP_REST_Request $request) {
        $thread_id = absint($request->get_param('thread_id'));
        if ($thread_id < 1) {
            return new WP_Error('hccs_invalid_thread_id', __('A valid conversation ID is required.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $result = HCCS_Threads::get_for_agent($thread_id, get_current_user_id());
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 200);
    }

    public static function notification_history(WP_REST_Request $request): WP_REST_Response {
        return new WP_REST_Response(HCCS_Internal_Messaging::notification_history(
            get_current_user_id(), absint($request->get_param('page')), absint($request->get_param('per_page'))
        ), 200);
    }

    public static function mark_notifications_read(WP_REST_Request $request) {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $result = HCCS_Internal_Messaging::mark_notifications_read(
            get_current_user_id(),
            isset($params['notification_ids']) && is_array($params['notification_ids']) ? $params['notification_ids'] : array(),
            !empty($params['all'])
        );
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response(array('updated'=>$result), 200);
    }

    public static function get_notification_preferences(): WP_REST_Response {
        return new WP_REST_Response(HCCS_Internal_Messaging::notification_preferences(get_current_user_id()), 200);
    }

    public static function save_notification_preferences(WP_REST_Request $request): WP_REST_Response {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        return new WP_REST_Response(HCCS_Internal_Messaging::save_notification_preferences(get_current_user_id(), $params), 200);
    }

    public static function internal_messaging_permission(): bool {
        return is_user_logged_in() && HCCS_Authorization::can_access_internal_messaging();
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

    public static function get_agent_presence(): WP_REST_Response {
        return new WP_REST_Response(HCCS_Teams::get_agent_presence(get_current_user_id()), 200);
    }

    public static function save_agent_presence(WP_REST_Request $request) {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $status = sanitize_key((string) ($params['availability_status'] ?? ''));
        $max_open = isset($params['max_open_threads']) ? absint($params['max_open_threads']) : 10;
        $saved = HCCS_Teams::set_agent_presence(get_current_user_id(), $status, $max_open);
        if (is_wp_error($saved)) {
            return new WP_Error($saved->get_error_code(), $saved->get_error_message(), array('status' => 400));
        }
        return new WP_REST_Response(HCCS_Teams::get_agent_presence(get_current_user_id()), 200);
    }

    public static function presence_heartbeat(WP_REST_Request $request): WP_REST_Response {
        $user_id = get_current_user_id();
        $ok = HCCS_Teams::touch_agent_presence($user_id);
        return new WP_REST_Response(array('online'=>$ok,'server_time'=>current_time('mysql',true)), $ok ? 200 : 500);
    }

    public static function admin_permission(): bool {
        return is_user_logged_in() && HCCS_Authorization::can_manage_suite();
    }

    public static function admin_threads(WP_REST_Request $request): WP_REST_Response {
        $view = sanitize_key((string) $request->get_param('view'));
        if (!in_array($view, array('unassigned', 'open', 'closed', 'all'), true)) $view = 'unassigned';
        $filters = array();
        foreach (array('q', 'priority', 'sort', 'date_from', 'date_to', 'inbox_id', 'assigned_user_id') as $key) {
            $filters[$key] = $request->get_param($key);
        }
        $page_data = HCCS_Threads::for_admin_page(
            $view,
            $filters,
            absint($request->get_param('page') ?: 1),
            absint($request->get_param('per_page') ?: 25)
        );
        return new WP_REST_Response(array(
            'items' => $page_data['items'],
            'view' => $view,
            'filters' => $filters,
            'pagination' => array(
                'page' => $page_data['page'],
                'per_page' => $page_data['per_page'],
                'total' => $page_data['total'],
                'total_pages' => $page_data['total_pages'],
            ),
        ), 200);
    }

    public static function admin_bulk_assign_threads(WP_REST_Request $request) {
        $thread_ids = $request->get_param('thread_ids');
        $assigned_user_id = (int) $request->get_param('assigned_user_id');
        if (!is_array($thread_ids) || !$thread_ids || count($thread_ids) > 50 || $assigned_user_id < 0) {
            return new WP_Error('hccs_bulk_assignment_invalid', __('Select between 1 and 50 conversations and a valid agent.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $result = HCCS_Threads::bulk_assign_to_agent($thread_ids, $assigned_user_id);
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 200);
    }

    public static function admin_assign_thread(WP_REST_Request $request) {
        $thread_id = absint($request->get_param('thread_id'));
        $assigned_user_id = (int) $request->get_param('assigned_user_id');
        if ($thread_id < 1 || $assigned_user_id < 0) {
            return new WP_Error('hccs_assignment_invalid', __('Select a valid conversation and agent.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $result = HCCS_Threads::assign_to_agent($thread_id, $assigned_user_id);
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 200);
    }

    public static function admin_reopen_thread(WP_REST_Request $request) {
        $thread_id = absint($request->get_param('thread_id'));
        $result = HCCS_Threads::reopen_for_admin($thread_id);
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 200);
    }

    public static function admin_pools(): WP_REST_Response {
        return new WP_REST_Response(array('items'=>HCCS_Teams::all_pools()), 200);
    }

    public static function admin_create_pool(WP_REST_Request $request) {
        $params = $request->get_json_params();
        $result = HCCS_Teams::create_pool(is_array($params) ? $params : array());
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status'=>400));
        return new WP_REST_Response(array('pool_id'=>(int)$result), 201);
    }

    public static function admin_update_pool(WP_REST_Request $request) {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $result = HCCS_Teams::update_pool(
            sanitize_key((string) $request->get_param('pool_key')),
            sanitize_text_field((string) ($params['pool_name'] ?? $request->get_param('pool_name'))),
            sanitize_key((string) ($params['status'] ?? $request->get_param('status') ?? 'active'))
        );
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status' => 400));
        return new WP_REST_Response(array('updated' => true, 'items' => HCCS_Teams::all_pools()), 200);
    }

    public static function admin_save_pool_member(WP_REST_Request $request) {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $result = HCCS_Teams::save_pool_member(sanitize_key((string)$request->get_param('pool_key')), absint($params['user_id'] ?? $request->get_param('user_id')), !array_key_exists('is_eligible',$params) || !empty($params['is_eligible']));
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status'=>400));
        return new WP_REST_Response(array('saved'=>true,'items'=>HCCS_Teams::all_pools()), 200);
    }

    public static function admin_remove_pool_member(WP_REST_Request $request) {
        if (!HCCS_Teams::remove_pool_member(sanitize_key((string)$request->get_param('pool_key')), absint($request->get_param('user_id')))) return new WP_Error('hccs_pool_member_not_found', __('The pool member was not found.', 'helpcenter-communication-suite'), array('status'=>404));
        return new WP_REST_Response(array('removed'=>true), 200);
    }

    public static function admin_teams(): WP_REST_Response {
        return new WP_REST_Response(array('items' => HCCS_Teams::all()), 200);
    }

    public static function admin_create_team(WP_REST_Request $request) {
        $params = $request->get_json_params();
        $result = HCCS_Teams::create(is_array($params) ? $params : array());
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status' => 400));
        return new WP_REST_Response(array('team_id' => (int) $result), 201);
    }

    public static function admin_update_team(WP_REST_Request $request) {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $result = HCCS_Teams::update_team(
            absint($request->get_param('team_id')),
            sanitize_text_field((string) ($params['team_name'] ?? $request->get_param('team_name'))),
            sanitize_key((string) ($params['status'] ?? $request->get_param('status') ?? 'active'))
        );
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status' => 400));
        return new WP_REST_Response(array('updated' => true, 'items' => HCCS_Teams::all()), 200);
    }

    public static function admin_save_team_member(WP_REST_Request $request) {
        $team_id = absint($request->get_param('team_id'));
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $result = HCCS_Teams::save_member(
            $team_id,
            absint($params['user_id'] ?? $request->get_param('user_id')),
            !empty($params['is_manager']),
            !array_key_exists('is_eligible', $params) || !empty($params['is_eligible']),
            absint($params['max_open_threads'] ?? 0)
        );
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status' => 400));
        return new WP_REST_Response(array('saved' => true, 'members' => HCCS_Teams::members($team_id)), 200);
    }

    public static function admin_remove_team_member(WP_REST_Request $request) {
        $team_id = absint($request->get_param('team_id'));
        $user_id = absint($request->get_param('user_id'));
        if (!HCCS_Teams::remove_member($team_id, $user_id)) {
            return new WP_Error('hccs_member_not_found', __('The team member was not found.', 'helpcenter-communication-suite'), array('status' => 404));
        }
        return new WP_REST_Response(array('removed' => true), 200);
    }

    public static function admin_agents(): WP_REST_Response {
        return new WP_REST_Response(array('items' => HCCS_Teams::agent_presence()), 200);
    }

    public static function admin_save_agent_presence(WP_REST_Request $request) {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $result = HCCS_Teams::set_agent_presence(
            absint($request->get_param('user_id')),
            sanitize_key((string) ($params['availability_status'] ?? $request->get_param('availability_status'))),
            absint($params['max_open_threads'] ?? $request->get_param('max_open_threads'))
        );
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status' => 400));
        return new WP_REST_Response(array('saved' => true), 200);
    }

    public static function health(): WP_REST_Response {
        return new WP_REST_Response(array(
            'service' => 'helpcenter-communication-suite',
            'version' => HCCS_VERSION,
            'status' => 'wordpress_plugin_ready',
        ), 200);
    }

    public static function save_inbox_route(WP_REST_Request $request) {
        $result = HCCS_Teams::save_inbox_route(
            absint($request->get_param('inbox_id')),
            sanitize_key((string) $request->get_param('routing_mode')),
            absint($request->get_param('team_id')),
            sanitize_key((string)$request->get_param('pool_key'))
        );
        if (is_wp_error($result)) {
            return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status' => 400));
        }
        return new WP_REST_Response(array(
            'saved' => true,
            'inbox_id' => absint($request->get_param('inbox_id')),
            'route' => HCCS_Teams::route_for_inbox(absint($request->get_param('inbox_id'))),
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
),
                'pool_name' => array('type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 100),
                'status' => array('type' => 'string', 'enum' => array('active', 'inactive'), 'default' => 'active'),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/pools/(?P<pool_key>[a-zA-Z0-9_-]+)/members', array(
            'methods'=>WP_REST_Server::CREATABLE,'callback'=>array(__CLASS__,'admin_save_pool_member'),'permission_callback'=>array(__CLASS__,'admin_permission'),
            'args'=>array('pool_key'=>array('type'=>'string','required'=>true),'user_id'=>array('type'=>'integer','required'=>true,'minimum'=>1),'is_eligible'=>array('type'=>'boolean','default'=>true)),
        ));
        register_rest_route('hccs/v1', '/admin/pools/(?P<pool_key>[a-zA-Z0-9_-]+)/members/(?P<user_id>\\d+)', array(
            'methods'=>WP_REST_Server::DELETABLE,'callback'=>array(__CLASS__,'admin_remove_pool_member'),'permission_callback'=>array(__CLASS__,'admin_permission'),
        ));
        register_rest_route('hccs/v1', '/admin/teams', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'admin_teams'),
                'permission_callback' => array(__CLASS__, 'admin_permission'),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'admin_create_team'),
                'permission_callback' => array(__CLASS__, 'admin_permission'),
                'args' => array('team_name' => array('type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 100)),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/teams/(?P<team_id>\\d+)/members', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_save_team_member'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
            'args' => array(
                'team_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'user_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'is_manager' => array('type' => 'boolean', 'default' => false),
                'is_eligible' => array('type' => 'boolean', 'default' => true),
                'max_open_threads' => array('type' => 'integer', 'minimum' => 0, 'maximum' => 10000, 'default' => 0),
            ),
        ));
        register_rest_route('hccs/v1', '/admin/teams/(?P<team_id>\\d+)/members/(?P<user_id>\\d+)', array(
            'methods' => WP_REST_Server::DELETABLE,
            'callback' => array(__CLASS__, 'admin_remove_team_member'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
        ));
        register_rest_route('hccs/v1', '/admin/agents', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'admin_agents'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
        ));
        register_rest_route('hccs/v1', '/admin/agents/(?P<user_id>\\d+)/presence', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_save_agent_presence'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
            'args' => array(
                'user_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'availability_status' => array('type' => 'string', 'enum' => array('available', 'away', 'unavailable'), 'required' => true),
                'max_open_threads' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 10),
            ),
        ));
        register_rest_route('hccs/v1', '/health', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'health'),
            'permission_callback' => '__return_true',
        ));
        register_rest_route('hccs/v1', '/admin/inboxes/(?P<inbox_id>\\d+)/route', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'save_inbox_route'),
            'permission_callback' => static function (): bool { return HCCS_Authorization::can_manage_suite(); },
            'args' => array(
                'inbox_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
                'routing_mode' => array('type' => 'string', 'required' => true, 'enum' => array('team', 'pool', 'shared_pool', 'manual')),
                'team_id' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
                'pool_key' => array('type' => 'string', 'maxLength' => 90, 'default' => ''),
            ),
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
                    'pool_key' => array('type' => 'string', 'maxLength' => 90, 'default' => ''),
                    'routing_mode' => array('type' => 'string', 'enum' => array('team','pool','shared_pool','manual'), 'default' => 'team'),
                    'team_id' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
                ),
            ),
        ));
    }

    public static function agent_permission(): bool {
        return is_user_logged_in() && HCCS_Authorization::can_access_agent_workspace();
    }

    public static function agent_threads(WP_REST_Request $request): WP_REST_Response {
        $view = $request->get_param('view') === 'closed' ? 'closed' : 'assigned';
        $filters = array();
        foreach (array('q', 'priority', 'sort', 'date_from', 'date_to', 'inbox_id') as $key) {
            $filters[$key] = $request->get_param($key);
        }
        $page_data = HCCS_Threads::for_agent_page(
            get_current_user_id(),
            $view,
            $filters,
            absint($request->get_param('page') ?: 1),
            absint($request->get_param('per_page') ?: 25)
        );
        return new WP_REST_Response(array(
            'items' => $page_data['items'],
            'view' => $view,
            'filters' => $filters,
            'pagination' => array(
                'page' => $page_data['page'],
                'per_page' => $page_data['per_page'],
                'total' => $page_data['total'],
                'total_pages' => $page_data['total_pages'],
            ),
        ), 200);
    }

    /**
     * Queue a customer-facing email reply from the authenticated agent session.
     * The thread service rechecks assignment while holding its transaction lock.
     */
    public static function agent_thread_reply(WP_REST_Request $request) {
        $thread_id = absint($request->get_param('thread_id'));
        if ($thread_id < 1) {
            return new WP_Error('hccs_invalid_thread_id', __('A valid conversation ID is required.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $body = (string) $request->get_param('body');
        $files = $request->get_file_params();
        $file = isset($files['attachment']) && is_array($files['attachment']) ? $files['attachment'] : array();
        $result = HCCS_Threads::queue_reply($thread_id, get_current_user_id(), $body, $file);
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 202);
    }

    public static function agent_close_thread(WP_REST_Request $request) {
        $thread_id = absint($request->get_param('thread_id'));
        $result = HCCS_Threads::close_for_agent($thread_id, get_current_user_id());
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 200);
    }

    public static function agent_thread_notifications(WP_REST_Request $request): WP_REST_Response {
        $user_id=get_current_user_id();
        $items=HCCS_Thread_Notifications::unread_for_user($user_id,20);
        $after_id=absint($request->get_param('after_id'));
        $new_items=array_values(array_filter($items,static function(array $item)use($after_id):bool{return (int)$item['notification_id']>$after_id;}));
        return new WP_REST_Response(array('items'=>$items,'new_items'=>$new_items,'unread_total'=>HCCS_Thread_Notifications::unread_count($user_id),'latest_id'=>HCCS_Thread_Notifications::latest_id($user_id)),200);
    }

    public static function agent_mark_thread_notifications_read(WP_REST_Request $request) {
        $params=$request->get_json_params();if(!is_array($params))$params=array();
        $updated=HCCS_Thread_Notifications::mark_read(get_current_user_id(),
            isset($params['notification_ids'])&&is_array($params['notification_ids'])?$params['notification_ids']:array(),
            !empty($params['all']),absint($params['thread_id']??0));
        if(is_wp_error($updated))return $updated;
        return new WP_REST_Response(array('updated'=>$updated,'unread_total'=>HCCS_Thread_Notifications::unread_count(get_current_user_id())),200);
    }

    public static function agent_thread(WP_REST_Request $request) {
        $thread_id = absint($request->get_param('thread_id'));
        if ($thread_id < 1) {
            return new WP_Error('hccs_invalid_thread_id', __('A valid conversation ID is required.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $result = HCCS_Threads::get_for_agent($thread_id, get_current_user_id());
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 200);
    }

    public static function notification_history(WP_REST_Request $request): WP_REST_Response {
        return new WP_REST_Response(HCCS_Internal_Messaging::notification_history(
            get_current_user_id(), absint($request->get_param('page')), absint($request->get_param('per_page'))
        ), 200);
    }

    public static function mark_notifications_read(WP_REST_Request $request) {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $result = HCCS_Internal_Messaging::mark_notifications_read(
            get_current_user_id(),
            isset($params['notification_ids']) && is_array($params['notification_ids']) ? $params['notification_ids'] : array(),
            !empty($params['all'])
        );
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response(array('updated'=>$result), 200);
    }

    public static function get_notification_preferences(): WP_REST_Response {
        return new WP_REST_Response(HCCS_Internal_Messaging::notification_preferences(get_current_user_id()), 200);
    }

    public static function save_notification_preferences(WP_REST_Request $request): WP_REST_Response {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        return new WP_REST_Response(HCCS_Internal_Messaging::save_notification_preferences(get_current_user_id(), $params), 200);
    }

    public static function internal_messaging_permission(): bool {
        return is_user_logged_in() && HCCS_Authorization::can_access_internal_messaging();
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

    public static function get_agent_presence(): WP_REST_Response {
        return new WP_REST_Response(HCCS_Teams::get_agent_presence(get_current_user_id()), 200);
    }

    public static function save_agent_presence(WP_REST_Request $request) {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $status = sanitize_key((string) ($params['availability_status'] ?? ''));
        $max_open = isset($params['max_open_threads']) ? absint($params['max_open_threads']) : 10;
        $saved = HCCS_Teams::set_agent_presence(get_current_user_id(), $status, $max_open);
        if (is_wp_error($saved)) {
            return new WP_Error($saved->get_error_code(), $saved->get_error_message(), array('status' => 400));
        }
        return new WP_REST_Response(HCCS_Teams::get_agent_presence(get_current_user_id()), 200);
    }

    public static function presence_heartbeat(WP_REST_Request $request): WP_REST_Response {
        $user_id = get_current_user_id();
        $ok = HCCS_Teams::touch_agent_presence($user_id);
        return new WP_REST_Response(array('online'=>$ok,'server_time'=>current_time('mysql',true)), $ok ? 200 : 500);
    }

    public static function admin_permission(): bool {
        return is_user_logged_in() && HCCS_Authorization::can_manage_suite();
    }

    public static function admin_threads(WP_REST_Request $request): WP_REST_Response {
        $view = sanitize_key((string) $request->get_param('view'));
        if (!in_array($view, array('unassigned', 'open', 'closed', 'all'), true)) $view = 'unassigned';
        $filters = array();
        foreach (array('q', 'priority', 'sort', 'date_from', 'date_to', 'inbox_id', 'assigned_user_id') as $key) {
            $filters[$key] = $request->get_param($key);
        }
        $page_data = HCCS_Threads::for_admin_page(
            $view,
            $filters,
            absint($request->get_param('page') ?: 1),
            absint($request->get_param('per_page') ?: 25)
        );
        return new WP_REST_Response(array(
            'items' => $page_data['items'],
            'view' => $view,
            'filters' => $filters,
            'pagination' => array(
                'page' => $page_data['page'],
                'per_page' => $page_data['per_page'],
                'total' => $page_data['total'],
                'total_pages' => $page_data['total_pages'],
            ),
        ), 200);
    }

    public static function admin_bulk_assign_threads(WP_REST_Request $request) {
        $thread_ids = $request->get_param('thread_ids');
        $assigned_user_id = (int) $request->get_param('assigned_user_id');
        if (!is_array($thread_ids) || !$thread_ids || count($thread_ids) > 50 || $assigned_user_id < 0) {
            return new WP_Error('hccs_bulk_assignment_invalid', __('Select between 1 and 50 conversations and a valid agent.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $result = HCCS_Threads::bulk_assign_to_agent($thread_ids, $assigned_user_id);
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 200);
    }

    public static function admin_assign_thread(WP_REST_Request $request) {
        $thread_id = absint($request->get_param('thread_id'));
        $assigned_user_id = (int) $request->get_param('assigned_user_id');
        if ($thread_id < 1 || $assigned_user_id < 0) {
            return new WP_Error('hccs_assignment_invalid', __('Select a valid conversation and agent.', 'helpcenter-communication-suite'), array('status' => 400));
        }
        $result = HCCS_Threads::assign_to_agent($thread_id, $assigned_user_id);
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 200);
    }

    public static function admin_reopen_thread(WP_REST_Request $request) {
        $thread_id = absint($request->get_param('thread_id'));
        $result = HCCS_Threads::reopen_for_admin($thread_id);
        if (is_wp_error($result)) return $result;
        return new WP_REST_Response($result, 200);
    }

    public static function admin_pools(): WP_REST_Response {
        return new WP_REST_Response(array('items'=>HCCS_Teams::all_pools()), 200);
    }

    public static function admin_create_pool(WP_REST_Request $request) {
        $params = $request->get_json_params();
        $result = HCCS_Teams::create_pool(is_array($params) ? $params : array());
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status'=>400));
        return new WP_REST_Response(array('pool_id'=>(int)$result), 201);
    }

    public static function admin_save_pool_member(WP_REST_Request $request) {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $result = HCCS_Teams::save_pool_member(sanitize_key((string)$request->get_param('pool_key')), absint($params['user_id'] ?? $request->get_param('user_id')), !array_key_exists('is_eligible',$params) || !empty($params['is_eligible']));
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status'=>400));
        return new WP_REST_Response(array('saved'=>true,'items'=>HCCS_Teams::all_pools()), 200);
    }

    public static function admin_remove_pool_member(WP_REST_Request $request) {
        if (!HCCS_Teams::remove_pool_member(sanitize_key((string)$request->get_param('pool_key')), absint($request->get_param('user_id')))) return new WP_Error('hccs_pool_member_not_found', __('The pool member was not found.', 'helpcenter-communication-suite'), array('status'=>404));
        return new WP_REST_Response(array('removed'=>true), 200);
    }

    public static function admin_teams(): WP_REST_Response {
        return new WP_REST_Response(array('items' => HCCS_Teams::all()), 200);
    }

    public static function admin_create_team(WP_REST_Request $request) {
        $params = $request->get_json_params();
        $result = HCCS_Teams::create(is_array($params) ? $params : array());
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status' => 400));
        return new WP_REST_Response(array('team_id' => (int) $result), 201);
    }

    public static function admin_save_team_member(WP_REST_Request $request) {
        $team_id = absint($request->get_param('team_id'));
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $result = HCCS_Teams::save_member(
            $team_id,
            absint($params['user_id'] ?? $request->get_param('user_id')),
            !empty($params['is_manager']),
            !array_key_exists('is_eligible', $params) || !empty($params['is_eligible']),
            absint($params['max_open_threads'] ?? 0)
        );
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status' => 400));
        return new WP_REST_Response(array('saved' => true, 'members' => HCCS_Teams::members($team_id)), 200);
    }

    public static function admin_remove_team_member(WP_REST_Request $request) {
        $team_id = absint($request->get_param('team_id'));
        $user_id = absint($request->get_param('user_id'));
        if (!HCCS_Teams::remove_member($team_id, $user_id)) {
            return new WP_Error('hccs_member_not_found', __('The team member was not found.', 'helpcenter-communication-suite'), array('status' => 404));
        }
        return new WP_REST_Response(array('removed' => true), 200);
    }

    public static function admin_agents(): WP_REST_Response {
        return new WP_REST_Response(array('items' => HCCS_Teams::agent_presence()), 200);
    }

    public static function admin_save_agent_presence(WP_REST_Request $request) {
        $params = $request->get_json_params();
        if (!is_array($params)) $params = array();
        $result = HCCS_Teams::set_agent_presence(
            absint($request->get_param('user_id')),
            sanitize_key((string) ($params['availability_status'] ?? $request->get_param('availability_status'))),
            absint($params['max_open_threads'] ?? $request->get_param('max_open_threads'))
        );
        if (is_wp_error($result)) return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status' => 400));
        return new WP_REST_Response(array('saved' => true), 200);
    }

    public static function health(): WP_REST_Response {
        return new WP_REST_Response(array(
            'service' => 'helpcenter-communication-suite',
            'version' => HCCS_VERSION,
            'status' => 'wordpress_plugin_ready',
        ), 200);
    }

    public static function save_inbox_route(WP_REST_Request $request) {
        $result = HCCS_Teams::save_inbox_route(
            absint($request->get_param('inbox_id')),
            sanitize_key((string) $request->get_param('routing_mode')),
            absint($request->get_param('team_id')),
            sanitize_key((string)$request->get_param('pool_key'))
        );
        if (is_wp_error($result)) {
            return new WP_Error($result->get_error_code(), $result->get_error_message(), array('status' => 400));
        }
        return new WP_REST_Response(array(
            'saved' => true,
            'inbox_id' => absint($request->get_param('inbox_id')),
            'route' => HCCS_Teams::route_for_inbox(absint($request->get_param('inbox_id'))),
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

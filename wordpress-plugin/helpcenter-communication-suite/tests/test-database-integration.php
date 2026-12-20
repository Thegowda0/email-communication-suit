<?php
/**
 * Database-backed integration tests for core Communication Suite persistence.
 */
class HCCS_Database_Integration_Tests extends WP_UnitTestCase {
    public static function wpSetUpBeforeClass(WP_UnitTest_Factory $factory): void {
        HCCS_Installer::activate();
    }

    public function set_up(): void {
        parent::set_up();
        HCCS_Installer::maybe_upgrade();
    }


    public function test_agent_inbox_selected_thread_has_mobile_navigation_and_overflow_guards(): void {
        $portal_source = file_get_contents(HCCS_DIR . 'includes/class-hccs-portal.php');
        $this->assertIsString($portal_source);
        $this->assertStringContainsString('has-selected-thread', $portal_source);
        $this->assertStringContainsString('hccs-agent-layout.has-selected-thread .hccs-inbox-list{display:none}', $portal_source);
        $this->assertStringContainsString('aria-current="page"', $portal_source);
        $this->assertStringContainsString('overflow-wrap:anywhere', $portal_source);
        $this->assertStringContainsString('min-height:44px', $portal_source);

        $this->assertStringContainsString('$queue_context = array_merge(', $portal_source);
        $this->assertStringContainsString("array_merge(\$queue_context, array('thread' => \$id))", $portal_source);
        $this->assertStringContainsString('esc_url($queue_url)', $portal_source);
        $this->assertStringContainsString('hccs-agent-thread-open', $portal_source);
        $this->assertStringContainsString('.hccs-workspace.hccs-agent-thread-open #hccs-email-notifications{display:none}', $portal_source);
    }

    public function test_compose_and_sent_are_agent_scoped_and_idempotent(): void {
        global $wpdb;
        $role = get_role('hc_support_agent');
        if (!$role) {
            add_role('hc_support_agent', 'HelpCenter Support Agent', array(
                'hc_agent_portal_access' => true,
                'hck_reply_tickets' => true,
            ));
        } else {
            $role->add_cap('hc_agent_portal_access');
            $role->add_cap('hck_reply_tickets');
        }
        $agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $other_agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $team_id = 0;
        $inbox_id = 0;
        $thread_id = 0;
        $message_id = 0;
        $client_message_id = wp_generate_uuid4();

        try {
            $created_team = HCCS_Teams::create(array('team_name' => 'Compose test ' . wp_generate_password(8, false, false)));
            $this->assertNotWPError($created_team);
            $team_id = (int) $created_team;
            $this->assertTrue(HCCS_Teams::save_member($team_id, $agent_id, false, true, 5));

            $inbox = HCCS_Inboxes::create(array(
                'email_address' => 'compose-' . strtolower(wp_generate_password(12, false, false)) . '@example.net',
                'display_name' => 'Compose and Sent integration test',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'team',
                'team_id' => $team_id,
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];

            wp_set_current_user($agent_id);
            $to = array('customer@example.org', 'second@example.org');
            $cc = array('copy@example.org', 'customer@example.org');
            $result = HCCS_Threads::create_outbound(
                $agent_id,
                $inbox_id,
                $to,
                $cc,
                'New outbound enquiry',
                'Hello from the email workspace.',
                $client_message_id
            );
            $this->assertNotWPError($result);
            $this->assertFalse($result['duplicate']);
            $thread_id = (int) $result['thread_id'];
            $message_id = (int) $result['message_id'];

            $message = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ), ARRAY_A);
            $this->assertIsArray($message);
            $this->assertSame($agent_id, (int) $message['actor_user_id']);
            $this->assertSame((string) $inbox['email_address'], $message['sender_email']);
            $this->assertSame('customer@example.org', $message['recipient_email']);
            $recipient_data = json_decode((string) $message['recipient_details_json'], true);
            $this->assertSame(array('customer@example.org', 'second@example.org'), $recipient_data['to']);
            $this->assertSame(array('copy@example.org'), $recipient_data['cc']);

            $thread = $wpdb->get_row($wpdb->prepare(
                "SELECT assigned_user_id,assignment_locked FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_id
            ), ARRAY_A);
            $this->assertSame($agent_id, (int) $thread['assigned_user_id']);
            $this->assertSame(1, (int) $thread['assignment_locked']);
            $outbox_count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_outbox WHERE aggregate_id=%d AND event_type='email.send'",
                $message_id
            ));
            $this->assertSame(1, $outbox_count);

            $duplicate = HCCS_Threads::create_outbound(
                $agent_id, $inbox_id, $to, $cc, 'New outbound enquiry',
                'Hello from the email workspace.', $client_message_id
            );
            $this->assertNotWPError($duplicate);
            $this->assertTrue($duplicate['duplicate']);
            $this->assertSame($message_id, (int) $duplicate['message_id']);
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_messages WHERE client_message_id=%s",
                $client_message_id
            )));

            $sent = HCCS_Threads::for_agent_page($agent_id, 'sent', array(), 1, 25);
            $this->assertSame($thread_id, (int) $sent['items'][0]['thread_id']);
            $detail = HCCS_Threads::get_for_agent($thread_id, $agent_id);
            $this->assertNotWPError($detail);
            $this->assertSame(array('copy@example.org'), $detail['messages'][0]['recipients']['cc']);

            $other_sent = HCCS_Threads::for_agent_page($other_agent_id, 'sent', array(), 1, 25);
            $this->assertSame(0, (int) $other_sent['total']);
            $other_detail = HCCS_Threads::get_for_agent($thread_id, $other_agent_id);
            $this->assertWPError($other_detail);
            $this->assertSame('hccs_thread_forbidden', $other_detail->get_error_code());
        } finally {
            wp_set_current_user(0);
            if ($message_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_outbox', array('aggregate_id' => $message_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $message_id), array('%d'));
            }
            if ($thread_id) $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            if ($team_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_team_members', array('team_id' => $team_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => $team_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_agent_presence', array('user_id' => $agent_id), array('%d'));
            wp_delete_user($agent_id);
            wp_delete_user($other_agent_id);
        }
    }

    public function test_agent_mail_and_team_routes_are_separate_and_keep_legacy_mail_alias(): void {
        $portal = file_get_contents(HCCS_DIR . 'includes/class-hccs-portal.php');
        $this->assertIsString($portal);
        $this->assertStringContainsString("hccs_portal=agent-mail", $portal);
        $this->assertStringContainsString("hccs_portal=agent-team", $portal);
        $this->assertStringContainsString("home_url('/workspace/mail/')", $portal);
        $this->assertStringContainsString("home_url('/workspace/team/')", $portal);
        $this->assertStringContainsString("home_url('/workspace/')", $portal);
        $this->assertStringContainsString("HCCS_Threads::create_outbound(", $portal);
        $this->assertStringContainsString("esc_html__('Sent'", $portal);
    }


    public function test_team_collaboration_schema_and_services_are_registered(): void {
        global $wpdb;
        $required_tables = array(
            'internal_reactions',
            'internal_pins',
            'internal_saved_conversations',
            'internal_presence',
            'internal_typing',
            'internal_conversation_preferences',
        );
        foreach ($required_tables as $suffix) {
            $table = $wpdb->prefix . 'hccs_' . $suffix;
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
            $this->assertSame($table, $found, 'Missing Team collaboration table: ' . $table);
        }

        $message_table = $wpdb->prefix . 'hccs_internal_messages';
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$message_table}", 0);
        foreach (array('parent_message_id', 'edited_at', 'deleted_at') as $column) {
            $this->assertContains($column, $columns);
        }

        $methods = array(
            'toggle_reaction',
            'reactions_for_message',
            'edit_message',
            'delete_message',
            'set_pin',
            'pins_for_user',
            'toggle_saved_conversation',
            'search_messages',
            'presence_heartbeat',
            'set_typing',
            'realtime_state',
            'conversation_preferences',
            'save_conversation_preferences',
        );
        foreach ($methods as $method) {
            $this->assertTrue(method_exists('HCCS_Internal_Messaging', $method), 'Missing Team operation: ' . $method);
        }
    }


    public function test_group_owner_moderator_permissions_ownership_transfer_and_member_leave(): void {
        global $wpdb;
        $agent_role = get_role('hc_support_agent');
        if (!$agent_role) {
            add_role('hc_support_agent', 'HelpCenter Support Agent', array(
                'hc_agent_portal_access' => true,
            ));
        } else {
            $agent_role->add_cap('hc_agent_portal_access');
        }

        $owner_id = self::factory()->user->create(array('role'=>'administrator'));
        $agent_one = self::factory()->user->create(array('role'=>'hc_support_agent'));
        $agent_two = self::factory()->user->create(array('role'=>'hc_support_agent'));
        $agent_three = self::factory()->user->create(array('role'=>'hc_support_agent'));
        $agent_four = self::factory()->user->create(array('role'=>'hc_support_agent'));
        $agent_five = self::factory()->user->create(array('role'=>'hc_support_agent'));
        $conversation_id = 0;

        try {
            wp_set_current_user($owner_id);
            $created = HCCS_Internal_Messaging::create_group(
                $owner_id,
                'Governance test ' . strtolower(wp_generate_password(8,false,false)),
                array($agent_one,$agent_two,$agent_three)
            );
            $this->assertNotWPError($created);
            $conversation_id = (int)$created;
            $this->assertGreaterThan(0,$conversation_id);

            $this->assertTrue(HCCS_Internal_Messaging::set_group_moderator($conversation_id,$agent_one,true,$owner_id));
            $this->assertTrue(HCCS_Internal_Messaging::add_group_participant($conversation_id,$agent_four,$agent_one));

            $moderator_cannot_grant_roles = HCCS_Internal_Messaging::set_group_moderator($conversation_id,$agent_two,true,$agent_one);
            $this->assertWPError($moderator_cannot_grant_roles);
            $this->assertSame('hccs_internal_owner_only',$moderator_cannot_grant_roles->get_error_code());

            $this->assertTrue(HCCS_Internal_Messaging::set_group_moderator($conversation_id,$agent_two,true,$owner_id));
            $moderator_cannot_remove_moderator = HCCS_Internal_Messaging::remove_group_participant($conversation_id,$agent_two,$agent_one);
            $this->assertWPError($moderator_cannot_remove_moderator);
            $this->assertSame('hccs_internal_moderator_protected',$moderator_cannot_remove_moderator->get_error_code());

            $member_cannot_remove_another_member = HCCS_Internal_Messaging::remove_group_participant($conversation_id,$agent_three,$agent_four);
            $this->assertWPError($member_cannot_remove_another_member);
            $this->assertSame('hccs_internal_forbidden',$member_cannot_remove_another_member->get_error_code());

            $this->assertTrue(HCCS_Internal_Messaging::remove_group_participant($conversation_id,$agent_three,$agent_one));
            $this->assertTrue(HCCS_Internal_Messaging::add_group_participant($conversation_id,$agent_five,$agent_one));

            $this->assertTrue(HCCS_Internal_Messaging::transfer_group_ownership($conversation_id,$agent_one,$owner_id));
            $members = HCCS_Internal_Messaging::group_participants($conversation_id,$agent_one);
            $roles = array();
            foreach ($members as $member) $roles[(int)$member['user_id']] = (string)$member['role'];
            $this->assertSame('owner',$roles[$agent_one]);
            $this->assertSame('moderator',$roles[$owner_id]);

            $this->assertTrue(HCCS_Internal_Messaging::set_group_moderator($conversation_id,$agent_five,true,$agent_one));
            $this->assertTrue(HCCS_Internal_Messaging::transfer_group_ownership($conversation_id,$agent_two,$agent_one));
            $members = HCCS_Internal_Messaging::group_participants($conversation_id,$agent_two);
            $roles = array();
            foreach ($members as $member) $roles[(int)$member['user_id']] = (string)$member['role'];
            $this->assertSame('owner',$roles[$agent_two]);
            $this->assertSame('moderator',$roles[$agent_one]);

            $owner_cannot_leave_before_transfer = HCCS_Internal_Messaging::leave_group($conversation_id,$agent_two);
            $this->assertWPError($owner_cannot_leave_before_transfer);
            $this->assertSame('hccs_internal_owner_leave',$owner_cannot_leave_before_transfer->get_error_code());

            $this->assertTrue(HCCS_Internal_Messaging::leave_group($conversation_id,$agent_one));
            $left_user = HCCS_Internal_Messaging::messages_for_user($conversation_id,$agent_one);
            $this->assertWPError($left_user);
            $this->assertSame('hccs_internal_forbidden',$left_user->get_error_code());

            $this->assertTrue(HCCS_Internal_Messaging::leave_group($conversation_id,$agent_four));
            $left_member = HCCS_Internal_Messaging::messages_for_user($conversation_id,$agent_four);
            $this->assertWPError($left_member);
            $this->assertSame('hccs_internal_forbidden',$left_member->get_error_code());

            $former_moderator_cannot_manage_after_leaving = HCCS_Internal_Messaging::add_group_participant($conversation_id,$agent_three,$agent_one);
            $this->assertWPError($former_moderator_cannot_manage_after_leaving);
            $this->assertSame('hccs_internal_forbidden',$former_moderator_cannot_manage_after_leaving->get_error_code());
        } finally {
            wp_set_current_user(0);
            if ($conversation_id) {
                foreach (array(
                    'hccs_internal_notifications',
                    'hccs_internal_reactions',
                    'hccs_internal_pins',
                    'hccs_internal_saved_conversations',
                    'hccs_internal_conversation_preferences',
                    'hccs_internal_typing',
                    'hccs_internal_messages',
                    'hccs_internal_participants',
                ) as $table) {
                    $wpdb->delete($wpdb->prefix.$table,array('conversation_id'=>$conversation_id),array('%d'));
                }
                $wpdb->delete($wpdb->prefix.'hccs_internal_conversations',array('conversation_id'=>$conversation_id),array('%d'));
            }
            foreach (array($owner_id,$agent_one,$agent_two,$agent_three,$agent_four,$agent_five) as $user_id) {
                if ($user_id) wp_delete_user($user_id);
            }
            wp_set_current_user(0);
        }
    }


    public function test_team_replies_reactions_pins_presence_typing_and_read_receipts(): void {
        global $wpdb;
        $agent_role = get_role('hc_support_agent');
        if (!$agent_role) {
            add_role('hc_support_agent', 'HelpCenter Support Agent', array('hc_agent_portal_access'=>true));
        } else {
            $agent_role->add_cap('hc_agent_portal_access');
        }
        $owner_id = self::factory()->user->create(array('role'=>'administrator'));
        $agent_id = self::factory()->user->create(array('role'=>'hc_support_agent'));
        $conversation_id = 0;
        $first_message_id = 0;
        $reply_message_id = 0;
        $session_key = wp_generate_uuid4();

        try {
            wp_set_current_user($owner_id);
            $created = HCCS_Internal_Messaging::create_group(
                $owner_id,
                'Message tools ' . strtolower(wp_generate_password(8,false,false)),
                array($agent_id)
            );
            $this->assertNotWPError($created);
            $conversation_id = (int)$created;

            $first = HCCS_Internal_Messaging::send($conversation_id,$owner_id,'Original Team message');
            $this->assertNotWPError($first);
            $first_message_id = (int)$first;

            $reaction = HCCS_Internal_Messaging::toggle_reaction($conversation_id,$first_message_id,$agent_id,'👍');
            $this->assertNotWPError($reaction);
            $this->assertCount(1,$reaction);
            $this->assertSame('👍',$reaction[0]['emoji']);
            $this->assertSame(1,(int)$reaction[0]['reaction_count']);

            $pins = HCCS_Internal_Messaging::set_pin($conversation_id,$first_message_id,$agent_id,true);
            $this->assertNotWPError($pins);
            $this->assertCount(1,$pins);
            $this->assertSame($first_message_id,(int)$pins[0]['message_id']);

            $reply = HCCS_Internal_Messaging::send($conversation_id,$agent_id,'A threaded reply',array(),$first_message_id);
            $this->assertNotWPError($reply);
            $reply_message_id = (int)$reply;

            $history = HCCS_Internal_Messaging::messages_for_user($conversation_id,$owner_id);
            $this->assertNotWPError($history);
            $agent_history = HCCS_Internal_Messaging::messages_for_user($conversation_id,$agent_id);
            $this->assertNotWPError($agent_history);
            $this->assertSame($first_message_id,(int)$history[0]['message_id']);
            $this->assertSame(1,(int)$history[0]['reply_count']);
            $this->assertTrue((bool)$history[0]['is_pinned']);
            $this->assertSame('👍',$history[0]['reactions'][0]['emoji']);
            $this->assertSame($first_message_id,(int)$history[1]['parent_message_id']);

            $this->assertTrue(HCCS_Internal_Messaging::presence_heartbeat($agent_id,$session_key,'online'));
            $this->assertTrue(HCCS_Internal_Messaging::set_typing($conversation_id,$agent_id,$session_key,true));
            $state = HCCS_Internal_Messaging::realtime_state($conversation_id,$owner_id);
            $this->assertNotWPError($state);
            $this->assertNotEmpty($state['presence']);
            $this->assertNotEmpty($state['typing']);
            $this->assertNotEmpty($state['pins']);

            $receipts = array_values(array_filter($state['read_receipts'],static function($row) use ($first_message_id) {
                return (int)$row['message_id']===$first_message_id;
            }));
            $this->assertCount(1,$receipts);
            $this->assertStringContainsString((string)get_userdata($agent_id)->display_name,(string)$receipts[0]['read_by']);

            $this->assertTrue(HCCS_Internal_Messaging::edit_message($conversation_id,$reply_message_id,$agent_id,'Edited threaded reply'));
            $edited = $wpdb->get_row($wpdb->prepare(
                "SELECT message_body,edited_at FROM {$wpdb->prefix}hccs_internal_messages WHERE message_id=%d",
                $reply_message_id
            ),ARRAY_A);
            $this->assertSame('Edited threaded reply',$edited['message_body']);
            $this->assertNotEmpty($edited['edited_at']);

            $this->assertTrue(HCCS_Internal_Messaging::set_typing($conversation_id,$agent_id,$session_key,false));
            $unpinned = HCCS_Internal_Messaging::set_pin($conversation_id,$first_message_id,$agent_id,false);
            $this->assertNotWPError($unpinned);
            $this->assertCount(0,$unpinned);
        } finally {
            wp_set_current_user(0);
            if ($agent_id) $wpdb->delete($wpdb->prefix.'hccs_internal_presence',array('user_id'=>$agent_id),array('%d'));
            if ($conversation_id) {
                foreach (array('hccs_internal_notifications','hccs_internal_reactions','hccs_internal_pins','hccs_internal_saved_conversations','hccs_internal_conversation_preferences','hccs_internal_typing','hccs_internal_messages','hccs_internal_participants') as $table) {
                    $wpdb->delete($wpdb->prefix.$table,array('conversation_id'=>$conversation_id),array('%d'));
                }
                $wpdb->delete($wpdb->prefix.'hccs_internal_conversations',array('conversation_id'=>$conversation_id),array('%d'));
            }
            if ($owner_id) wp_delete_user($owner_id);
            if ($agent_id) wp_delete_user($agent_id);
        }
    }

    public function test_installer_creates_core_tables(): void {
        global $wpdb;
        foreach (array('inboxes','threads','messages','inbound_events','audit','routes') as $suffix) {
            $table = $wpdb->prefix . 'hccs_' . $suffix;
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            $this->assertSame($table, $found, 'Expected table ' . $table . ' to exist');
        }
        $this->assertSame(HCCS_Installer::DB_VERSION, get_option('hccs_db_version'));
        $message_columns = $wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}hccs_messages", 0);
        $this->assertContains('recipient_details_json', $message_columns);
        $this->assertContains('client_message_id', $message_columns);
    }

    public function test_inbound_hmac_accepts_exact_signed_body_and_rejects_tampering(): void {
        $timestamp = (string) time();
        $body = wp_json_encode(array('raw_mime' => base64_encode("From: sender@example.net\r\nTo: inbox@example.com\r\nSubject: test\r\n\r\nhello")));
        $request = new WP_REST_Request('POST', '/hccs/v1/inbound');
        $request->set_body($body);
        $request->set_header('x-hccs-timestamp', $timestamp);
        $request->set_header('x-hccs-signature', 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, HCCS_INBOUND_WEBHOOK_SECRET));
        $this->assertTrue(HCCS_Inbound::authenticate($request));

        $tampered = new WP_REST_Request('POST', '/hccs/v1/inbound');
        $tampered->set_body($body . ' ');
        $tampered->set_header('x-hccs-timestamp', $timestamp);
        $tampered->set_header('x-hccs-signature', 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, HCCS_INBOUND_WEBHOOK_SECRET));
        $this->assertFalse(HCCS_Inbound::authenticate($tampered));
    }

    public function test_invalid_inbound_payload_is_rejected_and_logged(): void {
        global $wpdb;
        $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}hccs_inbound_events");
        $request = new WP_REST_Request('POST', '/hccs/v1/inbound');
        $request->set_body(wp_json_encode(array('not_raw_mime' => 'invalid')));
        $response = HCCS_Inbound::receive($request);

        $this->assertWPError($response);
        $this->assertSame('hccs_inbound_payload', $response->get_error_code());
        $row = $wpdb->get_row(
            "SELECT stage, outcome, reason_code FROM {$wpdb->prefix}hccs_inbound_events ORDER BY inbound_event_id DESC LIMIT 1",
            ARRAY_A
        );
        $this->assertNotEmpty($row);
        $this->assertSame('request', $row['stage']);
        $this->assertSame('rejected', $row['outcome']);
        $this->assertSame('invalid_payload', $row['reason_code']);
        $this->assertSame($before + 1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}hccs_inbound_events"));
    }

    public function test_inbound_event_expiry_preview_counts_database_rows(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_inbound_events';
        $fixture_reason = 'integration_' . strtolower(wp_generate_password(12, false, false));
        $wpdb->insert($table, array(
            'request_id' => wp_generate_uuid4(),
            'stage' => 'test',
            'outcome' => 'rejected',
            'reason_code' => $fixture_reason,
            'detail_message' => 'test fixture',
            'created_at' => gmdate('Y-m-d H:i:s', time() - (40 * DAY_IN_SECONDS)),
        ));
        $wpdb->insert($table, array(
            'request_id' => wp_generate_uuid4(),
            'stage' => 'test',
            'outcome' => 'accepted',
            'reason_code' => 'integration_recent',
            'detail_message' => 'recent fixture',
            'created_at' => current_time('mysql', true),
        ));

        $reflection = new ReflectionClass('HCCS_Retention_Admin');
        $method = $reflection->getMethod('count_expired');
        $method->setAccessible(true);
        $count = $method->invoke(null, $table, 'reason_code=%s', array($fixture_reason), gmdate('Y-m-d H:i:s', time() - (30 * DAY_IN_SECONDS)));
        $this->assertSame(1, $count);
        $wpdb->delete($table, array('reason_code' => $fixture_reason), array('%s'));
    }

    public function test_inbound_mime_is_persisted_and_duplicate_message_id_is_idempotent(): void {
        global $wpdb;
        $address = 'inbound-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
        $provider_id = '<' . wp_generate_uuid4() . '@example.net>';
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'display_name' => 'Inbound integration test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];

        // The original To header may differ from the SMTP envelope recipient
        // when an alias or forwarding address delivers the message to this inbox.
        $raw_mime = "From: Test Customer <customer@example.org>\r\n"
            . "To: original-recipient@example.org\r\n"
            . "Message-ID: {$provider_id}\r\n"
            . "Subject: Inbound integration test\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "Please help with my order.";
        $request = new WP_REST_Request('POST', '/hccs/v1/inbound');
        $request->set_body(wp_json_encode(array('raw_mime' => base64_encode($raw_mime), 'envelope_recipient' => $address)));

        try {
            $first = HCCS_Inbound::receive($request);
            $this->assertInstanceOf(WP_REST_Response::class, $first);
            $this->assertSame(201, $first->get_status());
            $first_data = $first->get_data();
            $this->assertFalse($first_data['duplicate']);
            $this->assertTrue($first_data['new_thread']);
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_messages WHERE provider_message_id=%s",
                $provider_id
            )));

            $second = HCCS_Inbound::receive($request);
            $this->assertInstanceOf(WP_REST_Response::class, $second);
            $this->assertSame(200, $second->get_status());
            $second_data = $second->get_data();
            $this->assertTrue($second_data['duplicate']);
            $this->assertSame($first_data['message_id'], $second_data['message_id']);
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_messages WHERE provider_message_id=%s",
                $provider_id
            )));
        } finally {
            $message_ids = $wpdb->get_col($wpdb->prepare(
                "SELECT message_id FROM {$wpdb->prefix}hccs_messages WHERE provider_message_id=%s",
                $provider_id
            ));
            if ($message_ids) {
                $ids = implode(',', array_map('absint', $message_ids));
                $thread_ids = $wpdb->get_col("SELECT DISTINCT thread_id FROM {$wpdb->prefix}hccs_messages WHERE message_id IN ({$ids})");
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('provider_message_id' => $provider_id), array('%s'));
                foreach ($thread_ids as $thread_id) {
                    $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => (int) $thread_id), array('%d'));
                }
            }
            $wpdb->delete($wpdb->prefix . 'hccs_inbound_events', array('provider_message_id' => $provider_id), array('%s'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
        }
    }

    public function test_inbound_without_provider_message_id_uses_stable_content_fingerprint_for_retries(): void {
        global $wpdb;
        $address = 'fingerprint-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
        $raw_mime = "From: Fingerprint Customer <fingerprint-customer@example.org>\r\n"
            . "To: {$address}\r\n"
            . "Subject: Missing provider Message-ID\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "This message intentionally has no Message-ID header.";
        $fingerprint_id = '<' . hash('sha256', $raw_mime) . '@hccs.local>';
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'display_name' => 'Inbound fingerprint test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $request = new WP_REST_Request('POST', '/hccs/v1/inbound');
        $request->set_body(wp_json_encode(array(
            'raw_mime' => base64_encode($raw_mime),
            'envelope_recipient' => $address,
        )));

        try {
            $first = HCCS_Inbound::receive($request);
            $this->assertInstanceOf(WP_REST_Response::class, $first);
            $this->assertSame(201, $first->get_status());
            $this->assertFalse($first->get_data()['duplicate']);

            $retry = HCCS_Inbound::receive($request);
            $this->assertInstanceOf(WP_REST_Response::class, $retry);
            $this->assertSame(200, $retry->get_status());
            $this->assertTrue($retry->get_data()['duplicate']);
            $this->assertSame($first->get_data()['message_id'], $retry->get_data()['message_id']);

            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_messages WHERE provider_message_id=%s",
                $fingerprint_id
            )));
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT thread_id) FROM {$wpdb->prefix}hccs_messages WHERE provider_message_id=%s",
                $fingerprint_id
            )));
        } finally {
            $message = $wpdb->get_row($wpdb->prepare(
                "SELECT message_id, thread_id FROM {$wpdb->prefix}hccs_messages WHERE provider_message_id=%s",
                $fingerprint_id
            ), ARRAY_A);
            if ($message) {
                $wpdb->delete($wpdb->prefix . 'hccs_attachments', array('message_id' => (int) $message['message_id']), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => (int) $message['message_id']), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => (int) $message['thread_id']), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_inbound_events', array('provider_message_id' => $fingerprint_id), array('%s'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
        }
    }

    public function test_inbound_reply_uses_message_references_to_reuse_customer_thread(): void {
        global $wpdb;
        $address = 'thread-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
        $first_provider_id = '<' . wp_generate_uuid4() . '@example.net>';
        $reply_provider_id = '<' . wp_generate_uuid4() . '@example.net>';
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'display_name' => 'Inbound threading integration test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];

        $first_raw = "From: Test Customer <customer@example.org>\r\n"
            . "To: {$address}\r\n"
            . "Message-ID: {$first_provider_id}\r\n"
            . "Subject: Order support question\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "I need help with my order.";
        $first_request = new WP_REST_Request('POST', '/hccs/v1/inbound');
        $first_request->set_body(wp_json_encode(array('raw_mime' => base64_encode($first_raw))));

        $reply_raw = "From: Test Customer <customer@example.org>\r\n"
            . "To: {$address}\r\n"
            . "Message-ID: {$reply_provider_id}\r\n"
            . "In-Reply-To: {$first_provider_id}\r\n"
            . "References: {$first_provider_id}\r\n"
            . "Subject: Re: Order support question\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "Here is the order number.";
        $reply_request = new WP_REST_Request('POST', '/hccs/v1/inbound');
        $reply_request->set_body(wp_json_encode(array('raw_mime' => base64_encode($reply_raw))));

        try {
            $first = HCCS_Inbound::receive($first_request);
            $this->assertInstanceOf(WP_REST_Response::class, $first);
            $this->assertSame(201, $first->get_status());
            $first_data = $first->get_data();
            $this->assertTrue($first_data['new_thread']);

            $reply = HCCS_Inbound::receive($reply_request);
            $this->assertInstanceOf(WP_REST_Response::class, $reply);
            $this->assertSame(201, $reply->get_status());
            $reply_data = $reply->get_data();
            $this->assertFalse($reply_data['duplicate']);
            $this->assertFalse($reply_data['new_thread']);
            $this->assertSame($first_data['thread_id'], $reply_data['thread_id']);

            $this->assertSame(2, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_messages WHERE thread_id=%d AND direction='inbound'",
                (int) $first_data['thread_id']
            )));
        } finally {
            $provider_ids = array($first_provider_id, $reply_provider_id);
            $placeholders = implode(',', array_fill(0, count($provider_ids), '%s'));
            $message_ids = $wpdb->get_col($wpdb->prepare(
                "SELECT message_id FROM {$wpdb->prefix}hccs_messages WHERE provider_message_id IN ({$placeholders})",
                ...$provider_ids
            ));
            if ($message_ids) {
                $ids = implode(',', array_map('absint', $message_ids));
                $thread_ids = $wpdb->get_col("SELECT DISTINCT thread_id FROM {$wpdb->prefix}hccs_messages WHERE message_id IN ({$ids})");
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('provider_message_id' => $first_provider_id), array('%s'));
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('provider_message_id' => $reply_provider_id), array('%s'));
                foreach ($thread_ids as $thread_id) {
                    $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => (int) $thread_id), array('%d'));
                }
            }
            $wpdb->delete($wpdb->prefix . 'hccs_inbound_events', array('provider_message_id' => $first_provider_id), array('%s'));
            $wpdb->delete($wpdb->prefix . 'hccs_inbound_events', array('provider_message_id' => $reply_provider_id), array('%s'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
        }
    }

    public function test_inbound_attachment_metadata_failure_rolls_back_rows_and_encrypted_files(): void {
        global $wpdb;
        $address = 'attachment-failure-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
        $provider_id = '<' . wp_generate_uuid4() . '@example.net>';
        $boundary = 'hccs-' . wp_generate_password(18, false, false);
        $raw = "From: Test Customer <customer@example.org>\r\n"
            . "To: {$address}\r\n"
            . "Message-ID: {$provider_id}\r\n"
            . "Subject: Attachment rollback test\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
            . "Please review the attached file.\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: application/pdf; name=\"rollback.pdf\"\r\n"
            . "Content-Disposition: attachment; filename=\"rollback.pdf\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . base64_encode("%PDF-1.4\\nrollback test") . "\r\n"
            . "--{$boundary}--\r\n";
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'display_name' => 'Attachment rollback test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $upload = wp_upload_dir();
        $private_dir = trailingslashit($upload['basedir']) . 'hccs-private';
        $before_files = glob($private_dir . '/*.enc') ?: array();
        $request = new WP_REST_Request('POST', '/hccs/v1/inbound');
        $request->set_body(wp_json_encode(array('raw_mime' => base64_encode($raw))));
        $force_attachment_insert_failure = static function ($sql) use ($wpdb) {
            if (stripos($sql, 'INSERT INTO') === 0 && stripos($sql, $wpdb->prefix . 'hccs_attachments') !== false) {
                return 'INSERT INTO hccs_forced_attachment_failure (invalid_column) VALUES (1)';
            }
            return $sql;
        };

        try {
            add_filter('query', $force_attachment_insert_failure, 999);
            $response = HCCS_Inbound::receive($request);
            remove_filter('query', $force_attachment_insert_failure, 999);
            $this->assertWPError($response);
            $this->assertSame('hccs_inbound_attachment', $response->get_error_code());
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_messages WHERE provider_message_id=%s", $provider_id
            )));
            $this->assertSame(array_values($before_files), array_values(glob($private_dir . '/*.enc') ?: array()), 'Failed metadata persistence must remove the encrypted object.');
        } finally {
            remove_filter('query', $force_attachment_insert_failure, 999);
            $wpdb->delete($wpdb->prefix . 'hccs_inbound_events', array('provider_message_id' => $provider_id), array('%s'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
        }
    }

    public function test_inbound_attachment_is_encrypted_and_waits_for_scan(): void {
        global $wpdb;
        $address = 'attachment-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
        $provider_id = '<' . wp_generate_uuid4() . '@example.net>';
        $plain_attachment = "%PDF-1.4\nHCCS private attachment test\n";
        $boundary = 'hccs-' . wp_generate_password(18, false, false);
        $raw = "From: Test Customer <customer@example.org>\r\n"
            . "To: {$address}\r\n"
            . "Message-ID: {$provider_id}\r\n"
            . "Subject: Invoice attachment test\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "Please review the attached invoice.\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: application/pdf; name=\"invoice.pdf\"\r\n"
            . "Content-Disposition: attachment; filename=\"invoice.pdf\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . base64_encode($plain_attachment) . "\r\n"
            . "--{$boundary}--\r\n";
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'display_name' => 'Inbound attachment integration test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $request = new WP_REST_Request('POST', '/hccs/v1/inbound');
        $request->set_body(wp_json_encode(array('raw_mime' => base64_encode($raw))));

        $stored_path = '';
        $failing_scanner = $healthy_scanner = $quarantine_scanner = null;
        try {
            $response = HCCS_Inbound::receive($request);
            $this->assertInstanceOf(WP_REST_Response::class, $response);
            $this->assertSame(201, $response->get_status());
            $data = $response->get_data();
            $this->assertSame(1, $data['attachment_count']);

            $attachment = $wpdb->get_row($wpdb->prepare(
                "SELECT attachment_id,object_key,file_name,file_size,scan_status FROM {$wpdb->prefix}hccs_attachments WHERE message_id=%d",
                (int) $data['message_id']
            ), ARRAY_A);
            $this->assertIsArray($attachment);
            $this->assertSame('pending', $attachment['scan_status']);
            $this->assertSame('invoice.pdf', $attachment['file_name']);
            $this->assertSame(strlen($plain_attachment), (int) $attachment['file_size']);
            $this->assertMatchesRegularExpression('/^local:enc1:[a-f0-9]{32}\.enc$/', $attachment['object_key']);

            $upload = wp_upload_dir();
            $stored_path = trailingslashit($upload['basedir']) . 'hccs-private/' . substr((string) $attachment['object_key'], strlen('local:enc1:'));
            $encrypted = file_get_contents($stored_path);
            $this->assertIsString($encrypted);
            $this->assertStringStartsWith('HCCS1', $encrypted);
            $this->assertStringNotContainsString($plain_attachment, $encrypted);
            $this->assertTrue(HCCS_Attachments::claim_for_scan((int) $attachment['attachment_id'], 'customer'));
            $this->assertFalse(HCCS_Attachments::claim_for_scan((int) $attachment['attachment_id'], 'customer'), 'A second worker must not claim an active scan lease.');
            $this->assertTrue(HCCS_Attachments::finish_scan((int) $attachment['attachment_id'], 'customer', 'pending', 'lease_test'));

            // A scanner exception must release its lease, retain pending state,
            // and schedule a bounded retry rather than accidentally clearing the file.
            wp_clear_scheduled_hook('hccs_scan_pending_attachments');
            $failing_scanner = static function () {
                throw new RuntimeException('Simulated scanner outage');
            };
            add_filter('hccs_scan_attachment', $failing_scanner, 99, 3);
            HCCS_Scanner::process_batch();
            remove_filter('hccs_scan_attachment', $failing_scanner, 99);
            $retry_state = $wpdb->get_row($wpdb->prepare(
                "SELECT scan_status,scan_attempts,scan_started_at,scan_last_error FROM {$wpdb->prefix}hccs_attachments WHERE attachment_id=%d",
                (int) $attachment['attachment_id']
            ), ARRAY_A);
            $this->assertSame('pending', $retry_state['scan_status']);
            $this->assertSame(2, (int) $retry_state['scan_attempts']);
            $this->assertNull($retry_state['scan_started_at']);
            $this->assertSame('scanner_exception', $retry_state['scan_last_error']);
            $this->assertNotFalse(wp_next_scheduled('hccs_scan_pending_attachments'));

            // A subsequent healthy scanner can claim and clear the same item.
            wp_clear_scheduled_hook('hccs_scan_pending_attachments');
            $healthy_scanner = static function () {
                return 'clean';
            };
            add_filter('hccs_scan_attachment', $healthy_scanner, 99, 3);
            HCCS_Scanner::process_batch();
            remove_filter('hccs_scan_attachment', $healthy_scanner, 99);
            $clean_state = $wpdb->get_row($wpdb->prepare(
                "SELECT scan_status,scan_attempts,scan_started_at,scan_last_error FROM {$wpdb->prefix}hccs_attachments WHERE attachment_id=%d",
                (int) $attachment['attachment_id']
            ), ARRAY_A);
            $this->assertSame('clean', $clean_state['scan_status']);
            $this->assertSame(3, (int) $clean_state['scan_attempts']);
            $this->assertNull($clean_state['scan_started_at']);
            $this->assertSame('', $clean_state['scan_last_error']);

            // Quarantine is terminal for ordinary downloads; a rescan request
            // resets the retry budget but never makes the object downloadable.
            $this->assertTrue(HCCS_Scanner::request_rescan((int) $attachment['attachment_id'], 'customer'));
            wp_clear_scheduled_hook('hccs_scan_pending_attachments');
            $quarantine_scanner = static function () {
                return 'quarantined';
            };
            add_filter('hccs_scan_attachment', $quarantine_scanner, 99, 3);
            HCCS_Scanner::process_batch();
            remove_filter('hccs_scan_attachment', $quarantine_scanner, 99);
            $quarantined_state = $wpdb->get_row($wpdb->prepare(
                "SELECT scan_status FROM {$wpdb->prefix}hccs_attachments WHERE attachment_id=%d",
                (int) $attachment['attachment_id']
            ), ARRAY_A);
            $this->assertSame('quarantined', $quarantined_state['scan_status']);
            $download_request = new WP_REST_Request('GET', '/hccs/v1/agent/attachments/' . (int) $attachment['attachment_id']);
            $download_request['attachment_id'] = (int) $attachment['attachment_id'];
            $download_result = HCCS_Attachments::download($download_request);
            $this->assertWPError($download_result);
            $this->assertSame('hccs_attachment_not_cleared', $download_result->get_error_code());
            $this->assertSame(423, $download_result->get_error_data()['status']);
            wp_clear_scheduled_hook('hccs_scan_pending_attachments');
        } finally {
            wp_clear_scheduled_hook('hccs_scan_pending_attachments');
            wp_clear_scheduled_hook('hccs_scan_stale_recovery');
            if (is_callable($failing_scanner)) remove_filter('hccs_scan_attachment', $failing_scanner, 99);
            if (is_callable($healthy_scanner)) remove_filter('hccs_scan_attachment', $healthy_scanner, 99);
            if (is_callable($quarantine_scanner)) remove_filter('hccs_scan_attachment', $quarantine_scanner, 99);
            $message_id = (int) ($data['message_id'] ?? 0);
            if ($message_id) {
                $attachment_rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT attachment_id,object_key FROM {$wpdb->prefix}hccs_attachments WHERE message_id=%d",
                    $message_id
                ), ARRAY_A);
                foreach ($attachment_rows as $row) {
                    $object = (string) $row['object_key'];
                    if (preg_match('/^local:enc1:([a-f0-9]{32}\.enc)$/', $object, $match)) {
                        $upload = wp_upload_dir();
                        $path = trailingslashit($upload['basedir']) . 'hccs-private/' . $match[1];
                        if (is_file($path)) wp_delete_file($path);
                    }
                    $wpdb->delete($wpdb->prefix . 'hccs_attachments', array('attachment_id' => (int) $row['attachment_id']), array('%d'));
                }
                $thread_id = (int) ($data['thread_id'] ?? 0);
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $message_id), array('%d'));
                if ($thread_id) $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            } elseif ($stored_path !== '' && is_file($stored_path)) {
                wp_delete_file($stored_path);
            }
            $wpdb->delete($wpdb->prefix . 'hccs_inbound_events', array('provider_message_id' => $provider_id), array('%s'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
        }
    }

    public function test_manual_delivery_retry_rolls_back_when_message_state_update_fails(): void {
        global $wpdb;
        $now = current_time('mysql', true);
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => 'retry-' . strtolower(wp_generate_password(10, false, false)) . '@example.net',
            'display_name' => 'Manual retry transaction test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
            'customer_email' => 'retry-customer@example.org',
            'customer_name' => 'Retry test',
            'subject' => 'Manual retry atomicity',
            'inbox_id' => $inbox_id,
            'status' => 'open',
            'priority' => 'normal',
            'last_message_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        $thread_id = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'hccs_messages', array(
            'thread_id' => $thread_id,
            'sender_email' => 'support@example.net',
            'recipient_email' => 'retry-customer@example.org',
            'subject' => 'Manual retry atomicity',
            'text_body' => 'Test body',
            'direction' => 'outbound',
            'visibility' => 'customer',
            'delivery_status' => 'failed',
            'provider_delivery_status' => 'unknown',
            'created_at' => $now,
        ));
        $message_id = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'hccs_outbox', array(
            'event_key' => 'manual-retry-' . wp_generate_uuid4(),
            'event_type' => 'email.send',
            'aggregate_type' => 'message',
            'aggregate_id' => $message_id,
            'payload' => wp_json_encode(array('message_id' => $message_id)),
            'status' => 'failed',
            'attempts' => 5,
            'available_at' => $now,
            'locked_at' => null,
            'lock_token' => '',
            'created_at' => $now,
        ));
        $outbox_id = (int) $wpdb->insert_id;
        $retry = new ReflectionMethod(HCCS_Admin::class, 'retry_delivery_record');
        $retry->setAccessible(true);
        try {
            $fail_message_update = static function ($sql) use ($wpdb) {
                if (stripos($sql, 'UPDATE') === 0 && stripos($sql, $wpdb->prefix . 'hccs_messages') !== false) {
                    return 'UPDATE hccs_forced_manual_retry_failure SET delivery_status=\'queued\'';
                }
                return $sql;
            };
            add_filter('query', $fail_message_update, 999);
            $failed = $retry->invoke(null, $outbox_id);
            remove_filter('query', $fail_message_update, 999);
            $this->assertSame('error', $failed);
            $outbox_state = $wpdb->get_var($wpdb->prepare(
                "SELECT status FROM {$wpdb->prefix}hccs_outbox WHERE outbox_id=%d",
                $outbox_id
            ));
            $message_state = $wpdb->get_var($wpdb->prepare(
                "SELECT delivery_status FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ));
            $this->assertSame('failed', $outbox_state);
            $this->assertSame('failed', $message_state);

            $retried = $retry->invoke(null, $outbox_id);
            $this->assertSame('queued', $retried);
            $outbox_state = $wpdb->get_row($wpdb->prepare(
                "SELECT status,attempts,lock_token FROM {$wpdb->prefix}hccs_outbox WHERE outbox_id=%d",
                $outbox_id
            ), ARRAY_A);
            $message_state = $wpdb->get_var($wpdb->prepare(
                "SELECT delivery_status FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ));
            $this->assertSame('pending', $outbox_state['status']);
            $this->assertSame('0', (string) $outbox_state['attempts']);
            $this->assertSame('', $outbox_state['lock_token']);
            $this->assertSame('queued', $message_state);
        } finally {
            if (isset($fail_message_update)) { remove_filter('query', $fail_message_update, 999); }
            $wpdb->delete($wpdb->prefix . 'hccs_outbox', array('outbox_id' => $outbox_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $message_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
        }
    }

    public function test_stale_outbox_lease_at_attempt_limit_is_failed_instead_of_retried_forever(): void {
        global $wpdb;
        $now = current_time('mysql', true);
        $event_key = 'outbound-exhausted-lease-' . wp_generate_uuid4();
        $wpdb->insert($wpdb->prefix . 'hccs_outbox', array(
            'event_key' => $event_key,
            'event_type' => 'test.noop',
            'aggregate_type' => 'test',
            'aggregate_id' => 1,
            'payload' => wp_json_encode(array()),
            'status' => 'processing',
            'attempts' => 8,
            'available_at' => $now,
            'locked_at' => gmdate('Y-m-d H:i:s', time() - 1200),
            'lock_token' => str_repeat('a', 64),
            'created_at' => $now,
        ));
        $outbox_id = (int) $wpdb->insert_id;
        $claim = new ReflectionMethod(HCCS_Outbound::class, 'claim_next');
        $claim->setAccessible(true);
        try {
            $this->assertNull($claim->invoke(null));
            $state = $wpdb->get_row($wpdb->prepare(
                "SELECT status,locked_at,lock_token,attempts FROM {$wpdb->prefix}hccs_outbox WHERE outbox_id=%d",
                $outbox_id
            ), ARRAY_A);
            $this->assertSame('failed', $state['status']);
            $this->assertNull($state['locked_at']);
            $this->assertSame('', $state['lock_token']);
            $this->assertSame('8', (string) $state['attempts']);
        } finally {
            $wpdb->delete($wpdb->prefix . 'hccs_outbox', array('outbox_id' => $outbox_id), array('%d'));
        }
    }

    public function test_outbound_outbox_claim_is_fenced_by_worker_token(): void {
        global $wpdb;
        $now = current_time('mysql', true);
        $event_key = 'outbound-lease-test-' . wp_generate_uuid4();
        $wpdb->insert($wpdb->prefix . 'hccs_outbox', array(
            'event_key' => $event_key,
            'event_type' => 'test.noop',
            'aggregate_type' => 'test',
            'aggregate_id' => 1,
            'payload' => wp_json_encode(array()),
            'status' => 'processing',
            'attempts' => 0,
            'available_at' => $now,
            'locked_at' => gmdate('Y-m-d H:i:s', time() - 1200),
            'lock_token' => str_repeat('a', 64),
            'created_at' => $now,
        ));
        $outbox_id = (int) $wpdb->insert_id;
        $claim = new ReflectionMethod(HCCS_Outbound::class, 'claim_next');
        $claim->setAccessible(true);
        $claimed = null;
        try {
            $claimed = $claim->invoke(null);
            $this->assertIsArray($claimed);
            $this->assertSame($outbox_id, (int) $claimed['outbox_id']);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $claimed['lock_token']);

            $owns = new ReflectionMethod(HCCS_Outbound::class, 'owns_lease');
            $owns->setAccessible(true);
            $this->assertTrue($owns->invoke(null, $claimed));

            // Simulate a lease being replaced after the original worker stalled.
            $replacement_token = str_repeat('b', 64);
            $wpdb->update($wpdb->prefix . 'hccs_outbox', array(
                'lock_token' => $replacement_token,
            ), array('outbox_id' => $outbox_id), array('%s'), array('%d'));
            $this->assertFalse($owns->invoke(null, $claimed));

            $fail = new ReflectionMethod(HCCS_Outbound::class, 'fail_event');
            $fail->setAccessible(true);
            $fail->invoke(null, $claimed, 'stale worker failure', false);

            $current = $wpdb->get_row($wpdb->prepare(
                "SELECT status,lock_token FROM {$wpdb->prefix}hccs_outbox WHERE outbox_id=%d",
                $outbox_id
            ), ARRAY_A);
            $this->assertSame('processing', $current['status']);
            $this->assertSame($replacement_token, $current['lock_token']);
        } finally {
            $wpdb->delete($wpdb->prefix . 'hccs_outbox', array('outbox_id' => $outbox_id), array('%d'));
        }
    }

    public function test_delayed_processed_webhook_does_not_downgrade_delivery_state(): void {
        global $wpdb;
        $now = current_time('mysql', true);
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => 'webhook-' . strtolower(wp_generate_password(10, false, false)) . '@example.net',
            'display_name' => 'Webhook precedence test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
            'customer_email' => 'customer@example.org',
            'customer_name' => 'Webhook test',
            'subject' => 'Delivery precedence',
            'inbox_id' => $inbox_id,
            'status' => 'open',
            'priority' => 'normal',
            'last_message_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        $thread_id = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'hccs_messages', array(
            'thread_id' => $thread_id,
            'provider_email_id' => 'smtp2go-test-' . wp_generate_uuid4(),
            'sender_email' => 'support@example.net',
            'recipient_email' => 'customer@example.org',
            'subject' => 'Delivery precedence',
            'text_body' => 'Test message',
            'direction' => 'outbound',
            'visibility' => 'customer',
            'delivery_status' => 'sent',
            'provider_delivery_status' => 'unknown',
            'created_at' => $now,
        ));
        $message_id = (int) $wpdb->insert_id;
        $provider_email_id = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT provider_email_id FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
            $message_id
        ));
        try {
            $rollback_event_id = 'evt-webhook-rollback-' . wp_generate_uuid4();
            $rollback_request = new WP_REST_Request('POST', '/hccs/v1/webhooks/smtp2go');
            $rollback_request->set_header('content-type', 'application/json');
            $rollback_request->set_body(wp_json_encode(array(
                'event' => 'delivered',
                'id' => $rollback_event_id,
                'email_id' => $provider_email_id,
                'rcpt' => 'customer@example.org',
                'message' => 'Force state update rollback',
                'time' => gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + 500),
            )));
            $fail_webhook_state_update = static function ($sql) use ($wpdb) {
                if (stripos(ltrim($sql), 'UPDATE') === 0
                    && stripos($sql, $wpdb->prefix . 'hccs_messages') !== false
                    && stripos($sql, 'delivery_status') !== false
                    && stripos($sql, 'provider_delivery_status') !== false) {
                    return "UPDATE hccs_forced_webhook_state_failure SET delivery_status='delivered'";
                }
                return $sql;
            };
            add_filter('query', $fail_webhook_state_update, 999);
            $rollback_response = HCCS_Delivery_Webhook::receive($rollback_request);
            remove_filter('query', $fail_webhook_state_update, 999);
            $this->assertSame(500, $rollback_response->get_status());
            $rolled_back_event = $wpdb->get_var($wpdb->prepare(
                "SELECT delivery_event_id FROM {$wpdb->prefix}hccs_delivery_events WHERE provider_event_id=%s",
                $rollback_event_id
            ));
            $this->assertNull($rolled_back_event);
            $before_provider_events = $wpdb->get_var($wpdb->prepare(
                "SELECT delivery_status FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ));
            $this->assertSame('sent', $before_provider_events);

            $processed = new WP_REST_Request('POST', '/hccs/v1/webhooks/smtp2go');
            $processed->set_header('content-type', 'application/json');
            $processed->set_body(wp_json_encode(array(
                'event' => 'processed',
                'id' => 'evt-processed-' . wp_generate_uuid4(),
                'email_id' => $provider_email_id,
                'rcpt' => 'customer@example.org',
                'message' => 'Processed event',
            )));
            $response = HCCS_Delivery_Webhook::receive($processed);
            $this->assertSame(200, $response->get_status());
            $state = $wpdb->get_row($wpdb->prepare(
                "SELECT delivery_status,provider_delivery_status FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ), ARRAY_A);
            $this->assertSame('sent', $state['delivery_status']);
            $this->assertSame('unknown', $state['provider_delivery_status']);

            $delivered = new WP_REST_Request('POST', '/hccs/v1/webhooks/smtp2go');
            $delivered->set_header('content-type', 'application/json');
            $delivered->set_body(wp_json_encode(array(
                'event' => 'delivered',
                'id' => 'evt-delivered-' . wp_generate_uuid4(),
                'email_id' => $provider_email_id,
                'rcpt' => 'customer@example.org',
                'message' => 'Delivered event',
                'time' => gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + 600),
            )));
            HCCS_Delivery_Webhook::receive($delivered);

            $late_processed = new WP_REST_Request('POST', '/hccs/v1/webhooks/smtp2go');
            $late_processed->set_header('content-type', 'application/json');
            $late_processed->set_body(wp_json_encode(array(
                'event' => 'processed',
                'id' => 'evt-late-processed-' . wp_generate_uuid4(),
                'email_id' => $provider_email_id,
                'rcpt' => 'customer@example.org',
                'message' => 'Delayed processed event',
                'time' => gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + 300),
            )));
            HCCS_Delivery_Webhook::receive($late_processed);

            // A bounce delivered after the delivered webhook but carrying an
            // older provider timestamp must not downgrade the message.
            $late_bounce = new WP_REST_Request('POST', '/hccs/v1/webhooks/smtp2go');
            $late_bounce->set_header('content-type', 'application/json');
            $late_bounce->set_body(wp_json_encode(array(
                'event' => 'bounce',
                'id' => 'evt-old-bounce-' . wp_generate_uuid4(),
                'email_id' => $provider_email_id,
                'rcpt' => 'customer@example.org',
                'message' => 'Older bounce event',
                'time' => gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + 100),
            )));
            HCCS_Delivery_Webhook::receive($late_bounce);
            $final = $wpdb->get_row($wpdb->prepare(
                "SELECT delivery_status,provider_delivery_status FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ), ARRAY_A);
            $this->assertSame('delivered', $final['delivery_status']);
            $this->assertSame('delivered', $final['provider_delivery_status']);

            // Simulate a slow SMTP2GO HTTP failure after the delivered webhook
            // has already been committed. The failed worker must not downgrade it.
            $event_key = 'delivery-race-' . wp_generate_uuid4();
            $wpdb->insert($wpdb->prefix . 'hccs_outbox', array(
                'event_key' => $event_key,
                'event_type' => 'email.send',
                'aggregate_type' => 'message',
                'aggregate_id' => $message_id,
                'payload' => wp_json_encode(array('message_id' => $message_id)),
                'status' => 'processing',
                'attempts' => 1,
                'available_at' => $now,
                'locked_at' => $now,
                'lock_token' => str_repeat('c', 64),
                'created_at' => $now,
            ));
            $outbox_id = (int) $wpdb->insert_id;
            $fail = new ReflectionMethod(HCCS_Outbound::class, 'fail_event');
            $fail->setAccessible(true);
            $fail->invoke(null, array(
                'outbox_id' => $outbox_id,
                'event_type' => 'email.send',
                'aggregate_type' => 'message',
                'aggregate_id' => $message_id,
                'payload' => wp_json_encode(array('message_id' => $message_id)),
                'attempts' => 1,
                'lock_token' => str_repeat('c', 64),
            ), 'simulated transport timeout after provider webhook', true);
            $after_transport_failure = $wpdb->get_row($wpdb->prepare(
                "SELECT delivery_status,provider_delivery_status FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ), ARRAY_A);
            $this->assertSame('delivered', $after_transport_failure['delivery_status']);
            $this->assertSame('delivered', $after_transport_failure['provider_delivery_status']);
            $wpdb->delete($wpdb->prefix . 'hccs_outbox', array('outbox_id' => $outbox_id), array('%d'));
        } finally {
            if (isset($fail_webhook_state_update)) { remove_filter('query', $fail_webhook_state_update, 999); }
            $wpdb->delete($wpdb->prefix . 'hccs_delivery_events', array('message_id' => $message_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $message_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
        }
    }

    public function test_unmatched_delivery_event_is_reconciled_when_provider_id_arrives(): void {
        global $wpdb;
        $now = current_time('mysql', true);
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => 'reconcile-' . strtolower(wp_generate_password(10, false, false)) . '@example.net',
            'display_name' => 'Delivery reconciliation test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
            'customer_email' => 'customer@example.org',
            'customer_name' => 'Reconciliation test',
            'subject' => 'Early webhook',
            'inbox_id' => $inbox_id,
            'status' => 'open',
            'priority' => 'normal',
            'last_message_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        $thread_id = (int) $wpdb->insert_id;
        $provider_email_id = 'early-' . wp_generate_uuid4();
        $wpdb->insert($wpdb->prefix . 'hccs_messages', array(
            'thread_id' => $thread_id,
            'sender_email' => 'support@example.net',
            'recipient_email' => 'customer@example.org',
            'subject' => 'Early webhook',
            'text_body' => 'Test message',
            'direction' => 'outbound',
            'visibility' => 'customer',
            'delivery_status' => 'sent',
            'provider_delivery_status' => 'unknown',
            'created_at' => $now,
        ));
        $message_id = (int) $wpdb->insert_id;
        $event_id = 'early-event-' . wp_generate_uuid4();
        $wpdb->insert($wpdb->prefix . 'hccs_delivery_events', array(
            'provider_event_id' => $event_id,
            'message_id' => null,
            'provider_email_id' => $provider_email_id,
            'provider_message_id' => null,
            'event_type' => 'delivered',
            'event_time' => $now,
            'recipient_email' => 'customer@example.org',
            'detail_message' => 'Delivered before send response',
            'payload_json' => wp_json_encode(array('event' => 'delivered')),
            'received_at' => $now,
        ));
        $delivery_event_id = (int) $wpdb->insert_id;
        try {
            $wpdb->update($wpdb->prefix . 'hccs_messages', array(
                'provider_email_id' => $provider_email_id,
            ), array('message_id' => $message_id), array('%s'), array('%d'));

            // A reconciliation attempt must not link an event if it cannot
            // acquire the target message lock. The unmatched event stays
            // available for a later retry.
            $fail_message_lock = static function ($sql) {
                if (stripos($sql, 'SELECT') === 0 && stripos($sql, 'FOR UPDATE') !== false && stripos($sql, 'hccs_messages') !== false) {
                    return 'SELECT message_id FROM hccs_forced_message_lock_failure WHERE message_id=0 FOR UPDATE';
                }
                return $sql;
            };
            add_filter('query', $fail_message_lock, 999);
            $lock_failure = HCCS_Delivery_Webhook::reconcile_unmatched(100);
            remove_filter('query', $fail_message_lock, 999);
            $this->assertSame(1, $lock_failure['failed']);
            $unlinked_after_lock_failure = $wpdb->get_var($wpdb->prepare(
                "SELECT message_id FROM {$wpdb->prefix}hccs_delivery_events WHERE delivery_event_id=%d",
                $delivery_event_id
            ));
            $this->assertNull($unlinked_after_lock_failure);

            // Force the message-state update to fail after the event row is
            // tentatively linked. The transaction must leave it unmatched so a
            // later retry can safely process it.
            $fail_message_update = static function ($sql) use ($wpdb) {
                if (stripos($sql, 'UPDATE') === 0 && stripos($sql, $wpdb->prefix . 'hccs_messages') !== false) {
                    return 'UPDATE hccs_forced_message_update_failure SET delivery_status=\'failed\'';
                }
                return $sql;
            };
            add_filter('query', $fail_message_update, 999);
            $failed_attempt = HCCS_Delivery_Webhook::reconcile_unmatched(100);
            remove_filter('query', $fail_message_update, 999);
            $this->assertSame(1, $failed_attempt['failed']);
            $still_unmatched = $wpdb->get_var($wpdb->prepare(
                "SELECT message_id FROM {$wpdb->prefix}hccs_delivery_events WHERE delivery_event_id=%d",
                $delivery_event_id
            ));
            $this->assertNull($still_unmatched);
            $before_retry = $wpdb->get_var($wpdb->prepare(
                "SELECT delivery_status FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ));
            $this->assertSame('sent', $before_retry);

            $result = HCCS_Delivery_Webhook::reconcile_unmatched(100);
            $this->assertSame(1, $result['matched']);
            $this->assertSame(0, $result['ambiguous']);
            $linked = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT message_id FROM {$wpdb->prefix}hccs_delivery_events WHERE delivery_event_id=%d",
                $delivery_event_id
            ));
            $this->assertSame($message_id, $linked);
            $state = $wpdb->get_row($wpdb->prepare(
                "SELECT delivery_status,provider_delivery_status FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ), ARRAY_A);
            $this->assertSame('delivered', $state['delivery_status']);
            $this->assertSame('delivered', $state['provider_delivery_status']);

            $again = HCCS_Delivery_Webhook::reconcile_unmatched(100);
            $this->assertSame(0, $again['matched']);
        } finally {
            $wpdb->delete($wpdb->prefix . 'hccs_delivery_events', array('delivery_event_id' => $delivery_event_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $message_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
        }
    }

    public function test_assignment_returns_no_route_for_unrouted_thread(): void {
        global $wpdb;
        $now = current_time('mysql', true);
        $test_email = 'route-' . strtolower(wp_generate_password(10, false, false)) . '@example.net';
        $wpdb->insert($wpdb->prefix . 'hccs_inboxes', array(
            'email_address' => $test_email,
            'display_name' => 'Route test',
            'receiving_enabled' => 1,
            'sending_enabled' => 1,
            'reply_policy' => 'allowed',
            'routing_mode' => 'manual',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ));
        $inbox_id = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
            'customer_email' => 'customer@example.net',
            'customer_name' => 'Customer',
            'subject' => 'Assignment integration test',
            'inbox_id' => $inbox_id,
            'status' => 'open',
            'priority' => 'normal',
            'last_message_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        $thread_id = (int) $wpdb->insert_id;

        $result = HCCS_Teams::assign_thread($thread_id);
        $this->assertIsArray($result);
        $this->assertFalse($result['assigned']);
        $this->assertSame('no_route', $result['reason']);
        $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
        $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
    }

    public function test_signed_raw_mime_inbound_creates_routed_thread_assigns_agent_and_exposes_it_in_agent_workspace(): void {
        global $wpdb;
        add_role('hc_support_agent', 'HelpCenter Support Agent', array('hc_agent_portal_access' => true));
        $agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $team_id = 0;
        $inbox_id = 0;
        $thread_id = 0;
        $message_id = 0;
        $provider_id = '<' . wp_generate_uuid4() . '@example.net>';
        $address = 'lifecycle-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';

        try {
            $created_team = HCCS_Teams::create(array('team_name' => 'Inbound Lifecycle ' . wp_generate_password(6, false, false)));
            $this->assertNotWPError($created_team);
            $team_id = (int) $created_team;
            $this->assertTrue(HCCS_Teams::save_member($team_id, $agent_id, false, true, 5));
            $this->assertTrue(HCCS_Teams::set_agent_presence($agent_id, 'available', 5));

            $inbox = HCCS_Inboxes::create(array(
                'email_address' => $address,
                'display_name' => 'Inbound lifecycle integration test',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'team',
                'team_id' => $team_id,
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];

            $raw = "Authentication-Results: mx.cloudflare.net;\r\n"
                . "\tspf=pass; dkim=pass; dmarc=pass\r\n"
                . "Authentication-Results: sender.example; spf=fail; dmarc=fail\r\n"
                . "From: Lifecycle Customer <lifecycle-customer@example.org>\r\n"
                . "To: {$address}\r\n"
                . "Message-ID: {$provider_id}\r\n"
                . "Subject: Inbound lifecycle verification\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . "Please help me with my recent order.";
            $body = wp_json_encode(array(
                'raw_mime' => base64_encode($raw),
                'envelope_recipient' => $address,
            ));
            $timestamp = (string) time();
            $request = new WP_REST_Request('POST', '/hccs/v1/inbound');
            $request->set_body($body);
            $request->set_header('content-type', 'application/json');
            $request->set_header('x-hccs-timestamp', $timestamp);
            $request->set_header('x-hccs-signature', 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, HCCS_INBOUND_WEBHOOK_SECRET));

            do_action('rest_api_init', rest_get_server());
            $response = rest_get_server()->dispatch($request);
            $this->assertInstanceOf(WP_REST_Response::class, $response);
            $this->assertSame(201, $response->get_status(), wp_json_encode($response->get_data()));
            $data = $response->get_data();
            $this->assertTrue($data['accepted']);
            $this->assertFalse($data['duplicate']);
            $this->assertTrue($data['new_thread']);
            $thread_id = (int) $data['thread_id'];
            $message_id = (int) $data['message_id'];

            $saved_thread = $wpdb->get_row($wpdb->prepare(
                "SELECT inbox_id, customer_email, assigned_user_id, assigned_team_id FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_id
            ), ARRAY_A);
            $this->assertIsArray($saved_thread);
            $this->assertSame($inbox_id, (int) $saved_thread['inbox_id']);
            $this->assertSame('lifecycle-customer@example.org', $saved_thread['customer_email']);
            $this->assertSame($agent_id, (int) $saved_thread['assigned_user_id']);
            $this->assertSame($team_id, (int) $saved_thread['assigned_team_id']);

            $saved_message = $wpdb->get_row($wpdb->prepare(
                "SELECT sender_email, recipient_email, direction, delivery_status, text_body FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ), ARRAY_A);
            $this->assertIsArray($saved_message);
            $this->assertSame('inbound', $saved_message['direction']);
            $this->assertSame('received', $saved_message['delivery_status']);
            $this->assertSame('lifecycle-customer@example.org', $saved_message['sender_email']);
            $this->assertSame($address, $saved_message['recipient_email']);
            $this->assertStringContainsString('recent order', $saved_message['text_body']);

            $accepted_event = $wpdb->get_row($wpdb->prepare(
                "SELECT request_id FROM {$wpdb->prefix}hccs_inbound_events WHERE provider_message_id=%s AND stage='persistence' AND outcome='accepted' ORDER BY inbound_event_id DESC LIMIT 1",
                $provider_id
            ), ARRAY_A);
            $this->assertNotEmpty($accepted_event, 'The inbound persistence event should be recorded with the provider Message-ID.');
            $events = $wpdb->get_results($wpdb->prepare(
                "SELECT stage, outcome, reason_code FROM {$wpdb->prefix}hccs_inbound_events WHERE request_id=%s ORDER BY inbound_event_id ASC",
                $accepted_event['request_id']
            ), ARRAY_A);
            $event_keys = array();
            foreach ($events as $event) $event_keys[] = $event['stage'] . ':' . $event['outcome'] . ':' . $event['reason_code'];
            $this->assertContains('authentication:authenticated:hmac_valid', $event_keys);
            $this->assertContains('sender_authentication:passed:cloudflare_dmarc_pass', $event_keys, 'The first Cloudflare Authentication-Results field must be trusted even when a later duplicate conflicts.');
            $this->assertContains('persistence:accepted:message_stored', $event_keys);
            $this->assertContains('assignment:assigned:assigned', $event_keys);

            // A provider retry must be acknowledged without creating another
            // message/thread or running assignment a second time.
            $retry_timestamp = (string) time();
            $retry_request = new WP_REST_Request('POST', '/hccs/v1/inbound');
            $retry_request->set_body($body);
            $retry_request->set_header('content-type', 'application/json');
            $retry_request->set_header('x-hccs-timestamp', $retry_timestamp);
            $retry_request->set_header('x-hccs-signature', 'sha256=' . hash_hmac('sha256', $retry_timestamp . '.' . $body, HCCS_INBOUND_WEBHOOK_SECRET));
            $retry_response = rest_get_server()->dispatch($retry_request);
            $this->assertInstanceOf(WP_REST_Response::class, $retry_response);
            $this->assertSame(200, $retry_response->get_status());
            $this->assertTrue($retry_response->get_data()['duplicate']);
            $this->assertSame($message_id, (int) $retry_response->get_data()['message_id']);
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_messages WHERE provider_message_id=%s",
                $provider_id
            )));
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_threads t INNER JOIN {$wpdb->prefix}hccs_messages m ON m.thread_id=t.thread_id WHERE m.provider_message_id=%s",
                $provider_id
            )));
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_inbound_events WHERE provider_message_id=%s AND stage='assignment' AND outcome='assigned'",
                $provider_id
            )));

            wp_set_current_user($agent_id);
            $list_request = new WP_REST_Request('GET', '/hccs/v1/agent/threads');
            $list_response = rest_get_server()->dispatch($list_request);
            $this->assertInstanceOf(WP_REST_Response::class, $list_response);
            $this->assertSame(200, $list_response->get_status());
            $visible_ids = wp_list_pluck($list_response->get_data()['items'], 'thread_id');
            $this->assertContains($thread_id, array_map('intval', $visible_ids));

            $detail_request = new WP_REST_Request('GET', '/hccs/v1/agent/threads/' . $thread_id);
            $detail_response = rest_get_server()->dispatch($detail_request);
            $this->assertInstanceOf(WP_REST_Response::class, $detail_response);
            $this->assertSame(200, $detail_response->get_status());
            $this->assertSame($thread_id, (int) $detail_response->get_data()['thread']['thread_id']);
            $this->assertCount(1, $detail_response->get_data()['messages']);
        } finally {
            wp_set_current_user(0);
            if ($thread_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_inbound_events', array('provider_message_id' => $provider_id), array('%s'));
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            if ($team_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_team_members', array('team_id' => $team_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => $team_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_agent_presence', array('user_id' => $agent_id), array('%d'));
            wp_delete_user($agent_id);
        }
    }

    public function test_periodic_retry_assigns_previously_unassigned_routed_thread(): void {
        global $wpdb;
        add_role('hc_support_agent', 'HelpCenter Support Agent', array('hc_agent_portal_access' => true));
        $agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $team_id = 0;
        $inbox_id = 0;
        $thread_id = 0;
        try {
            $created_team = HCCS_Teams::create(array('team_name' => 'Assignment Retry ' . wp_generate_password(6, false, false)));
            $this->assertNotWPError($created_team);
            $team_id = (int) $created_team;
            $this->assertTrue(HCCS_Teams::save_member($team_id, $agent_id, false, true, 5));
            $this->assertTrue(HCCS_Teams::set_agent_presence($agent_id, 'away', 5));

            $address = 'retry-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
            $inbox = HCCS_Inboxes::create(array(
                'email_address' => $address,
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'team',
                'team_id' => $team_id,
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];
            $now = current_time('mysql', true);
            $inserted = $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                'customer_email' => 'retry-customer@example.net',
                'customer_name' => 'Retry Customer',
                'subject' => 'Retry assignment',
                'inbox_id' => $inbox_id,
                'assigned_user_id' => null,
                'status' => 'open',
                'priority' => 'normal',
                'last_message_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ));
            $this->assertNotFalse($inserted);
            $thread_id = (int) $wpdb->insert_id;

            $first = HCCS_Teams::retry_unassigned_threads(50);
            $this->assertSame(1, $first['examined']);
            $this->assertSame(0, $first['assigned']);
            $this->assertSame(1, $first['unassigned']);

            $this->assertTrue(HCCS_Teams::set_agent_presence($agent_id, 'available', 5));
            $second = HCCS_Teams::retry_unassigned_threads(50);
            $this->assertSame(1, $second['examined']);
            $this->assertSame(1, $second['assigned']);
            $this->assertSame(0, $second['failed']);

            $saved_agent = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT assigned_user_id FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_id
            ));
            $this->assertSame($agent_id, $saved_agent);
            $third = HCCS_Teams::retry_unassigned_threads(50);
            $this->assertSame(0, $third['examined']);
        } finally {
            if ($thread_id) $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            if ($team_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_team_members', array('team_id' => $team_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => $team_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_agent_presence', array('user_id' => $agent_id), array('%d'));
            wp_delete_user($agent_id);
        }
    }

    public function test_inbound_routed_thread_is_assigned_to_available_team_agent(): void {
        global $wpdb;
        add_role('hc_support_agent', 'HelpCenter Support Agent', array('hc_agent_portal_access' => true));
        $agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $team_id = HCCS_Teams::create(array('team_name' => 'Auto Assign ' . wp_generate_password(6, false, false)));
        $this->assertNotWPError($team_id);
        $member_saved = HCCS_Teams::save_member((int) $team_id, $agent_id, false, true, 5);
        $this->assertTrue($member_saved);
        $presence_saved = HCCS_Teams::set_agent_presence($agent_id, 'available', 5);
        $this->assertTrue($presence_saved);

        $address = 'auto-assign-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'team',
            'team_id' => (int) $team_id,
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $now = current_time('mysql', true);
        $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
            'customer_email' => 'new-customer@example.net',
            'customer_name' => 'New Customer',
            'subject' => 'First email',
            'inbox_id' => $inbox_id,
            'assigned_user_id' => null,
            'status' => 'open',
            'priority' => 'normal',
            'last_message_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        $thread_id = (int) $wpdb->insert_id;
        try {
            $assignment = HCCS_Teams::assign_thread($thread_id);
            $this->assertIsArray($assignment);
            $this->assertTrue($assignment['assigned']);
            $this->assertSame($agent_id, (int) $assignment['user_id']);
            $saved = $wpdb->get_row($wpdb->prepare(
                "SELECT assigned_user_id, assigned_team_id FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_id
            ), ARRAY_A);
            $this->assertSame($agent_id, (int) $saved['assigned_user_id']);
            $this->assertSame((int) $team_id, (int) $saved['assigned_team_id']);
            $auto_notifications = HCCS_Thread_Notifications::unread_for_user($agent_id, 20);
            $auto_thread_notifications = array_values(array_filter($auto_notifications, static function (array $notification) use ($thread_id): bool {
                return (int) $notification['thread_id'] === $thread_id;
            }));
            $this->assertNotEmpty($auto_thread_notifications);
            $this->assertSame('assigned', $auto_thread_notifications[0]['event_type']);
        } finally {
            $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_team_members', array('team_id' => $team_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => $team_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_agent_presence', array('user_id' => $agent_id), array('%d'));
            wp_delete_user($agent_id);
        }
    }

    public function test_wordpress_agent_thread_rest_routes_use_session_identity_and_assignment_scope(): void {
        global $wpdb;
        $agent_id = self::factory()->user->create(array('role' => 'subscriber'));
        $agent = get_user_by('id', $agent_id);
        $agent->add_cap('hc_agent_portal_access');
        wp_set_current_user($agent_id);
        $address = 'rest-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'display_name' => 'Agent REST integration test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $now = current_time('mysql', true);
        $thread_table = $wpdb->prefix . 'hccs_threads';
        $wpdb->insert($thread_table, array(
            'customer_email' => 'customer@example.org',
            'customer_name' => 'REST Test Customer',
            'subject' => 'REST thread access test',
            'inbox_id' => $inbox_id,
            'assigned_user_id' => $agent_id,
            'status' => 'open',
            'priority' => 'normal',
            'last_message_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        $thread_id = (int) $wpdb->insert_id;

        try {
            do_action('rest_api_init', rest_get_server());
            $list_request = new WP_REST_Request('GET', '/hccs/v1/agent/threads');
            $list_request->set_param('view', 'assigned');
            $list_response = rest_get_server()->dispatch($list_request);
            $this->assertSame(200, $list_response->get_status());
            $items = $list_response->get_data()['items'];
            $this->assertContains($thread_id, array_map('intval', wp_list_pluck($items, 'thread_id')));

            $detail_request = new WP_REST_Request('GET', '/hccs/v1/agent/threads/' . $thread_id);
            $detail_response = rest_get_server()->dispatch($detail_request);
            $this->assertSame(200, $detail_response->get_status());
            $this->assertSame($thread_id, (int) $detail_response->get_data()['thread']['thread_id']);
            $this->assertIsArray($detail_response->get_data()['messages']);
        } finally {
            $wpdb->delete($thread_table, array('thread_id' => $thread_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            wp_delete_user($agent_id);
            wp_set_current_user(0);
        }
    }


    public function test_agent_thread_read_and_reply_are_enforced_by_server_assignment_and_status_checks(): void {
        global $wpdb;
        $role = get_role('hc_support_agent');
        if (!$role) {
            add_role('hc_support_agent', 'HelpCenter Support Agent', array(
                'hc_agent_portal_access' => true,
                'hck_reply_tickets' => true,
            ));
        } else {
            $role->add_cap('hc_agent_portal_access');
            $role->add_cap('hck_reply_tickets');
        }

        $viewer_id = self::factory()->user->create(array('role' => 'subscriber'));
        $viewer = get_user_by('id', $viewer_id);
        $viewer->add_cap('hc_agent_portal_access');
        $other_agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $outsider_id = self::factory()->user->create(array('role' => 'subscriber'));

        $inbox_id = 0;
        $thread_id = 0;
        try {
            $inbox = HCCS_Inboxes::create(array(
                'email_address' => 'authz-' . strtolower(wp_generate_password(10, false, false)) . '@example.net',
                'display_name' => 'Thread authorization test',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'manual',
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];

            $now = current_time('mysql', true);
            $inserted = $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                'customer_email' => 'authz-customer@example.org',
                'customer_name' => 'Authorization Customer',
                'subject' => 'Thread read and reply authorization',
                'inbox_id' => $inbox_id,
                'assigned_user_id' => $viewer_id,
                'status' => 'open',
                'priority' => 'normal',
                'last_message_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ));
            $this->assertNotFalse($inserted);
            $thread_id = (int) $wpdb->insert_id;

            do_action('rest_api_init', rest_get_server());

            // Workspace access grants read access only to the assigned thread.
            // The read-only agent intentionally lacks HCK reply permission.
            wp_set_current_user($viewer_id);
            $detail_request = new WP_REST_Request('GET', '/hccs/v1/agent/threads/' . $thread_id);
            $detail_response = rest_get_server()->dispatch($detail_request);
            $this->assertSame(200, $detail_response->get_status(), wp_json_encode($detail_response->get_data()));
            $this->assertSame($thread_id, (int) $detail_response->get_data()['thread']['thread_id']);

            $reply_request = new WP_REST_Request('POST', '/hccs/v1/agent/threads/' . $thread_id . '/reply');
            $reply_request->set_header('content-type', 'application/json');
            $reply_request->set_body(wp_json_encode(array('body' => 'Read-only agents must not reply.')));
            $reply_denied = rest_get_server()->dispatch($reply_request);
            $this->assertSame(403, $reply_denied->get_status());

            // A different agent identity cannot read or reply by guessing the ID.
            wp_set_current_user($other_agent_id);
            $other_detail = new WP_REST_Request('GET', '/hccs/v1/agent/threads/' . $thread_id);
            $this->assertSame(403, rest_get_server()->dispatch($other_detail)->get_status());
            $other_reply = new WP_REST_Request('POST', '/hccs/v1/agent/threads/' . $thread_id . '/reply');
            $other_reply->set_header('content-type', 'application/json');
            $other_reply->set_body(wp_json_encode(array('body' => 'Unassigned agent reply attempt.')));
            $this->assertSame(403, rest_get_server()->dispatch($other_reply)->get_status());

            // Direct service calls also require a real agent-workspace identity.
            $outsider_detail = HCCS_Threads::get_for_agent($thread_id, $outsider_id);
            $this->assertWPError($outsider_detail);
            $this->assertSame('hccs_thread_forbidden', $outsider_detail->get_error_code());

            // Even the assigned, reply-capable agent cannot write to an archived thread.
            $wpdb->update($wpdb->prefix . 'hccs_threads', array(
                'assigned_user_id' => $other_agent_id,
                'status' => 'archived',
            ), array('thread_id' => $thread_id), array('%d', '%s'), array('%d'));
            wp_set_current_user($other_agent_id);
            $archived_reply = new WP_REST_Request('POST', '/hccs/v1/agent/threads/' . $thread_id . '/reply');
            $archived_reply->set_header('content-type', 'application/json');
            $archived_reply->set_body(wp_json_encode(array('body' => 'Archived conversations are read-only.')));
            $archived_response = rest_get_server()->dispatch($archived_reply);
            $this->assertSame(409, $archived_response->get_status());
            $this->assertSame('hccs_reply_archived', $archived_response->get_data()['code']);

            $direct_archived_reply = HCCS_Threads::queue_reply($thread_id, $other_agent_id, 'Direct archived reply attempt.');
            $this->assertWPError($direct_archived_reply);
            $this->assertSame('hccs_reply_archived', $direct_archived_reply->get_error_code());
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_messages WHERE thread_id=%d AND direction='outbound'",
                $thread_id
            )));
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_outbox o
                 INNER JOIN {$wpdb->prefix}hccs_messages m ON m.message_id=o.aggregate_id
                 WHERE m.thread_id=%d AND o.event_type='email.send'",
                $thread_id
            )));
        } finally {
            if ($thread_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            }
            if ($inbox_id) $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            wp_delete_user($viewer_id);
            wp_delete_user($other_agent_id);
            wp_delete_user($outsider_id);
            wp_set_current_user(0);
        }
    }

    public function test_agent_reply_rest_endpoint_queues_reply_for_authenticated_assigned_agent(): void {
        global $wpdb;
        $agent_role = get_role('hc_support_agent');
        if (!$agent_role) {
            add_role('hc_support_agent', 'HelpCenter Support Agent', array(
                'hc_agent_portal_access' => true,
                'hck_reply_tickets' => true,
            ));
        } else {
            $agent_role->add_cap('hc_agent_portal_access');
            $agent_role->add_cap('hck_reply_tickets');
        }
        $agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        wp_set_current_user($agent_id);
        $address = 'reply-rest-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'display_name' => 'Agent reply REST test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $now = current_time('mysql', true);
        $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
            'customer_email' => 'reply-customer@example.org',
            'customer_name' => 'Reply REST Customer',
            'subject' => 'REST reply endpoint test',
            'inbox_id' => $inbox_id,
            'assigned_user_id' => $agent_id,
            'status' => 'open',
            'priority' => 'normal',
            'last_message_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        $thread_id = (int) $wpdb->insert_id;
        $message_id = 0;
        try {
            do_action('rest_api_init', rest_get_server());
            $request = new WP_REST_Request('POST', '/hccs/v1/agent/threads/' . $thread_id . '/reply');
            $request->set_header('content-type', 'application/json');
            $request->set_body(wp_json_encode(array('body' => 'A reply sent from the agent workspace.')));
            $response = rest_get_server()->dispatch($request);
            $this->assertSame(202, $response->get_status());
            $this->assertSame('queued', $response->get_data()['delivery_status']);
            $message_id = (int) $response->get_data()['message_id'];
            $this->assertGreaterThan(0, $message_id);
            $message = $wpdb->get_row($wpdb->prepare(
                "SELECT direction,visibility,delivery_status,actor_user_id,text_body FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ), ARRAY_A);
            $this->assertSame('outbound', $message['direction']);
            $this->assertSame('customer', $message['visibility']);
            $this->assertSame('queued', $message['delivery_status']);
            $this->assertSame($agent_id, (int) $message['actor_user_id']);
            $this->assertSame('A reply sent from the agent workspace.', $message['text_body']);
            $outbox_count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_outbox WHERE aggregate_id=%d AND event_type='email.send'",
                $message_id
            ));
            $this->assertSame(1, $outbox_count);
        } finally {
            if ($message_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_outbox', array('aggregate_id' => $message_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $message_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            wp_delete_user($agent_id);
            wp_set_current_user(0);
        }
    }

    public function test_agent_reply_drafts_are_private_restored_and_cleared_only_after_queueing(): void {
        global $wpdb;
        $role = get_role('hc_support_agent');
        if (!$role) {
            add_role('hc_support_agent', 'HelpCenter Support Agent', array(
                'hc_agent_portal_access' => true,
                'hck_reply_tickets' => true,
            ));
        } else {
            $role->add_cap('hc_agent_portal_access');
            $role->add_cap('hck_reply_tickets');
        }
        $agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $other_agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        wp_set_current_user($agent_id);

        $inbox_id = 0;
        $thread_id = 0;
        $reply_message_id = 0;
        try {
            $inbox = HCCS_Inboxes::create(array(
                'email_address' => 'reply-draft-' . strtolower(wp_generate_password(10, false, false)) . '@example.net',
                'display_name' => 'Reply draft QA',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'manual',
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];
            $now = current_time('mysql', true);
            $inserted = $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                'customer_email' => 'draft-customer@example.org',
                'customer_name' => 'Reply Draft Customer',
                'subject' => 'Reply draft isolation test',
                'inbox_id' => $inbox_id,
                'assigned_user_id' => $agent_id,
                'status' => 'open',
                'priority' => 'normal',
                'last_message_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ));
            $this->assertNotFalse($inserted);
            $thread_id = (int) $wpdb->insert_id;

            do_action('rest_api_init', rest_get_server());
            $draft_request = new WP_REST_Request('POST', '/hccs/v1/agent/threads/' . $thread_id . '/draft');
            $draft_request->set_header('content-type', 'application/json');
            $draft_request->set_body(wp_json_encode(array('body' => 'Unfinished reply that must remain private.')));
            $draft_response = rest_get_server()->dispatch($draft_request);
            $this->assertSame(200, $draft_response->get_status(), wp_json_encode($draft_response->get_data()));
            $this->assertTrue($draft_response->get_data()['saved']);
            $this->assertSame('Unfinished reply that must remain private.', HCCS_Threads::get_reply_draft($thread_id, $agent_id));

            $stored_draft = $wpdb->get_row($wpdb->prepare(
                "SELECT thread_id, user_id, body FROM {$wpdb->prefix}hccs_drafts WHERE thread_id=%d AND user_id=%d",
                $thread_id,
                $agent_id
            ), ARRAY_A);
            $this->assertNotEmpty($stored_draft);
            $this->assertSame('Unfinished reply that must remain private.', $stored_draft['body']);

            wp_set_current_user($other_agent_id);
            $this->assertSame('', HCCS_Threads::get_reply_draft($thread_id, $other_agent_id));
            $wrong_agent_save = HCCS_Threads::save_reply_draft($thread_id, $other_agent_id, 'Another agent must not overwrite this draft.');
            $this->assertWPError($wrong_agent_save);
            $this->assertSame('hccs_draft_assignment', $wrong_agent_save->get_error_code());

            $wrong_agent_request = new WP_REST_Request('POST', '/hccs/v1/agent/threads/' . $thread_id . '/draft');
            $wrong_agent_request->set_header('content-type', 'application/json');
            $wrong_agent_request->set_body(wp_json_encode(array('body' => 'Unauthorized overwrite attempt.')));
            $wrong_agent_response = rest_get_server()->dispatch($wrong_agent_request);
            $this->assertSame(403, $wrong_agent_response->get_status());
            $this->assertSame('Unfinished reply that must remain private.', (string) $wpdb->get_var($wpdb->prepare(
                "SELECT body FROM {$wpdb->prefix}hccs_drafts WHERE thread_id=%d AND user_id=%d",
                $thread_id,
                $agent_id
            )));

            wp_set_current_user($agent_id);
            $wpdb->update($wpdb->prefix . 'hccs_inboxes', array('sending_enabled' => 0), array('inbox_id' => $inbox_id), array('%d'), array('%d'));
            $blocked_reply = HCCS_Threads::queue_reply($thread_id, $agent_id, 'This reply must not queue yet.');
            $this->assertWPError($blocked_reply);
            $this->assertSame('Unfinished reply that must remain private.', HCCS_Threads::get_reply_draft($thread_id, $agent_id));

            $wpdb->update($wpdb->prefix . 'hccs_inboxes', array('sending_enabled' => 1), array('inbox_id' => $inbox_id), array('%d'), array('%d'));
            $queued = HCCS_Threads::queue_reply($thread_id, $agent_id, 'The final customer-facing reply.');
            $this->assertNotWPError($queued);
            $reply_message_id = (int) $queued['message_id'];
            $this->assertSame('queued', $queued['delivery_status']);
            $this->assertSame('', HCCS_Threads::get_reply_draft($thread_id, $agent_id));
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_drafts WHERE thread_id=%d AND user_id=%d",
                $thread_id,
                $agent_id
            )));
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_outbox WHERE aggregate_id=%d AND event_type='email.send'",
                $reply_message_id
            )));
        } finally {
            if ($thread_id) {
                $message_ids = $wpdb->get_col($wpdb->prepare("SELECT message_id FROM {$wpdb->prefix}hccs_messages WHERE thread_id=%d", $thread_id));
                foreach ($message_ids as $message_id) {
                    $wpdb->delete($wpdb->prefix . 'hccs_outbox', array('aggregate_type' => 'message', 'aggregate_id' => (int) $message_id), array('%s', '%d'));
                }
                $wpdb->delete($wpdb->prefix . 'hccs_drafts', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_thread_notifications', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            }
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_agent_presence', array('user_id' => $agent_id), array('%d'));
            wp_delete_user($agent_id);
            wp_delete_user($other_agent_id);
            wp_set_current_user(0);
        }
    }

    public function test_agent_follow_ups_are_assignment_protected_and_dispatch_due_notifications_once(): void {
        global $wpdb;
        $role = get_role('hc_support_agent');
        if (!$role) {
            add_role('hc_support_agent', 'HelpCenter Support Agent', array(
                'hc_agent_portal_access' => true,
                'hck_reply_tickets' => true,
            ));
        } else {
            $role->add_cap('hc_agent_portal_access');
            $role->add_cap('hck_reply_tickets');
        }
        $agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $other_agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        wp_set_current_user($agent_id);
        $inbox_id = 0;
        $thread_id = 0;
        try {
            $inbox = HCCS_Inboxes::create(array(
                'email_address' => 'follow-up-' . strtolower(wp_generate_password(10, false, false)) . '@example.net',
                'display_name' => 'Follow-up integration test',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'manual',
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];
            $now = current_time('mysql', true);
            $inserted = $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                'customer_email' => 'follow-up-customer@example.org',
                'customer_name' => 'Follow-up Customer',
                'subject' => 'Follow-up due notification test',
                'inbox_id' => $inbox_id,
                'assigned_user_id' => $agent_id,
                'status' => 'open',
                'priority' => 'normal',
                'last_message_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ));
            $this->assertNotFalse($inserted);
            $thread_id = (int) $wpdb->insert_id;

            do_action('rest_api_init', rest_get_server());
            $due_at = gmdate('Y-m-d\\TH:i:s\\Z', time() + 600);
            $schedule_request = new WP_REST_Request('POST', '/hccs/v1/agent/threads/' . $thread_id . '/follow-ups');
            $schedule_request->set_header('content-type', 'application/json');
            $schedule_request->set_body(wp_json_encode(array('due_at' => $due_at, 'note' => 'Check delivery confirmation.')));
            $schedule_response = rest_get_server()->dispatch($schedule_request);
            $this->assertSame(201, $schedule_response->get_status(), wp_json_encode($schedule_response->get_data()));
            $this->assertSame('pending', $schedule_response->get_data()['status']);
            $follow_up_id = (int) $schedule_response->get_data()['follow_up_id'];

            $agent_detail = HCCS_Threads::get_for_agent($thread_id, $agent_id);
            $this->assertNotWPError($agent_detail);
            $this->assertCount(1, $agent_detail['follow_ups']);
            $this->assertSame('Check delivery confirmation.', $agent_detail['follow_ups'][0]['note']);
            $this->assertSame($follow_up_id, (int) $agent_detail['follow_ups'][0]['follow_up_id']);

            wp_set_current_user($other_agent_id);
            $wrong_agent_update = HCCS_Threads::update_follow_up($follow_up_id, $other_agent_id, 'complete');
            $this->assertWPError($wrong_agent_update);
            $this->assertSame('hccs_follow_up_assignment', $wrong_agent_update->get_error_code());

            // An unassigned conversation keeps its due reminder until assignment resumes.
            $wpdb->update($wpdb->prefix . 'hccs_follow_ups', array(
                'due_at' => gmdate('Y-m-d H:i:s', time() - 60),
            ), array('follow_up_id' => $follow_up_id), array('%s'), array('%d'));
            $wpdb->update($wpdb->prefix . 'hccs_threads', array('assigned_user_id' => 0), array('thread_id' => $thread_id), array('%d'), array('%d'));
            $this->assertSame(0, HCCS_Threads::dispatch_due_follow_ups(100));
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_thread_notifications WHERE thread_id=%d AND event_type='follow_up_due'",
                $thread_id
            )));

            // Reassignment before dispatch routes the reminder to the new assignee.
            $wpdb->update($wpdb->prefix . 'hccs_threads', array('assigned_user_id' => $other_agent_id), array('thread_id' => $thread_id), array('%d'), array('%d'));
            $this->assertSame(1, HCCS_Threads::dispatch_due_follow_ups(100));
            $this->assertSame(0, HCCS_Threads::dispatch_due_follow_ups(100));
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_thread_notifications WHERE thread_id=%d AND user_id=%d AND event_type='follow_up_due'",
                $thread_id,
                $other_agent_id
            )));
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_thread_notifications WHERE thread_id=%d AND user_id=%d AND event_type='follow_up_due'",
                $thread_id,
                $agent_id
            )));
            $this->assertSame('Scheduled follow-up is due', HCCS_Thread_Notifications::event_label('follow_up_due'));

            $action_request = new WP_REST_Request('POST', '/hccs/v1/agent/follow-ups/' . $follow_up_id . '/action');
            $action_request->set_header('content-type', 'application/json');
            $action_request->set_body(wp_json_encode(array('action' => 'complete')));
            $action_response = rest_get_server()->dispatch($action_request);
            $this->assertSame(200, $action_response->get_status(), wp_json_encode($action_response->get_data()));
            $this->assertSame('completed', $action_response->get_data()['status']);
            $this->assertSame('completed', (string) $wpdb->get_var($wpdb->prepare(
                "SELECT status FROM {$wpdb->prefix}hccs_follow_ups WHERE follow_up_id=%d",
                $follow_up_id
            )));

            $second_due = gmdate('Y-m-d\\TH:i:s\\Z', time() + 600);
            $second_schedule = HCCS_Threads::schedule_follow_up($thread_id, $other_agent_id, $second_due, 'Cancel this reminder.');
            $this->assertNotWPError($second_schedule);
            $cancelled = HCCS_Threads::update_follow_up((int) $second_schedule['follow_up_id'], $other_agent_id, 'cancel');
            $this->assertNotWPError($cancelled);
            $this->assertSame('cancelled', $cancelled['status']);
        } finally {
            if ($thread_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_thread_notifications', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_follow_ups', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            }
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_agent_presence', array('user_id' => $agent_id), array('%d'));
            wp_delete_user($agent_id);
            wp_delete_user($other_agent_id);
            wp_set_current_user(0);
        }
    }

    public function test_agent_internal_notes_are_private_assigned_and_not_queued_for_email(): void {
        global $wpdb;
        $role = get_role('hc_support_agent');
        if (!$role) {
            add_role('hc_support_agent', 'HelpCenter Support Agent', array(
                'hc_agent_portal_access' => true,
                'hck_reply_tickets' => true,
            ));
        } else {
            $role->add_cap('hc_agent_portal_access');
            $role->add_cap('hck_reply_tickets');
        }
        $agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        wp_update_user(array('ID' => $agent_id, 'display_name' => 'Private Note Agent'));
        $other_agent_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        wp_set_current_user($agent_id);

        $inbox_id = 0;
        $thread_id = 0;
        $note_message_ids = array();
        $customer_message_id = 0;
        try {
            $inbox = HCCS_Inboxes::create(array(
                'email_address' => 'internal-note-' . strtolower(wp_generate_password(10, false, false)) . '@example.net',
                'display_name' => 'Internal note QA',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'manual',
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];
            $now = current_time('mysql', true);
            $inserted = $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                'customer_email' => 'note-customer@example.org',
                'customer_name' => 'Private Note Customer',
                'subject' => 'Private note visibility test',
                'inbox_id' => $inbox_id,
                'assigned_user_id' => $agent_id,
                'status' => 'open',
                'priority' => 'normal',
                'last_message_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ));
            $this->assertNotFalse($inserted);
            $thread_id = (int) $wpdb->insert_id;

            $customer_inserted = $wpdb->insert($wpdb->prefix . 'hccs_messages', array(
                'thread_id' => $thread_id,
                'sender_email' => 'note-customer@example.org',
                'recipient_email' => 'internal-note@example.net',
                'subject' => 'Private note visibility test',
                'text_body' => 'Customer-visible original message.',
                'direction' => 'inbound',
                'visibility' => 'customer',
                'delivery_status' => 'received',
                'created_at' => $now,
            ));
            $this->assertNotFalse($customer_inserted);
            $customer_message_id = (int) $wpdb->insert_id;

            do_action('rest_api_init', rest_get_server());
            $rest_note = new WP_REST_Request('POST', '/hccs/v1/agent/threads/' . $thread_id . '/notes');
            $rest_note->set_header('content-type', 'application/json');
            $rest_note->set_body(wp_json_encode(array('body' => 'A private handoff note from the agent.')));
            $rest_response = rest_get_server()->dispatch($rest_note);
            $this->assertSame(201, $rest_response->get_status(), wp_json_encode($rest_response->get_data()));
            $note_message_ids[] = (int) $rest_response->get_data()['message_id'];

            $second_note = HCCS_Threads::add_internal_note($thread_id, $agent_id, 'A second private note for the next shift.');
            $this->assertNotWPError($second_note);
            $note_message_ids[] = (int) $second_note['message_id'];

            foreach ($note_message_ids as $note_id) {
                $note_row = $wpdb->get_row($wpdb->prepare(
                    "SELECT direction,visibility,delivery_status,actor_user_id FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                    $note_id
                ), ARRAY_A);
                $this->assertSame('internal', $note_row['direction']);
                $this->assertSame('internal', $note_row['visibility']);
                $this->assertSame('not_applicable', $note_row['delivery_status']);
                $this->assertSame($agent_id, (int) $note_row['actor_user_id']);
                $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_outbox WHERE aggregate_id=%d AND event_type='email.send'",
                    $note_id
                )), 'Internal notes must never create customer email outbox events.');
            }

            $agent_detail = HCCS_Threads::get_for_agent($thread_id, $agent_id);
            $this->assertNotWPError($agent_detail);
            $this->assertCount(3, $agent_detail['messages']);
            $visible_notes = array_values(array_filter($agent_detail['messages'], static function (array $message): bool {
                return (string) $message['visibility'] === 'internal';
            }));
            $this->assertCount(2, $visible_notes);
            $this->assertSame('A private handoff note from the agent.', $visible_notes[0]['text_body']);
            $this->assertSame('A second private note for the next shift.', $visible_notes[1]['text_body']);
            $this->assertNotEmpty($visible_notes[0]['actor_name'], 'Internal notes should include the persisted actor display name.');

            $wrong_agent_note = HCCS_Threads::add_internal_note($thread_id, $other_agent_id, 'This must not be stored.');
            $this->assertWPError($wrong_agent_note);
            $wrong_agent_detail = HCCS_Threads::get_for_agent($thread_id, $other_agent_id);
            $this->assertWPError($wrong_agent_detail);
            $this->assertSame(2, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_messages WHERE thread_id=%d AND visibility='internal'",
                $thread_id
            )));

            wp_set_current_user($admin_id);
            $supervisor_history = HCCS_Threads::get_for_admin($thread_id);
            $this->assertNotWPError($supervisor_history);
            $this->assertCount(1, $supervisor_history['messages'], 'The control-centre customer history must not include staff-only notes.');
            $this->assertSame($customer_message_id, (int) $supervisor_history['messages'][0]['message_id']);
            $this->assertSame('Customer-visible original message.', $supervisor_history['messages'][0]['text_body']);
        } finally {
            foreach ($note_message_ids as $note_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $note_id), array('%d'));
            }
            if ($customer_message_id) $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $customer_message_id), array('%d'));
            if ($thread_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_thread_notifications', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            }
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_agent_presence', array('user_id' => $agent_id), array('%d'));
            wp_delete_user($agent_id);
            wp_delete_user($other_agent_id);
            wp_delete_user($admin_id);
            wp_set_current_user(0);
        }
    }

    public function test_named_pool_membership_and_inbox_routing_are_wordpress_native(): void {
        global $wpdb;
        $role = get_role('hc_support_agent');
        if (!$role) add_role('hc_support_agent', 'HelpCenter Support Agent', array('hc_agent_portal_access'=>true,'hck_reply_tickets'=>true));
        else { $role->add_cap('hc_agent_portal_access'); $role->add_cap('hck_reply_tickets'); }
        $agent_id = self::factory()->user->create(array('role'=>'hc_support_agent'));
        wp_set_current_user($agent_id);
        $pool_key = 'qa-pool-' . strtolower(wp_generate_password(8,false,false));
        $pool_id = 0; $inbox_id = 0; $thread_id = 0;
        try {
            $pool_id = HCCS_Teams::create_pool(array('pool_name'=>'QA Shared Pool','pool_key'=>$pool_key));
            $this->assertNotWPError($pool_id);
            $this->assertTrue(HCCS_Teams::save_pool_member($pool_key,$agent_id,true));
            $pools = array_values(array_filter(HCCS_Teams::all_pools(), static function($p) use($pool_key){return $p['pool_key']===$pool_key;}));
            $this->assertCount(1,$pools);
            $this->assertSame(1,(int)$pools[0]['member_count']);
            $inbox = HCCS_Inboxes::create(array('email_address'=>'pool-'.$pool_key.'@example.net','display_name'=>'Named pool test','receiving_enabled'=>true,'sending_enabled'=>true,'routing_mode'=>'pool','pool_key'=>$pool_key));
            $this->assertNotWPError($inbox);
            $inbox_id = (int)$inbox['inbox_id'];
            $route = HCCS_Teams::route_for_inbox($inbox_id);
            $this->assertSame('pool',$route['route_mode']);
            $this->assertSame($pool_key,$route['pool_key']);

            $this->assertTrue(HCCS_Teams::save_inbox_route($inbox_id, 'pool', 0, $pool_key));
            $updated_route = HCCS_Teams::route_for_inbox($inbox_id);
            $this->assertSame('pool', $updated_route['route_mode']);
            $this->assertSame($pool_key, $updated_route['pool_key']);
            $invalid_route = HCCS_Teams::save_inbox_route($inbox_id, 'pool', 0, 'missing-pool');
            $this->assertWPError($invalid_route);

            $this->assertTrue(HCCS_Teams::set_agent_presence($agent_id, 'available', 5));
            $now = current_time('mysql', true);
            $inserted = $wpdb->insert($wpdb->prefix.'hccs_threads', array(
                'customer_email'=>'pool-customer@example.org','customer_name'=>'Pool Customer',
                'subject'=>'Named pool assignment test','inbox_id'=>$inbox_id,'assigned_user_id'=>null,
                'assigned_team_id'=>null,'status'=>'open','priority'=>'normal',
                'last_message_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
            ), array('%s','%s','%s','%d','%d','%d','%s','%s','%s','%s','%s'));
            $this->assertNotFalse($inserted);
            $thread_id = (int)$wpdb->insert_id;
            $assignment = HCCS_Teams::assign_thread($thread_id);
            $this->assertNotWPError($assignment);
            $this->assertTrue(!empty($assignment['assigned']));
            $this->assertSame($agent_id, (int)$assignment['user_id']);
        } finally {
            if ($thread_id) $wpdb->delete($wpdb->prefix.'hccs_threads',array('thread_id'=>$thread_id),array('%d'));
            if ($inbox_id) { $wpdb->delete($wpdb->prefix.'hccs_routes',array('inbox_id'=>$inbox_id),array('%d')); $wpdb->delete($wpdb->prefix.'hccs_inboxes',array('inbox_id'=>$inbox_id),array('%d')); }
            if ($pool_id) { $wpdb->delete($wpdb->prefix.'hccs_pool_members',array('pool_id'=>$pool_id),array('%d')); $wpdb->delete($wpdb->prefix.'hccs_pools',array('pool_id'=>$pool_id),array('%d')); }
            wp_delete_user($agent_id); wp_set_current_user(0);
        }
    }

    public function test_agent_presence_rest_endpoint_updates_only_current_user(): void {
        add_role('hc_support_agent', 'HelpCenter Support Agent', array('hc_agent_portal_access' => true));
        $admin_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $other_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        wp_set_current_user($admin_id);
        try {
            do_action('rest_api_init', rest_get_server());
            $get = new WP_REST_Request('GET', '/hccs/v1/agent/presence');
            $response = rest_get_server()->dispatch($get);
            $this->assertSame(200, $response->get_status());
            $this->assertSame('unavailable', $response->get_data()['availability_status']);

            $save = new WP_REST_Request('POST', '/hccs/v1/agent/presence');
            $save->set_header('content-type', 'application/json');
            $save->set_body(wp_json_encode(array(
                'availability_status' => 'available',
                'max_open_threads' => 7,
            )));
            $saved = rest_get_server()->dispatch($save);
            $this->assertSame(200, $saved->get_status());
            $this->assertSame('available', $saved->get_data()['availability_status']);
            $this->assertSame(7, (int) $saved->get_data()['max_open_threads']);
            $this->assertSame('unavailable', HCCS_Teams::get_agent_presence($other_id)['availability_status']);
        } finally {
            global $wpdb;
            $wpdb->delete($wpdb->prefix . 'hccs_agent_presence', array('user_id' => $admin_id), array('%d'));
            wp_delete_user($admin_id);
            wp_delete_user($other_id);
            wp_set_current_user(0);
        }
    }

    public function test_admin_team_rest_api_uses_wordpress_persistence(): void {
        global $wpdb;
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        wp_set_current_user($admin_id);
        $team_id = 0;
        try {
            do_action('rest_api_init', rest_get_server());
            $create = new WP_REST_Request('POST', '/hccs/v1/admin/teams');
            $create->set_header('content-type', 'application/json');
            $create->set_body(wp_json_encode(array('team_name' => 'Support QA Team')));
            $created = rest_get_server()->dispatch($create);
            $this->assertSame(201, $created->get_status());
            $team_id = (int) $created->get_data()['team_id'];
            $this->assertGreaterThan(0, $team_id);

            $list = new WP_REST_Request('GET', '/hccs/v1/admin/teams');
            $listed = rest_get_server()->dispatch($list);
            $this->assertSame(200, $listed->get_status());
            $ids = array_map('intval', wp_list_pluck($listed->get_data()['items'], 'team_id'));
            $this->assertContains($team_id, $ids);
        } finally {
            if ($team_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_team_members', array('team_id' => $team_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => $team_id), array('%d'));
            }
            wp_delete_user($admin_id);
            wp_set_current_user(0);
        }
    }

    public function test_team_and_pool_updates_preserve_memberships_and_routes(): void {
        global $wpdb;
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        $agent_id = self::factory()->user->create();
        $agent = get_user_by('id', $agent_id);
        $agent->add_role('hc_support_agent');
        wp_set_current_user($admin_id);

        $team_id = 0;
        $pool_id = 0;
        $team_inbox_id = 0;
        $pool_inbox_id = 0;
        $shared_inbox_id = 0;
        $thread_ids = array();
        $pool_key = 'management-pool-' . strtolower(wp_generate_password(8, false, false));

        $create_test_thread = static function (int $inbox_id) use ($wpdb): int {
            $now = current_time('mysql', true);
            $inserted = $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                'customer_email' => 'route-check-' . strtolower(wp_generate_uuid4()) . '@example.net',
                'customer_name' => 'Route Check',
                'subject' => 'Inactive route test',
                'inbox_id' => $inbox_id,
                'assigned_user_id' => null,
                'assigned_team_id' => null,
                'assignment_locked' => 0,
                'status' => 'open',
                'priority' => 'normal',
                'last_message_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ));
            return $inserted ? (int) $wpdb->insert_id : 0;
        };

        try {
            $team_id = HCCS_Teams::create(array('team_name' => 'Initial Team ' . wp_generate_password(5, false, false)));
            $this->assertNotWPError($team_id);
            $this->assertTrue(HCCS_Teams::save_member((int) $team_id, $agent_id, true, true, 4));
            $team_inbox = HCCS_Inboxes::create(array(
                'email_address' => 'team-route-' . strtolower(wp_generate_password(8, false, false)) . '@example.net',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'team',
                'team_id' => (int) $team_id,
            ));
            $this->assertNotWPError($team_inbox);
            $team_inbox_id = (int) $team_inbox['inbox_id'];

            $renamed_team = 'Renamed Team ' . wp_generate_password(5, false, false);
            $this->assertTrue(HCCS_Teams::update_team((int) $team_id, $renamed_team, 'inactive'));
            $this->assertFalse(HCCS_Teams::is_active_team((int) $team_id));
            $team_route = HCCS_Teams::route_for_inbox($team_inbox_id);
            $this->assertSame((int) $team_id, (int) $team_route['team_id'], 'Deactivating a team must preserve the inbox route reference.');
            $members = HCCS_Teams::members((int) $team_id);
            $this->assertCount(1, $members);
            $this->assertSame(4, (int) $members[0]['max_open_threads'], 'Team workload override must survive a team rename/deactivation.');
            $this->assertTrue(HCCS_Teams::set_agent_presence($agent_id, 'available', 20));

            $team_thread_id = $create_test_thread($team_inbox_id);
            $this->assertGreaterThan(0, $team_thread_id);
            $thread_ids[] = $team_thread_id;
            $team_assignment = HCCS_Teams::assign_thread($team_thread_id);
            $this->assertIsArray($team_assignment);
            $this->assertFalse($team_assignment['assigned']);
            $this->assertSame('team_inactive', $team_assignment['reason']);

            $shared_inbox = HCCS_Inboxes::create(array(
                'email_address' => 'shared-route-' . strtolower(wp_generate_password(8, false, false)) . '@example.net',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'shared_pool',
            ));
            $this->assertNotWPError($shared_inbox);
            $shared_inbox_id = (int) $shared_inbox['inbox_id'];
            $shared_thread_id = $create_test_thread($shared_inbox_id);
            $this->assertGreaterThan(0, $shared_thread_id);
            $thread_ids[] = $shared_thread_id;
            $shared_assignment = HCCS_Teams::assign_thread($shared_thread_id);
            $this->assertIsArray(
                $shared_assignment,
                is_wp_error($shared_assignment)
                    ? $shared_assignment->get_error_code() . ': ' . $shared_assignment->get_error_message()
                    : 'Shared Pool assignment should return a result array.'
            );
            $this->assertFalse(
                !empty($shared_assignment['assigned']) && (int) ($shared_assignment['user_id'] ?? 0) === $agent_id,
                'An agent whose only team is inactive must never be selected through Shared Pool routing.'
            );
            if (empty($shared_assignment['assigned'])) {
                $this->assertSame('no_available_capacity', $shared_assignment['reason']);
            }

            $duplicate = HCCS_Teams::create(array('team_name' => 'Duplicate Name ' . wp_generate_password(4, false, false)));
            $this->assertNotWPError($duplicate);
            $duplicate_name = (string) $wpdb->get_var($wpdb->prepare("SELECT team_name FROM {$wpdb->prefix}hccs_teams WHERE team_id=%d", (int) $duplicate));
            $this->assertWPError(HCCS_Teams::update_team((int) $team_id, $duplicate_name, 'active'));
            $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => (int) $duplicate), array('%d'));

            $this->assertTrue(HCCS_Teams::update_team((int) $team_id, $renamed_team, 'active'));
            $this->assertTrue(HCCS_Teams::is_active_team((int) $team_id));

            $pool_id = HCCS_Teams::create_pool(array('pool_name' => 'Initial Pool', 'pool_key' => $pool_key));
            $this->assertNotWPError($pool_id);
            $this->assertTrue(HCCS_Teams::save_pool_member($pool_key, $agent_id, true));
            $pool_inbox = HCCS_Inboxes::create(array(
                'email_address' => 'pool-route-' . strtolower(wp_generate_password(8, false, false)) . '@example.net',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'pool',
                'pool_key' => $pool_key,
            ));
            $this->assertNotWPError($pool_inbox);
            $pool_inbox_id = (int) $pool_inbox['inbox_id'];

            $this->assertTrue(HCCS_Teams::update_pool($pool_key, 'Renamed Pool', 'inactive'));
            $this->assertFalse(HCCS_Teams::is_active_pool($pool_key));
            $pool_route = HCCS_Teams::route_for_inbox($pool_inbox_id);
            $this->assertSame($pool_key, (string) $pool_route['pool_key'], 'Renaming a pool must not change its stable routing key.');
            $pool_data = array_values(array_filter(HCCS_Teams::all_pools(), static function (array $pool) use ($pool_key): bool {
                return (string) $pool['pool_key'] === $pool_key;
            }));
            $this->assertCount(1, $pool_data);
            $this->assertSame('Renamed Pool', $pool_data[0]['pool_name']);
            $this->assertSame(1, (int) $pool_data[0]['member_count']);
            $pool_thread_id = $create_test_thread($pool_inbox_id);
            $this->assertGreaterThan(0, $pool_thread_id);
            $thread_ids[] = $pool_thread_id;
            $pool_assignment = HCCS_Teams::assign_thread($pool_thread_id);
            $this->assertIsArray($pool_assignment);
            $this->assertFalse($pool_assignment['assigned']);
            $this->assertSame('pool_not_configured', $pool_assignment['reason']);
            $this->assertTrue(HCCS_Teams::save_pool_member($pool_key, $agent_id, false), 'Supervisors can maintain membership while a pool is inactive.');
            $this->assertTrue(HCCS_Teams::update_pool($pool_key, 'Renamed Pool', 'active'));
            $this->assertTrue(HCCS_Teams::is_active_pool($pool_key));
        } finally {
            foreach ($thread_ids as $thread_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            }
            if ($shared_inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $shared_inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $shared_inbox_id), array('%d'));
            }
            if ($team_inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $team_inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $team_inbox_id), array('%d'));
            }
            if ($pool_inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $pool_inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $pool_inbox_id), array('%d'));
            }
            if ($team_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_team_members', array('team_id' => $team_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => $team_id), array('%d'));
            }
            if ($pool_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_pool_members', array('pool_id' => $pool_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_pools', array('pool_id' => $pool_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_agent_presence', array('user_id' => $agent_id), array('%d'));
            wp_delete_user($agent_id);
            wp_delete_user($admin_id);
            wp_set_current_user(0);
        }
    }

    public function test_admin_can_update_team_and_pool_through_supervisor_rest_routes(): void {
        global $wpdb;
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        wp_set_current_user($admin_id);
        $team_id = 0;
        $pool_id = 0;
        $pool_key = 'rest-management-' . strtolower(wp_generate_password(8, false, false));
        try {
            do_action('rest_api_init', rest_get_server());
            $team_id = HCCS_Teams::create(array('team_name' => 'REST Original Team ' . wp_generate_password(4, false, false)));
            $this->assertNotWPError($team_id);
            $team_update = new WP_REST_Request('PUT', '/hccs/v1/admin/teams/' . (int) $team_id);
            $team_update->set_header('content-type', 'application/json');
            $team_update->set_body(wp_json_encode(array('team_name' => 'REST Updated Team ' . wp_generate_password(4, false, false), 'status' => 'inactive')));
            $team_response = rest_get_server()->dispatch($team_update);
            $this->assertSame(200, $team_response->get_status(), wp_json_encode($team_response->get_data()));
            $this->assertFalse(HCCS_Teams::is_active_team((int) $team_id));

            $pool_id = HCCS_Teams::create_pool(array('pool_name' => 'REST Original Pool', 'pool_key' => $pool_key));
            $this->assertNotWPError($pool_id);
            $pool_update = new WP_REST_Request('PUT', '/hccs/v1/admin/pools/' . $pool_key);
            $pool_update->set_header('content-type', 'application/json');
            $pool_update->set_body(wp_json_encode(array('pool_name' => 'REST Updated Pool', 'status' => 'inactive')));
            $pool_response = rest_get_server()->dispatch($pool_update);
            $this->assertSame(200, $pool_response->get_status(), wp_json_encode($pool_response->get_data()));
            $this->assertFalse(HCCS_Teams::is_active_pool($pool_key));
            $this->assertTrue(HCCS_Teams::update_pool($pool_key, 'REST Updated Pool', 'active'));
        } finally {
            if ($team_id) $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => $team_id), array('%d'));
            if ($pool_id) $wpdb->delete($wpdb->prefix . 'hccs_pools', array('pool_id' => $pool_id), array('%d'));
            wp_delete_user($admin_id);
            wp_set_current_user(0);
        }
    }

    public function test_admin_named_pool_rest_api_manages_members_and_eligibility(): void {
        global $wpdb;
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        $agent_id = self::factory()->user->create();
        $agent = get_user_by('id', $agent_id);
        $agent->add_role('hc_support_agent');
        $pool_key = 'rest-pool-' . strtolower(wp_generate_password(7, false, false));
        $pool_id = 0;
        wp_set_current_user($admin_id);
        try {
            do_action('rest_api_init', rest_get_server());
            $create = new WP_REST_Request('POST', '/hccs/v1/admin/pools');
            $create->set_header('content-type', 'application/json');
            $create->set_body(wp_json_encode(array('pool_name'=>'REST QA Pool','pool_key'=>$pool_key)));
            $created = rest_get_server()->dispatch($create);
            $this->assertSame(201, $created->get_status());
            $pool_id = (int) $created->get_data()['pool_id'];
            $this->assertGreaterThan(0, $pool_id);

            $member = new WP_REST_Request('POST', '/hccs/v1/admin/pools/' . $pool_key . '/members');
            $member->set_header('content-type', 'application/json');
            $member->set_body(wp_json_encode(array('user_id'=>$agent_id,'is_eligible'=>true)));
            $saved = rest_get_server()->dispatch($member);
            $this->assertSame(200, $saved->get_status());

            $list = new WP_REST_Request('GET', '/hccs/v1/admin/pools');
            $listed = rest_get_server()->dispatch($list);
            $this->assertSame(200, $listed->get_status());
            $pools = array_values(array_filter($listed->get_data()['items'], static function($pool) use ($pool_key) {
                return $pool['pool_key'] === $pool_key;
            }));
            $this->assertCount(1, $pools);
            $this->assertSame(1, (int) $pools[0]['member_count']);
            $this->assertSame($agent_id, (int) $pools[0]['members'][0]['user_id']);
            $this->assertSame(1, (int) $pools[0]['members'][0]['is_eligible']);

            $member->set_body(wp_json_encode(array('user_id'=>$agent_id,'is_eligible'=>false)));
            $updated = rest_get_server()->dispatch($member);
            $this->assertSame(200, $updated->get_status());
            $this->assertTrue($updated->get_data()['saved']);
            $updated_pools = array_values(array_filter($updated->get_data()['items'], static function($pool) use ($pool_key) {
                return $pool['pool_key'] === $pool_key;
            }));
            $this->assertCount(1, $updated_pools);
            $this->assertSame(0, (int) $updated_pools[0]['members'][0]['is_eligible']);

            $delete = new WP_REST_Request('DELETE', '/hccs/v1/admin/pools/' . $pool_key . '/members/' . $agent_id);
            $removed = rest_get_server()->dispatch($delete);
            $this->assertSame(200, $removed->get_status());
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_pool_members WHERE pool_id=%d AND user_id=%d",
                $pool_id, $agent_id
            )));

            wp_set_current_user($agent_id);
            $forbidden = rest_get_server()->dispatch(new WP_REST_Request('GET', '/hccs/v1/admin/pools'));
            $this->assertSame(403, $forbidden->get_status(), 'Agents must not administer shared pools.');
        } finally {
            if ($pool_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_pool_members', array('pool_id'=>$pool_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_pools', array('pool_id'=>$pool_id), array('%d'));
            }
            wp_delete_user($agent_id);
            wp_delete_user($admin_id);
            wp_set_current_user(0);
        }
    }

    public function test_inbox_creation_persists_validated_route_atomically(): void {
        global $wpdb;
        $team_id = HCCS_Teams::create(array('team_name' => 'Inbox Routing ' . wp_generate_password(6, false, false)));
        $this->assertNotWPError($team_id);
        $address = 'routed-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'display_name' => 'Routed inbox test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'team',
            'team_id' => (int) $team_id,
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        try {
            $route = HCCS_Teams::route_for_inbox($inbox_id);
            $this->assertIsArray($route);
            $this->assertSame('team', $route['route_mode']);
            $this->assertSame((int) $team_id, (int) $route['team_id']);
            $this->assertSame('team', $inbox['routing_mode']);

            $invalid_address = 'invalid-route-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
            $invalid = HCCS_Inboxes::create(array(
                'email_address' => $invalid_address,
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'team',
                'team_id' => 99999999,
            ));
            $this->assertWPError($invalid);
            $this->assertNull(HCCS_Teams::route_for_inbox(99999999));
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_inboxes WHERE email_address=%s",
                $invalid_address
            )));
        } finally {
            $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => $team_id), array('%d'));
        }
    }


    public function test_admin_can_update_existing_inbox_route_through_rest(): void {
        global $wpdb;
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        wp_set_current_user($admin_id);
        $team_id = HCCS_Teams::create(array('team_name' => 'Route Edit ' . wp_generate_password(6, false, false)));
        $this->assertNotWPError($team_id);
        $pool_key = 'route-edit-pool-' . strtolower(wp_generate_password(6, false, false));
        $pool_id = HCCS_Teams::create_pool(array('pool_name'=>'Route Edit Pool','pool_key'=>$pool_key));
        $this->assertNotWPError($pool_id);
        $address = 'route-edit-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        try {
            do_action('rest_api_init', rest_get_server());
            $request = new WP_REST_Request('POST', '/hccs/v1/admin/inboxes/' . $inbox_id . '/route');
            $request->set_header('content-type', 'application/json');
            $request->set_body(wp_json_encode(array(
                'routing_mode' => 'team',
                'team_id' => (int) $team_id,
            )));
            $response = rest_get_server()->dispatch($request);
            $this->assertSame(200, $response->get_status());
            $route = HCCS_Teams::route_for_inbox($inbox_id);
            $this->assertSame('team', $route['route_mode']);
            $this->assertSame((int) $team_id, (int) $route['team_id']);

            $invalid = new WP_REST_Request('POST', '/hccs/v1/admin/inboxes/' . $inbox_id . '/route');
            $invalid->set_header('content-type', 'application/json');
            $invalid->set_body(wp_json_encode(array('routing_mode' => 'team', 'team_id' => 99999999)));
            $bad_response = rest_get_server()->dispatch($invalid);
            $this->assertSame(400, $bad_response->get_status());
            $this->assertSame('team', HCCS_Teams::route_for_inbox($inbox_id)['route_mode']);

            $pool_route = new WP_REST_Request('POST', '/hccs/v1/admin/inboxes/' . $inbox_id . '/route');
            $pool_route->set_header('content-type', 'application/json');
            $pool_route->set_body(wp_json_encode(array('routing_mode'=>'pool','pool_key'=>$pool_key)));
            $pool_response = rest_get_server()->dispatch($pool_route);
            $this->assertSame(200, $pool_response->get_status());
            $saved_pool_route = HCCS_Teams::route_for_inbox($inbox_id);
            $this->assertSame('pool', $saved_pool_route['route_mode']);
            $this->assertSame($pool_key, $saved_pool_route['pool_key']);
        } finally {
            $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => $team_id), array('%d'));
            if ($pool_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_pool_members', array('pool_id'=>$pool_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_pools', array('pool_id'=>$pool_id), array('%d'));
            }
            wp_delete_user($admin_id);
            wp_set_current_user(0);
        }
    }


    public function test_sender_verification_is_wordpress_persisted_and_uses_smtp2go_directly(): void {
        global $wpdb;
        if (!defined('HCCS_SMTP2GO_API_KEY')) define('HCCS_SMTP2GO_API_KEY', 'test-key-not-a-real-credential');
        $requests = array();
        $mock = static function ($preempt, $args, $url) use (&$requests) {
            if (strpos((string) $url, 'api.smtp2go.com/v3/') === false) return $preempt;
            $requests[] = array('url' => $url, 'body' => json_decode((string) ($args['body'] ?? ''), true), 'headers' => $args['headers'] ?? array());
            if (strpos((string) $url, 'domain/add') !== false) {
                return array('headers'=>array(), 'body'=>wp_json_encode(array('data'=>array('domain'=>'example.net','dns_records'=>array(array('type'=>'TXT'))))), 'response'=>array('code'=>200,'message'=>'OK'), 'cookies'=>array(), 'filename'=>null);
            }
            if (strpos((string) $url, 'domain/view') !== false) {
                return array('headers'=>array(), 'body'=>wp_json_encode(array('data'=>array('domains'=>array(array('domain'=>'example.net','verified'=>true))))), 'response'=>array('code'=>200,'message'=>'OK'), 'cookies'=>array(), 'filename'=>null);
            }
            if (strpos((string) $url, 'single_sender_emails/add') !== false) {
                return array('headers'=>array(), 'body'=>wp_json_encode(array('data'=>array('email_address'=>'agent@example.net','status'=>'pending'))), 'response'=>array('code'=>200,'message'=>'OK'), 'cookies'=>array(), 'filename'=>null);
            }
            return array('headers'=>array(), 'body'=>wp_json_encode(array('data'=>array('single_sender_emails'=>array(array('email_address'=>'agent@example.net','verified'=>true))))), 'response'=>array('code'=>200,'message'=>'OK'), 'cookies'=>array(), 'filename'=>null);
        };
        add_filter('pre_http_request', $mock, 10, 3);
        try {
            $added_domain = HCCS_Sender_Verification::add_domain('EXAMPLE.NET.');
            $this->assertIsArray($added_domain);
            $this->assertSame('pending_dns', $added_domain['status']);
            $this->assertSame(false, $requests[0]['body']['auto_verify']);
            $this->assertSame(false, $requests[0]['body']['requisition_ssl']);

            $checked_domain = HCCS_Sender_Verification::refresh_domain('example.net');
            $this->assertIsArray($checked_domain);
            $this->assertSame('verified', $checked_domain['status']);

            $added_email = HCCS_Sender_Verification::request_email('AGENT@example.net');
            $this->assertIsArray($added_email);
            $this->assertSame('pending_verification', $added_email['status']);
            $checked_email = HCCS_Sender_Verification::refresh_email('agent@example.net');
            $this->assertIsArray($checked_email);
            $this->assertSame('verified', $checked_email['status']);

            $rows = $wpdb->get_results("SELECT sender_type,sender_value,provider_status FROM {$wpdb->prefix}hccs_sender_verifications ORDER BY sender_type", ARRAY_A);
            $this->assertCount(2, $rows);
            $this->assertSame('verified', $rows[0]['provider_status']);
            $this->assertSame('verified', $rows[1]['provider_status']);
            $this->assertCount(4, $requests);
            $this->assertStringContainsString('api.smtp2go.com/v3/', $requests[0]['url']);
        } finally {
            remove_filter('pre_http_request', $mock, 10);
            $wpdb->delete($wpdb->prefix . 'hccs_sender_verifications', array('sender_value'=>'example.net'), array('%s'));
            $wpdb->delete($wpdb->prefix . 'hccs_sender_verifications', array('sender_value'=>'agent@example.net'), array('%s'));
        }
    }

    public function test_sender_verification_rejects_invalid_values_without_provider_request(): void {
        $this->assertWPError(HCCS_Sender_Verification::add_domain('not a domain'));
        $this->assertWPError(HCCS_Sender_Verification::request_email('invalid-email'));
    }

    public function test_outbound_sender_eligibility_requires_verified_exact_address_or_domain(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'hccs_sender_verifications';
        $now = current_time('mysql', true);
        $fixtures = array(
            array('sender_type'=>'domain','sender_value'=>'verified-domain.example','provider_status'=>'verified'),
            array('sender_type'=>'domain','sender_value'=>'pending-domain.example','provider_status'=>'pending_dns'),
            array('sender_type'=>'email','sender_value'=>'verified-person@other.example','provider_status'=>'verified'),
            array('sender_type'=>'email','sender_value'=>'pending-person@other.example','provider_status'=>'pending_verification'),
        );
        foreach ($fixtures as $fixture) {
            $wpdb->insert($table, $fixture + array('provider_data'=>null,'last_checked_at'=>$now,'created_at'=>$now,'updated_at'=>$now));
        }
        try {
            $this->assertTrue(HCCS_Sender_Verification::is_verified_sender('agent@verified-domain.example'));
            $this->assertFalse(HCCS_Sender_Verification::is_verified_sender('agent@pending-domain.example'));
            $this->assertTrue(HCCS_Sender_Verification::is_verified_sender('verified-person@other.example'));
            $this->assertFalse(HCCS_Sender_Verification::is_verified_sender('pending-person@other.example'));
            $this->assertFalse(HCCS_Sender_Verification::is_verified_sender('unregistered@other.example'));
            $this->assertFalse(HCCS_Sender_Verification::is_verified_sender('not-an-email'));
        } finally {
            foreach ($fixtures as $fixture) {
                $wpdb->delete($table, array('sender_type'=>$fixture['sender_type'],'sender_value'=>$fixture['sender_value']), array('%s','%s'));
            }
        }
    }


    public function test_admin_and_agent_workspace_permissions_are_separated(): void {
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        $agent_id = self::factory()->user->create(array('role' => 'subscriber'));
        $agent = get_user_by('id', $agent_id);
        $agent->add_cap('hc_agent_portal_access');
        $admin = get_user_by('id', $admin_id);
        try {
            $this->assertTrue(HCCS_Authorization::can_manage_suite($admin));
            $this->assertFalse(HCCS_Authorization::can_access_agent_workspace($admin), 'Administrator status alone must not grant the customer-email agent desk.');
            $this->assertTrue(HCCS_Authorization::can_access_internal_messaging($admin), 'Supervisors must retain staff group-chat access.');

            wp_set_current_user($admin_id);
            $this->assertTrue(HCCS_REST::admin_permission());
            $this->assertFalse(HCCS_REST::agent_permission());
            $this->assertTrue(HCCS_REST::internal_messaging_permission());

            $this->assertFalse(HCCS_Authorization::can_manage_suite($agent));
            $this->assertTrue(HCCS_Authorization::can_access_agent_workspace($agent));
            $this->assertTrue(HCCS_Authorization::can_access_internal_messaging($agent));

            wp_set_current_user($agent_id);
            $this->assertFalse(HCCS_REST::admin_permission());
            $this->assertTrue(HCCS_REST::agent_permission());
            $this->assertTrue(HCCS_REST::internal_messaging_permission());
        } finally {
            wp_set_current_user(0);
            wp_delete_user($admin_id);
            wp_delete_user($agent_id);
        }
    }

    public function test_supervisor_group_chat_membership_message_notifications_and_revocation(): void {
        global $wpdb;
        add_role('hc_support_agent', 'HelpCenter Support Agent', array('hc_agent_portal_access' => true));
        $supervisor_id = self::factory()->user->create(array('role' => 'administrator'));
        $agent_one = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $agent_two = self::factory()->user->create(array('role' => 'hc_support_agent'));
        $outsider_id = self::factory()->user->create(array('role' => 'hc_support_agent'));
        wp_set_current_user($supervisor_id);
        $conversation_id = 0;
        try {
            $created = HCCS_Internal_Messaging::create_group(
                $supervisor_id,
                'Integration Group ' . strtolower(wp_generate_password(6, false, false)),
                array($agent_one, $agent_two)
            );
            $this->assertNotWPError($created);
            $conversation_id = (int) $created;
            $this->assertGreaterThan(0, $conversation_id);

            $members = HCCS_Internal_Messaging::group_participants($conversation_id, $agent_one);
            $member_ids = array_map('intval', wp_list_pluck($members, 'user_id'));
            $this->assertEqualsCanonicalizing(array($supervisor_id, $agent_one, $agent_two), $member_ids);
            $this->assertSame(array(), HCCS_Internal_Messaging::group_participants($conversation_id, $outsider_id));

            $message_id = HCCS_Internal_Messaging::send($conversation_id, $supervisor_id, 'Group workflow integration message');
            $this->assertNotWPError($message_id);
            $this->assertGreaterThan(0, (int) $message_id);

            $notifications = HCCS_Internal_Messaging::notifications_for_user($agent_one, 30);
            $matching = array_filter($notifications, static function($row) use ($conversation_id, $message_id) {
                return (int) $row['conversation_id'] === $conversation_id && (int) $row['message_id'] === (int) $message_id;
            });
            $this->assertCount(1, $matching, 'Every active group member except the sender should receive one notification.');

            $this->assertTrue(HCCS_Internal_Messaging::add_group_participant($conversation_id, $outsider_id));
            $this->assertNotEmpty(HCCS_Internal_Messaging::messages_for_user($conversation_id, $outsider_id));

            $this->assertTrue(HCCS_Internal_Messaging::remove_group_participant($conversation_id, $outsider_id));
            $revoked = HCCS_Internal_Messaging::messages_for_user($conversation_id, $outsider_id);
            $this->assertWPError($revoked);
            $this->assertSame('hccs_internal_forbidden', $revoked->get_error_code());

            $owner_removal = HCCS_Internal_Messaging::remove_group_participant($conversation_id, $supervisor_id);
            $this->assertWPError($owner_removal);
            $remaining = HCCS_Internal_Messaging::group_participants($conversation_id, $agent_one);
            $remaining_ids = array_map('intval', wp_list_pluck($remaining, 'user_id'));
            $this->assertContains($agent_one, $remaining_ids);
        } finally {
            if ($conversation_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_internal_notifications', array('conversation_id' => $conversation_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_internal_messages', array('conversation_id' => $conversation_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_internal_participants', array('conversation_id' => $conversation_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_internal_conversations', array('conversation_id' => $conversation_id), array('%d'));
            }
            wp_delete_user($supervisor_id);
            wp_delete_user($agent_one);
            wp_delete_user($agent_two);
            wp_delete_user($outsider_id);
            wp_set_current_user(0);
        }
    }


    public function test_scoped_sessions_store_only_token_hash_and_can_be_revoked(): void {
        global $wpdb;
        $user_id = self::factory()->user->create(array('role' => 'administrator'));
        $created = HCCS_Sessions::create((int) $user_id, 'admin', false);
        $this->assertTrue(is_array($created));
        $this->assertSame('admin', $created['scope']);
        $this->assertSame(43, strlen($created['token']));
        $this->assertNotSame($created['token'], hash('sha256', $created['token']));

        $stored_hash = $wpdb->get_var($wpdb->prepare(
            "SELECT session_token_hash FROM {$wpdb->prefix}hccs_sessions WHERE session_id=%d",
            $created['session_id']
        ));
        $this->assertSame(hash('sha256', $created['token']), $stored_hash);
        $this->assertNotSame($created['token'], $stored_hash);
        $this->assertFalse(HCCS_Sessions::resolve($created['token'], 'agent'));

        $resolved = HCCS_Sessions::resolve($created['token'], 'admin');
        $this->assertTrue(is_array($resolved));
        $this->assertSame((int) $user_id, $resolved['user_id']);
        $this->assertTrue(HCCS_Sessions::revoke($created['token']));
        $this->assertFalse(HCCS_Sessions::resolve($created['token'], 'admin'));

        $wpdb->delete($wpdb->prefix . 'hccs_sessions', array('session_id' => $created['session_id']), array('%d'));
        wp_delete_user((int) $user_id);
    }


    public function test_password_change_revokes_all_communication_suite_sessions(): void {
        global $wpdb;
        $user_id = self::factory()->user->create(array('role' => 'administrator'));
        $user = get_user_by('id', $user_id);
        $user->add_cap('hc_agent_portal_access');

        $admin_session = HCCS_Sessions::create((int) $user_id, 'admin', false);
        $agent_session = HCCS_Sessions::create((int) $user_id, 'agent', false);
        $this->assertTrue(is_array($admin_session));
        $this->assertTrue(is_array($agent_session));
        $this->assertIsArray(HCCS_Sessions::resolve($admin_session['token'], 'admin'));
        $this->assertIsArray(HCCS_Sessions::resolve($agent_session['token'], 'agent'));

        // Mirrors the core password-change lifecycle hook.
        do_action('wp_set_password', 'test-password-not-used', (int) $user_id);

        $this->assertFalse(HCCS_Sessions::resolve($admin_session['token'], 'admin'));
        $this->assertFalse(HCCS_Sessions::resolve($agent_session['token'], 'agent'));

        $wpdb->delete($wpdb->prefix . 'hccs_sessions', array('user_id' => (int) $user_id), array('%d'));
        wp_delete_user((int) $user_id);
    }


    public function test_session_auth_bridge_enforces_route_scope_and_allows_staff_scope(): void {
        global $wpdb;
        $user_id = self::factory()->user->create(array('role' => 'administrator'));
        $user = get_user_by('id', $user_id);
        $user->add_cap('hc_agent_portal_access');
        $admin = HCCS_Sessions::create((int) $user_id, 'admin', false);
        $agent = HCCS_Sessions::create((int) $user_id, 'agent', false);
        $this->assertTrue(is_array($admin));
        $this->assertTrue(is_array($agent));

        $old_uri = $_SERVER['REQUEST_URI'] ?? null;
        $old_cookies = $_COOKIE;
        try {
            $_COOKIE = array('hccs_admin_session' => $admin['token']);
            $_SERVER['REQUEST_URI'] = '/wp-json/hccs/v1/admin/inboxes';
            $this->assertSame((int) $user_id, HCCS_Session_Auth::determine_current_user(0));
            $this->assertTrue(HCCS_Session_Auth::has_session_for_scope('admin'));
            $this->assertFalse(HCCS_Session_Auth::has_session_for_scope('agent'));

            $_COOKIE = array('hccs_admin_session' => $admin['token']);
            $_SERVER['REQUEST_URI'] = '/wp-json/hccs/v1/agent/threads';
            $this->assertSame(0, HCCS_Session_Auth::determine_current_user(0));

            // Customer-facing agent attachment downloads must resolve only
            // through an agent-scoped session, not an administrator cookie.
            $_COOKIE = array('hccs_admin_session' => $admin['token']);
            $_SERVER['REQUEST_URI'] = '/wp-json/hccs/v1/agent/attachments/123';
            $this->assertSame(0, HCCS_Session_Auth::determine_current_user(0));
            $_COOKIE = array('hccs_agent_session' => $agent['token']);
            $this->assertSame((int) $user_id, HCCS_Session_Auth::determine_current_user(0));

            $_COOKIE = array('hccs_admin_session' => $admin['token']);
            $_SERVER['REQUEST_URI'] = '/wp-json/hccs/v1/agent/internal-updates';
            $this->assertSame((int) $user_id, HCCS_Session_Auth::determine_current_user(0));
            $this->assertTrue(HCCS_Session_Auth::has_session_for_scope('staff'));

            // A stale admin cookie must not mask a valid agent session on a
            // staff-only endpoint that explicitly accepts either scope.
            $_COOKIE = array(
                'hccs_admin_session' => 'invalid-admin-session-token-000000000000000000',
                'hccs_agent_session' => $agent['token'],
            );
            $this->assertSame((int) $user_id, HCCS_Session_Auth::determine_current_user(0));
            $this->assertTrue(HCCS_Session_Auth::has_session_for_scope('staff'));
        } finally {
            if ($old_uri === null) unset($_SERVER['REQUEST_URI']); else $_SERVER['REQUEST_URI'] = $old_uri;
            $_COOKIE = $old_cookies;
            $wpdb->delete($wpdb->prefix . 'hccs_sessions', array('user_id' => (int) $user_id), array('%d'));
            wp_delete_user((int) $user_id);
        }
    }


    public function test_scoped_rest_authentication_enforces_origin_and_nonce(): void {
        global $wpdb;
        $user_id = self::factory()->user->create(array('role' => 'administrator'));
        $session = HCCS_Sessions::create((int) $user_id, 'admin', false);
        $this->assertTrue(is_array($session));

        $old_uri = $_SERVER['REQUEST_URI'] ?? null;
        $old_method = $_SERVER['REQUEST_METHOD'] ?? null;
        $old_origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        $old_nonce = $_SERVER['HTTP_X_WP_NONCE'] ?? null;
        $old_cookies = $_COOKIE;
        try {
            wp_set_current_user((int) $user_id);
            $_COOKIE = array('hccs_admin_session' => $session['token']);
            $_SERVER['REQUEST_URI'] = '/wp-json/hccs/v1/admin/inboxes';
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['HTTP_ORIGIN'] = home_url('/');
            $this->assertSame((int) $user_id, HCCS_Session_Auth::determine_current_user(0));
            $_SERVER['HTTP_X_WP_NONCE'] = HCCS_Session_Auth::create_rest_nonce();

            $accepted = HCCS_Session_Auth::authenticate_rest_session(null);
            $this->assertTrue($accepted === true);

            $_SERVER['HTTP_ORIGIN'] = 'https://attacker.invalid';
            $rejected_origin = HCCS_Session_Auth::authenticate_rest_session(null);
            $this->assertWPError($rejected_origin);
            $this->assertSame('hccs_csrf_origin', $rejected_origin->get_error_code());

            $_SERVER['HTTP_ORIGIN'] = home_url('/');
            $_SERVER['HTTP_X_WP_NONCE'] = 'invalid-nonce';
            $rejected_nonce = HCCS_Session_Auth::authenticate_rest_session(null);
            $this->assertWPError($rejected_nonce);
            $this->assertSame('hccs_csrf_nonce', $rejected_nonce->get_error_code());
        } finally {
            if ($old_uri === null) unset($_SERVER['REQUEST_URI']); else $_SERVER['REQUEST_URI'] = $old_uri;
            if ($old_method === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $old_method;
            if ($old_origin === null) unset($_SERVER['HTTP_ORIGIN']); else $_SERVER['HTTP_ORIGIN'] = $old_origin;
            if ($old_nonce === null) unset($_SERVER['HTTP_X_WP_NONCE']); else $_SERVER['HTTP_X_WP_NONCE'] = $old_nonce;
            $_COOKIE = $old_cookies;
            wp_set_current_user(0);
            $wpdb->delete($wpdb->prefix . 'hccs_sessions', array('user_id' => (int) $user_id), array('%d'));
            wp_delete_user((int) $user_id);
        }
    }




    public function test_expired_scoped_session_is_rejected(): void {
        global $wpdb;
        $user_id = self::factory()->user->create(array('role' => 'administrator'));
        $session = HCCS_Sessions::create((int) $user_id, 'admin', false);
        $this->assertIsArray($session);

        $wpdb->update(
            $wpdb->prefix . 'hccs_sessions',
            array('expires_at' => gmdate('Y-m-d H:i:s', time() - 60)),
            array('session_id' => (int) $session['session_id']),
            array('%s'),
            array('%d')
        );

        $this->assertFalse(HCCS_Sessions::resolve($session['token'], 'admin'));

        $wpdb->delete($wpdb->prefix . 'hccs_sessions', array('session_id' => (int) $session['session_id']), array('%d'));
        wp_delete_user((int) $user_id);
    }

    public function test_session_is_revoked_when_scope_permission_is_removed(): void {
        global $wpdb;
        $user_id = self::factory()->user->create(array('role' => 'administrator'));
        $user = get_user_by('id', $user_id);
        $user->add_cap('hc_agent_portal_access');
        $admin = HCCS_Sessions::create((int) $user_id, 'admin', false);
        $agent = HCCS_Sessions::create((int) $user_id, 'agent', false);
        $this->assertIsArray($admin);
        $this->assertIsArray($agent);

        $user->remove_cap('hc_agent_portal_access');

        $this->assertIsArray(HCCS_Sessions::resolve($admin['token'], 'admin'));
        $this->assertFalse(HCCS_Sessions::resolve($agent['token'], 'agent'));
        $revoked_at = $wpdb->get_var($wpdb->prepare(
            "SELECT revoked_at FROM {$wpdb->prefix}hccs_sessions WHERE session_id=%d",
            (int) $agent['session_id']
        ));
        $this->assertNotEmpty($revoked_at);

        $wpdb->delete($wpdb->prefix . 'hccs_sessions', array('user_id' => (int) $user_id), array('%d'));
        wp_delete_user((int) $user_id);
    }

    public function test_attachment_download_permissions_enforce_assignment_and_internal_participation(): void {
        global $wpdb;
        add_role('hccs_attachment_test_agent', 'Attachment Test Agent', array('read' => true, 'hc_agent_portal_access' => true, 'hck_reply_tickets' => true));
        $agent_one = self::factory()->user->create(array('role' => 'hccs_attachment_test_agent'));
        $agent_two = self::factory()->user->create(array('role' => 'hccs_attachment_test_agent'));
        $outsider = self::factory()->user->create(array('role' => 'hccs_attachment_test_agent'));
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => 'attachment-permission-' . strtolower(wp_generate_password(10, false, false)) . '@example.test',
            'display_name' => 'Attachment permission test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $thread_id = 0;
        $message_id = 0;
        $attachment_id = 0;
        $conversation_id = 0;
        $internal_attachment_id = 0;
        try {
            $now = current_time('mysql', true);
            $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                'customer_email' => 'customer@example.test',
                'customer_name' => 'Test Customer',
                'subject' => 'Attachment access test',
                'inbox_id' => $inbox_id,
                'assigned_user_id' => $agent_one,
                'status' => 'open',
                'created_at' => $now,
                'updated_at' => $now,
            ));
            $thread_id = (int) $wpdb->insert_id;
            $this->assertGreaterThan(0, $thread_id);
            $wpdb->insert($wpdb->prefix . 'hccs_messages', array(
                'thread_id' => $thread_id,
                'sender_email' => 'customer@example.test',
                'recipient_email' => $inbox['email_address'],
                'subject' => 'Attachment access test',
                'text_body' => 'Please see attachment.',
                'direction' => 'inbound',
                'visibility' => 'customer',
                'delivery_status' => 'received',
                'created_at' => $now,
            ));
            $message_id = (int) $wpdb->insert_id;
            $wpdb->insert($wpdb->prefix . 'hccs_attachments', array(
                'message_id' => $message_id,
                'object_key' => 'local:enc1:' . str_repeat('a', 32) . '.enc',
                'file_name' => 'invoice.pdf',
                'mime_type' => 'application/pdf',
                'file_size' => 20,
                'scan_status' => 'clean',
                'created_at' => $now,
            ));
            $attachment_id = (int) $wpdb->insert_id;
            $request = new WP_REST_Request('GET', '/hccs/v1/agent/attachments/' . $attachment_id);
            $request['attachment_id'] = $attachment_id;

            wp_set_current_user($agent_one);
            $this->assertTrue(HCCS_Attachments::can_download($request), 'The assigned agent can download the customer attachment.');
            $this->assertTrue(HCCS_Attachments::can_preview_mime('application/pdf'));
            $this->assertTrue(HCCS_Attachments::can_preview_mime('image/png'));
            $this->assertTrue(HCCS_Attachments::can_preview_mime('image/webp'));
            $this->assertTrue(HCCS_Attachments::preview_payload_matches('image/jpeg', "\xFF\xD8\xFFpayload"));
            $this->assertTrue(HCCS_Attachments::preview_payload_matches('image/png', "\x89PNG\r\n\x1a\npayload"));
            $this->assertTrue(HCCS_Attachments::preview_payload_matches('image/gif', 'GIF89apayload'));
            $this->assertTrue(HCCS_Attachments::preview_payload_matches('image/webp', 'RIFF0000WEBPpayload'));
            $this->assertTrue(HCCS_Attachments::preview_payload_matches('application/pdf', '%PDF-1.7'));
            $this->assertFalse(HCCS_Attachments::preview_payload_matches('image/png', '<html>not a PNG</html>'));
            $this->assertFalse(HCCS_Attachments::preview_payload_matches('application/pdf', '<html>not a PDF</html>'));
            $this->assertFalse(HCCS_Attachments::can_preview_mime('text/html'));
            $this->assertFalse(HCCS_Attachments::can_preview_mime('image/svg+xml'));
            $this->assertFalse(HCCS_Attachments::can_preview_mime('application/msword'));

            $preview_request = new WP_REST_Request('GET', '/hccs/v1/agent/attachments/' . $attachment_id);
            $preview_request['attachment_id'] = $attachment_id;
            $preview_request['view'] = 'preview';
            $wpdb->update($wpdb->prefix . 'hccs_attachments', array('mime_type' => 'text/html'), array('attachment_id' => $attachment_id), array('%s'), array('%d'));
            $unsafe_preview = HCCS_Attachments::download($preview_request);
            $this->assertWPError($unsafe_preview);
            $this->assertSame('hccs_attachment_preview_type', $unsafe_preview->get_error_code());
            $this->assertSame(415, (int) $unsafe_preview->get_error_data()['status']);

            $wpdb->update($wpdb->prefix . 'hccs_attachments', array('mime_type' => 'application/pdf', 'scan_status' => 'pending'), array('attachment_id' => $attachment_id), array('%s', '%s'), array('%d'));
            $uncleared_preview = HCCS_Attachments::download($preview_request);
            $this->assertWPError($uncleared_preview);
            $this->assertSame('hccs_attachment_not_cleared', $uncleared_preview->get_error_code());
            $this->assertSame(423, (int) $uncleared_preview->get_error_data()['status']);
            $wpdb->update($wpdb->prefix . 'hccs_attachments', array('scan_status' => 'clean'), array('attachment_id' => $attachment_id), array('%s'), array('%d'));

            wp_set_current_user($agent_two);
            $this->assertFalse(HCCS_Attachments::can_download($request), 'A different agent cannot download an attachment from an unassigned thread.');
            wp_set_current_user($outsider);
            $this->assertFalse(HCCS_Attachments::can_download($request), 'A non-participant cannot download the customer attachment.');

            $wpdb->insert($wpdb->prefix . 'hccs_internal_conversations', array(
                'conversation_type' => 'group',
                'title' => 'Private attachment access test',
                'created_by' => $agent_one,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ));
            $conversation_id = (int) $wpdb->insert_id;
            $wpdb->insert($wpdb->prefix . 'hccs_internal_participants', array(
                'conversation_id' => $conversation_id,
                'user_id' => $agent_one,
                'role' => 'owner',
                'status' => 'active',
                'joined_at' => $now,
            ));
            $wpdb->insert($wpdb->prefix . 'hccs_internal_participants', array(
                'conversation_id' => $conversation_id,
                'user_id' => $agent_two,
                'role' => 'member',
                'status' => 'active',
                'joined_at' => $now,
            ));
            $wpdb->insert($wpdb->prefix . 'hccs_internal_messages', array(
                'conversation_id' => $conversation_id,
                'sender_user_id' => $agent_one,
                'message_body' => 'Internal attachment',
                'created_at' => $now,
            ));
            $internal_message_id = (int) $wpdb->insert_id;
            $wpdb->insert($wpdb->prefix . 'hccs_internal_attachments', array(
                'message_id' => $internal_message_id,
                'conversation_id' => $conversation_id,
                'object_key' => 'local:enc1:' . str_repeat('b', 32) . '.enc',
                'file_name' => 'staff-note.pdf',
                'mime_type' => 'application/pdf',
                'file_size' => 20,
                'scan_status' => 'clean',
                'created_at' => $now,
            ));
            $internal_attachment_id = (int) $wpdb->insert_id;
            $internal_request = new WP_REST_Request('GET', '/hccs/v1/agent/internal-attachments/' . $internal_attachment_id);
            $internal_request['attachment_id'] = $internal_attachment_id;

            wp_set_current_user($agent_one);
            $this->assertTrue(HCCS_Attachments::can_download_internal($internal_request), 'An active internal conversation participant can download its attachment.');
            wp_set_current_user($agent_two);
            $this->assertTrue(HCCS_Attachments::can_download_internal($internal_request), 'Every active participant can download the internal attachment.');
            wp_set_current_user($outsider);
            $this->assertFalse(HCCS_Attachments::can_download_internal($internal_request), 'A non-participant cannot download private staff attachments.');

            $wpdb->update($wpdb->prefix . 'hccs_internal_participants', array('status' => 'removed'), array('conversation_id' => $conversation_id, 'user_id' => $agent_two), array('%s'), array('%d','%d'));
            wp_set_current_user($agent_two);
            $this->assertFalse(HCCS_Attachments::can_download_internal($internal_request), 'A removed participant immediately loses internal attachment access.');
        } finally {
            wp_set_current_user(0);
            if ($attachment_id) $wpdb->delete($wpdb->prefix . 'hccs_attachments', array('attachment_id' => $attachment_id), array('%d'));
            if ($message_id) $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $message_id), array('%d'));
            if ($thread_id) $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            if ($inbox_id) $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            if ($internal_attachment_id) $wpdb->delete($wpdb->prefix . 'hccs_internal_attachments', array('attachment_id' => $internal_attachment_id), array('%d'));
            if ($conversation_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_internal_messages', array('conversation_id' => $conversation_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_internal_participants', array('conversation_id' => $conversation_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_internal_conversations', array('conversation_id' => $conversation_id), array('%d'));
            }
            wp_delete_user($agent_one);
            wp_delete_user($agent_two);
            wp_delete_user($outsider);
        }
    }

    public function test_scoped_logout_revokes_only_selected_session_and_clears_its_cookie(): void {
        global $wpdb;
        $user_id = self::factory()->user->create(array('role' => 'administrator'));
        $user = get_user_by('id', $user_id);
        $user->add_cap('hc_agent_portal_access');
        $admin = HCCS_Sessions::create((int) $user_id, 'admin', false);
        $agent = HCCS_Sessions::create((int) $user_id, 'agent', false);
        $this->assertIsArray($admin);
        $this->assertIsArray($agent);

        $old_cookies = $_COOKIE;
        try {
            $_COOKIE['hccs_admin_session'] = $admin['token'];
            $_COOKIE['hccs_agent_session'] = $agent['token'];

            $this->assertTrue(HCCS_Session_Auth::revoke_current('agent'));
            $this->assertArrayHasKey('hccs_admin_session', $_COOKIE);
            $this->assertArrayNotHasKey('hccs_agent_session', $_COOKIE);
            $this->assertIsArray(HCCS_Sessions::resolve($admin['token'], 'admin'));
            $this->assertFalse(HCCS_Sessions::resolve($agent['token'], 'agent'));
        } finally {
            $_COOKIE = $old_cookies;
            $wpdb->delete($wpdb->prefix . 'hccs_sessions', array('user_id' => (int) $user_id), array('%d'));
            wp_delete_user((int) $user_id);
        }
    }


    public function test_supervisor_queue_and_manual_assignment_round_trip_preserves_agent_boundaries(): void {
        global $wpdb;
        $role = 'hccs_assignment_test_agent';
        add_role($role, 'Communication Suite Assignment Test Agent', array('read' => true, 'hc_agent_portal_access' => true, 'hck_reply_tickets' => true));
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        $agent_one_id = self::factory()->user->create(array('role' => $role));
        $agent_two_id = self::factory()->user->create(array('role' => $role));
        $customer_id = self::factory()->user->create(array('role' => 'subscriber'));
        $inbox_id = 0;
        $thread_ids = array();

        try {
            wp_set_current_user($admin_id);
            $inbox = HCCS_Inboxes::create(array(
                'email_address' => 'assignment-' . strtolower(wp_generate_password(12, false, false)) . '@example.net',
                'display_name' => 'Manual assignment integration test',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'manual',
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];

            $now = current_time('mysql', true);
            $fixtures = array(
                array('customer_email' => 'unassigned@example.net', 'subject' => 'Unassigned queue fixture', 'assigned_user_id' => null, 'status' => 'open'),
                array('customer_email' => 'assigned@example.net', 'subject' => 'Assigned agent fixture', 'assigned_user_id' => $agent_one_id, 'status' => 'open'),
                array('customer_email' => 'closed@example.net', 'subject' => 'Closed fixture', 'assigned_user_id' => $agent_one_id, 'status' => 'closed'),
            );
            foreach ($fixtures as $fixture) {
                $inserted = $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                    'customer_email' => $fixture['customer_email'],
                    'customer_name' => '',
                    'subject' => $fixture['subject'],
                    'inbox_id' => $inbox_id,
                    'assigned_user_id' => $fixture['assigned_user_id'],
                    'assigned_team_id' => null,
                    'status' => $fixture['status'],
                    'priority' => 'normal',
                    'last_message_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ));
                $this->assertSame(1, $inserted);
                $thread_ids[] = (int) $wpdb->insert_id;
            }

            $unassigned = HCCS_Threads::for_admin('unassigned');
            $unassigned_ids = array_map('intval', array_column($unassigned, 'thread_id'));
            $this->assertContains($thread_ids[0], $unassigned_ids);
            $this->assertNotContains($thread_ids[1], $unassigned_ids);
            $this->assertNotContains($thread_ids[2], $unassigned_ids);

            $open = HCCS_Threads::for_admin('open');
            $open_ids = array_map('intval', array_column($open, 'thread_id'));
            $this->assertContains($thread_ids[0], $open_ids);
            $this->assertContains($thread_ids[1], $open_ids);
            $this->assertNotContains($thread_ids[2], $open_ids);

            $closed = HCCS_Threads::for_admin('closed');
            $closed_ids = array_map('intval', array_column($closed, 'thread_id'));
            $this->assertContains($thread_ids[2], $closed_ids);
            $this->assertNotContains($thread_ids[0], $closed_ids);

            wp_set_current_user($agent_one_id);
            $forbidden = HCCS_Threads::assign_to_agent($thread_ids[0], $agent_one_id);
            $this->assertWPError($forbidden);
            $this->assertSame('hccs_assignment_forbidden', $forbidden->get_error_code());

            wp_set_current_user($admin_id);
            $invalid_agent = HCCS_Threads::assign_to_agent($thread_ids[0], $customer_id);
            $this->assertWPError($invalid_agent);
            $this->assertSame('hccs_assignment_agent_invalid', $invalid_agent->get_error_code());

            $first = HCCS_Threads::assign_to_agent($thread_ids[0], $agent_two_id);
            $this->assertIsArray($first);
            $this->assertTrue($first['changed']);
            $this->assertSame($agent_two_id, (int) $first['assigned_user_id']);

            $unchanged = HCCS_Threads::assign_to_agent($thread_ids[0], $agent_two_id);
            $this->assertIsArray($unchanged);
            $this->assertFalse($unchanged['changed']);

            $reassigned = HCCS_Threads::assign_to_agent($thread_ids[0], $agent_one_id);
            $this->assertIsArray($reassigned);
            $this->assertTrue($reassigned['changed']);
            $this->assertSame($agent_two_id, (int) $reassigned['previous_user_id']);
            $this->assertSame($agent_one_id, (int) $reassigned['assigned_user_id']);

            $saved_owner = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT assigned_user_id FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_ids[0]
            ));
            $this->assertSame($agent_one_id, $saved_owner);

            wp_set_current_user($agent_one_id);
            $agent_open = HCCS_Threads::for_agent($agent_one_id, 'assigned');
            $agent_open_ids = array_map('intval', array_column($agent_open, 'thread_id'));
            $this->assertContains($thread_ids[0], $agent_open_ids);
            $this->assertContains($thread_ids[1], $agent_open_ids);

            $agent_two_open = HCCS_Threads::for_agent($agent_two_id, 'assigned');
            $agent_two_open_ids = array_map('intval', array_column($agent_two_open, 'thread_id'));
            $this->assertNotContains($thread_ids[0], $agent_two_open_ids);
            $this->assertNotContains($thread_ids[1], $agent_two_open_ids);

            wp_set_current_user($admin_id);
            $agent_close = HCCS_Threads::close_for_agent($thread_ids[1], $agent_one_id);
            $this->assertIsArray($agent_close);
            $this->assertTrue($agent_close['changed']);
            $this->assertSame('closed', $agent_close['status']);

            $wrong_owner_close = HCCS_Threads::close_for_agent($thread_ids[0], $agent_two_id);
            $this->assertWPError($wrong_owner_close);
            $this->assertSame('hccs_close_forbidden', $wrong_owner_close->get_error_code());

            wp_set_current_user($admin_id);
            $admin_reopen = HCCS_Threads::reopen_for_admin($thread_ids[1]);
            $this->assertIsArray($admin_reopen);
            $this->assertTrue($admin_reopen['changed']);
            $this->assertSame('open', $admin_reopen['status']);
            $reopened_status = $wpdb->get_var($wpdb->prepare(
                "SELECT status FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_ids[1]
            ));
            $this->assertSame('open', $reopened_status);

            $closed_assignment = HCCS_Threads::assign_to_agent($thread_ids[2], $agent_two_id);
            $this->assertWPError($closed_assignment);
            $this->assertSame('hccs_thread_not_assignable', $closed_assignment->get_error_code());

            wp_set_current_user($admin_id);
            $unassigned_result = HCCS_Threads::assign_to_agent($thread_ids[0], 0);
            $this->assertIsArray($unassigned_result);
            $this->assertTrue($unassigned_result['changed']);
            $this->assertSame(0, (int) $unassigned_result['assigned_user_id']);
            $saved_unassigned = $wpdb->get_var($wpdb->prepare(
                "SELECT assigned_user_id FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_ids[0]
            ));
            $this->assertNull($saved_unassigned);
            $assignment_locked = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT assignment_locked FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_ids[0]
            ));
            $this->assertSame(1, $assignment_locked);
            $automatic_retry = HCCS_Teams::assign_thread($thread_ids[0]);
            $this->assertIsArray($automatic_retry);
            $this->assertFalse($automatic_retry['assigned']);
            $this->assertSame('manual_override', $automatic_retry['reason']);
            $after_unassign = HCCS_Threads::for_admin('unassigned');
            $after_unassign_ids = array_map('intval', array_column($after_unassign, 'thread_id'));
            $this->assertContains($thread_ids[0], $after_unassign_ids);
        } finally {
            wp_set_current_user(0);
            if ($thread_ids) {
                foreach ($thread_ids as $thread_id) {
                    $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
                }
            }
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            wp_delete_user($admin_id);
            wp_delete_user($agent_one_id);
            wp_delete_user($agent_two_id);
            wp_delete_user($customer_id);
            remove_role($role);
        }
    }


    public function test_admin_customer_history_and_agent_assignment_notifications_are_scoped_and_readable(): void {
        global $wpdb;
        $role = 'hccs_thread_notification_agent';
        add_role($role, 'Communication Suite Notification Agent', array(
            'read' => true,
            'hc_agent_portal_access' => true,
            'hck_reply_tickets' => true,
        ));
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        $agent_one_id = self::factory()->user->create(array('role' => $role));
        $agent_two_id = self::factory()->user->create(array('role' => $role));
        $inbox_id = 0;
        $thread_id = 0;
        $message_ids = array();
        $attachment_id = 0;

        try {
            wp_set_current_user($admin_id);
            $address = 'notifications-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
            $inbox = HCCS_Inboxes::create(array(
                'email_address' => $address,
                'display_name' => 'Thread notification integration test',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'manual',
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];
            $now = current_time('mysql', true);
            $this->assertSame(1, $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                'customer_email' => 'history-customer@example.net',
                'customer_name' => 'History Customer',
                'subject' => 'History and notification lifecycle',
                'inbox_id' => $inbox_id,
                'assigned_user_id' => null,
                'status' => 'open',
                'priority' => 'normal',
                'last_message_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            )));
            $thread_id = (int) $wpdb->insert_id;

            $this->assertSame(1, $wpdb->insert($wpdb->prefix . 'hccs_messages', array(
                'thread_id' => $thread_id,
                'provider_message_id' => '<history-inbound-' . wp_generate_uuid4() . '@example.net>',
                'provider_delivery_status' => 'unknown',
                'sender_email' => 'history-customer@example.net',
                'recipient_email' => $address,
                'subject' => 'History and notification lifecycle',
                'text_body' => 'The customer first message.',
                'html_body' => null,
                'direction' => 'inbound',
                'visibility' => 'customer',
                'delivery_status' => 'received',
                'actor_user_id' => null,
                'created_at' => $now,
            )));
            $message_ids[] = (int) $wpdb->insert_id;
            $this->assertSame(1, $wpdb->insert($wpdb->prefix . 'hccs_messages', array(
                'thread_id' => $thread_id,
                'provider_message_id' => null,
                'provider_delivery_status' => 'unknown',
                'sender_email' => $address,
                'recipient_email' => 'history-customer@example.net',
                'subject' => 'Re: History and notification lifecycle',
                'text_body' => 'The agent reply.',
                'html_body' => null,
                'direction' => 'outbound',
                'visibility' => 'customer',
                'delivery_status' => 'sent',
                'actor_user_id' => $agent_one_id,
                'created_at' => gmdate('Y-m-d H:i:s', time() + 1),
            )));
            $message_ids[] = (int) $wpdb->insert_id;

            $this->assertSame(1, $wpdb->insert($wpdb->prefix . 'hccs_attachments', array(
                'message_id' => $message_ids[0],
                'object_key' => 'local:enc1:' . str_repeat('a', 32) . '.enc',
                'file_name' => 'customer-document.pdf',
                'mime_type' => 'application/pdf',
                'file_size' => 2048,
                'scan_status' => 'clean',
                'created_at' => $now,
            )));
            $attachment_id = (int) $wpdb->insert_id;

            $history = HCCS_Threads::get_for_admin($thread_id);
            $this->assertIsArray($history);
            $this->assertSame('history-customer@example.net', $history['thread']['customer_email']);
            $this->assertCount(2, $history['messages']);
            $this->assertSame('The customer first message.', $history['messages'][0]['text_body']);
            $this->assertCount(1, $history['messages'][0]['attachments']);
            $this->assertSame('customer-document.pdf', $history['messages'][0]['attachments'][0]['file_name']);

            $first_assignment = HCCS_Threads::assign_to_agent($thread_id, $agent_one_id);
            $this->assertIsArray($first_assignment);
            $this->assertTrue($first_assignment['changed']);
            $agent_one_notifications = HCCS_Thread_Notifications::unread_for_user($agent_one_id, 20);
            $this->assertSame('assigned', $agent_one_notifications[0]['event_type']);
            $this->assertSame($thread_id, (int) $agent_one_notifications[0]['thread_id']);

            $reassignment = HCCS_Threads::assign_to_agent($thread_id, $agent_two_id);
            $this->assertIsArray($reassignment);
            $this->assertTrue($reassignment['changed']);
            $this->assertSame('reassigned', HCCS_Thread_Notifications::unread_for_user($agent_two_id, 20)[0]['event_type']);

            $removed_assignment = HCCS_Thread_Notifications::unread_for_user($agent_one_id, 20);
            $removed_types = array_column($removed_assignment, 'event_type');
            $this->assertContains('assigned', $removed_types);
            $this->assertContains('assignment_removed', $removed_types);

            $this->assertTrue(HCCS_Thread_Notifications::customer_reply($thread_id));
            $agent_two_notifications = HCCS_Thread_Notifications::unread_for_user($agent_two_id, 20);
            $this->assertCount(2, $agent_two_notifications);
            $this->assertContains('customer_reply', array_column($agent_two_notifications, 'event_type'));

            $agent_two_rows = HCCS_Threads::for_agent($agent_two_id, 'assigned');
            $matching_rows = array_values(array_filter($agent_two_rows, static function (array $row) use ($thread_id): bool {
                return (int) $row['thread_id'] === $thread_id;
            }));
            $this->assertNotEmpty($matching_rows);
            $this->assertSame(2, (int) $matching_rows[0]['unread_count']);

            $agent_two_notification_ids = array_map('intval', array_column($agent_two_notifications, 'notification_id'));
            wp_set_current_user($agent_one_id);
            $cross_user_mark = HCCS_Thread_Notifications::mark_read($agent_one_id, array($agent_two_notification_ids[0]));
            $this->assertSame(0, $cross_user_mark);

            $agent_history_for_agent = HCCS_Threads::get_for_admin($thread_id);
            $this->assertWPError($agent_history_for_agent);
            $this->assertSame('hccs_thread_admin_forbidden', $agent_history_for_agent->get_error_code());

            wp_set_current_user($agent_two_id);
            $agent_detail = HCCS_Threads::get_for_agent($thread_id, $agent_two_id);
            $this->assertIsArray($agent_detail);
            $this->assertCount(2, $agent_detail['messages']);
            $this->assertSame(0, HCCS_Thread_Notifications::unread_count($agent_two_id));

            wp_set_current_user($admin_id);
            $this->assertGreaterThan(0, HCCS_Thread_Notifications::unread_count($agent_one_id));
            $mark_old_agent = HCCS_Thread_Notifications::mark_read($agent_one_id, array(), true);
            $this->assertGreaterThan(0, $mark_old_agent);
            $this->assertSame(0, HCCS_Thread_Notifications::unread_count($agent_one_id));
        } finally {
            wp_set_current_user(0);
            if ($attachment_id) $wpdb->delete($wpdb->prefix . 'hccs_attachments', array('attachment_id' => $attachment_id), array('%d'));
            foreach ($message_ids as $message_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_thread_notifications', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $message_id), array('%d'));
            }
            if ($thread_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_thread_notifications', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            }
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            wp_delete_user($admin_id);
            wp_delete_user($agent_one_id);
            wp_delete_user($agent_two_id);
            remove_role($role);
        }
    }


    public function test_thread_list_filters_and_bulk_assignment_are_scoped_and_atomic(): void {
        global $wpdb;
        $role = 'hccs_bulk_filter_agent';
        add_role($role, 'Communication Suite Bulk Filter Agent', array(
            'read' => true,
            'hc_agent_portal_access' => true,
            'hck_reply_tickets' => true,
        ));
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        $agent_one_id = self::factory()->user->create(array('role' => $role));
        $agent_two_id = self::factory()->user->create(array('role' => $role));
        $inbox_id = 0;
        $thread_ids = array();

        try {
            wp_set_current_user($admin_id);
            $address = 'bulk-filter-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
            $inbox = HCCS_Inboxes::create(array(
                'email_address' => $address,
                'display_name' => 'Bulk assignment integration test',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'manual',
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];

            $fixtures = array(
                array(
                    'customer_email' => 'bulk-filter-alpha@example.net',
                    'customer_name' => 'Alpha Needle Customer',
                    'subject' => 'Bulk filter alpha urgent subject',
                    'priority' => 'urgent',
                    'status' => 'open',
                    'age' => 172800,
                ),
                array(
                    'customer_email' => 'bulk-filter-beta@example.net',
                    'customer_name' => 'Beta Customer',
                    'subject' => 'Bulk filter beta normal subject',
                    'priority' => 'normal',
                    'status' => 'open',
                    'age' => 86400,
                ),
                array(
                    'customer_email' => 'bulk-filter-closed@example.net',
                    'customer_name' => 'Closed Needle Customer',
                    'subject' => 'Bulk filter closed subject',
                    'priority' => 'high',
                    'status' => 'closed',
                    'age' => 43200,
                ),
            );

            foreach ($fixtures as $fixture) {
                $stamp = gmdate('Y-m-d H:i:s', time() - $fixture['age']);
                $this->assertSame(1, $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                    'customer_email' => $fixture['customer_email'],
                    'customer_name' => $fixture['customer_name'],
                    'subject' => $fixture['subject'],
                    'inbox_id' => $inbox_id,
                    'assigned_user_id' => null,
                    'assignment_locked' => 0,
                    'status' => $fixture['status'],
                    'priority' => $fixture['priority'],
                    'last_message_at' => $stamp,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                )));
                $thread_ids[] = (int) $wpdb->insert_id;
            }

            $search_rows = HCCS_Threads::for_admin('open', array('q' => 'needle customer'));
            $search_ids = array_map('intval', array_column($search_rows, 'thread_id'));
            $this->assertContains($thread_ids[0], $search_ids);
            $this->assertNotContains($thread_ids[1], $search_ids);
            $this->assertNotContains($thread_ids[2], $search_ids);

            $priority_rows = HCCS_Threads::for_admin('open', array('q' => 'bulk-filter-', 'priority' => 'urgent'));
            $priority_ids = array_map('intval', array_column($priority_rows, 'thread_id'));
            $this->assertSame(array($thread_ids[0]), $priority_ids);

            $ordered_rows = HCCS_Threads::for_admin('open', array('q' => 'bulk-filter-', 'sort' => 'oldest'));
            $this->assertSame($thread_ids[0], (int) $ordered_rows[0]['thread_id']);
            $this->assertSame($thread_ids[1], (int) $ordered_rows[1]['thread_id']);

            $date_filtered = HCCS_Threads::for_admin('open', array(
                'q' => 'bulk-filter-',
                'date_from' => gmdate('Y-m-d', time() - 86400),
            ));
            $date_ids = array_map('intval', array_column($date_filtered, 'thread_id'));
            $this->assertNotContains($thread_ids[0], $date_ids);
            $this->assertContains($thread_ids[1], $date_ids);

            $bulk_result = HCCS_Threads::bulk_assign_to_agent(array($thread_ids[1], $thread_ids[0], $thread_ids[0]), $agent_one_id);
            $this->assertIsArray($bulk_result);
            $this->assertSame(2, (int) $bulk_result['changed_count']);
            $this->assertSame(array($thread_ids[0], $thread_ids[1]), $bulk_result['thread_ids']);

            $agent_rows = HCCS_Threads::for_agent($agent_one_id, 'assigned', array(
                'q' => 'bulk-filter-alpha',
                'priority' => 'urgent',
            ));
            $this->assertCount(1, $agent_rows);
            $this->assertSame($thread_ids[0], (int) $agent_rows[0]['thread_id']);
            $this->assertSame(0, count(HCCS_Threads::for_agent($agent_two_id, 'assigned', array('q' => 'bulk-filter-'))));

            $invalid_bulk = HCCS_Threads::bulk_assign_to_agent(array($thread_ids[0], $thread_ids[2]), $agent_two_id);
            $this->assertWPError($invalid_bulk);
            $this->assertSame('hccs_bulk_thread_not_assignable', $invalid_bulk->get_error_code());
            $still_assigned = $wpdb->get_var($wpdb->prepare(
                "SELECT assigned_user_id FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_ids[0]
            ));
            $this->assertSame($agent_one_id, (int) $still_assigned);

            wp_set_current_user($agent_one_id);
            $forbidden_bulk = HCCS_Threads::bulk_assign_to_agent(array($thread_ids[0]), 0);
            $this->assertWPError($forbidden_bulk);
            $this->assertSame('hccs_bulk_assignment_forbidden', $forbidden_bulk->get_error_code());
        } finally {
            wp_set_current_user(0);
            foreach ($thread_ids as $thread_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_thread_notifications', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            }
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            wp_delete_user($admin_id);
            wp_delete_user($agent_one_id);
            wp_delete_user($agent_two_id);
            remove_role($role);
        }
    }



    public function test_thread_pagination_and_saved_filter_views_are_user_scoped(): void {
        global $wpdb;
        $role = 'hccs_saved_view_agent';
        add_role($role, 'Communication Suite Saved View Agent', array(
            'read' => true,
            'hc_agent_portal_access' => true,
            'hck_reply_tickets' => true,
        ));
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        $agent_id = self::factory()->user->create(array('role' => $role));
        $other_agent_id = self::factory()->user->create(array('role' => $role));
        $inbox_id = 0;
        $thread_ids = array();

        try {
            wp_set_current_user($admin_id);
            $address = 'saved-view-' . strtolower(wp_generate_password(12, false, false)) . '@example.net';
            $inbox = HCCS_Inboxes::create(array(
                'email_address' => $address,
                'display_name' => 'Pagination and saved-view integration test',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'manual',
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];
            $now = current_time('mysql', true);

            for ($index = 1; $index <= 11; $index++) {
                $stamp = gmdate('Y-m-d H:i:s', time() - ($index * 60));
                $this->assertSame(1, $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
                    'customer_email' => 'pagination-' . $index . '@example.net',
                    'customer_name' => 'Pagination Customer ' . $index,
                    'subject' => 'Pagination saved view fixture ' . $index,
                    'inbox_id' => $inbox_id,
                    'assigned_user_id' => $agent_id,
                    'assignment_locked' => 1,
                    'status' => 'open',
                    'priority' => $index === 1 ? 'urgent' : 'normal',
                    'last_message_at' => $stamp,
                    'created_at' => $now,
                    'updated_at' => $now,
                )));
                $thread_ids[] = (int) $wpdb->insert_id;
            }

            $admin_page = HCCS_Threads::for_admin_page('open', array('q' => 'Pagination saved view fixture'), 1, 10);
            $this->assertSame(11, (int) $admin_page['total']);
            $this->assertSame(10, (int) $admin_page['per_page']);
            $this->assertSame(2, (int) $admin_page['total_pages']);
            $this->assertCount(10, $admin_page['items']);

            wp_set_current_user($agent_id);
            $agent_page_one = HCCS_Threads::for_agent_page($agent_id, 'assigned', array('q' => 'Pagination saved view fixture'), 1, 10);
            $this->assertSame(11, (int) $agent_page_one['total']);
            $this->assertSame(1, (int) $agent_page_one['page']);
            $this->assertCount(10, $agent_page_one['items']);

            $agent_page_two = HCCS_Threads::for_agent_page($agent_id, 'assigned', array('q' => 'Pagination saved view fixture'), 2, 10);
            $this->assertSame(2, (int) $agent_page_two['page']);
            $this->assertCount(1, $agent_page_two['items']);
            $this->assertNotSame((int) $agent_page_one['items'][0]['thread_id'], (int) $agent_page_two['items'][0]['thread_id']);

            $clamped_page = HCCS_Threads::for_agent_page($agent_id, 'assigned', array('q' => 'Pagination saved view fixture'), 999, 10);
            $this->assertSame(2, (int) $clamped_page['page']);
            $this->assertCount(1, $clamped_page['items']);

            $agent_saved = HCCS_Threads::save_thread_view($agent_id, 'agent', 'My Urgent Replies', array(
                'q' => 'pagination',
                'priority' => 'urgent',
                'sort' => 'priority',
                'date_from' => '2026-01-01',
                'date_to' => 'not-a-date',
            ));
            $this->assertIsArray($agent_saved);
            $this->assertSame('urgent', $agent_saved['filters']['priority']);
            $this->assertSame('priority', $agent_saved['filters']['sort']);
            $this->assertSame('', $agent_saved['filters']['date_to']);

            $agent_views = HCCS_Threads::saved_thread_views($agent_id, 'agent');
            $this->assertCount(1, $agent_views);
            $this->assertSame($agent_saved['id'], $agent_views[0]['id']);
            $this->assertSame(array(), HCCS_Threads::saved_thread_views($admin_id, 'agent'));
            $this->assertSame(array(), HCCS_Threads::saved_thread_views($agent_id, 'admin'));

            wp_set_current_user($other_agent_id);
            $this->assertSame(array(), HCCS_Threads::saved_thread_views($other_agent_id, 'agent'));
            $this->assertWPError(HCCS_Threads::delete_thread_view($other_agent_id, 'agent', $agent_saved['id']));
            $this->assertWPError(HCCS_Threads::delete_thread_view($other_agent_id, 'admin', 'supervisor-open-queue'));

            wp_set_current_user($agent_id);
            $this->assertWPError(HCCS_Threads::save_thread_view($agent_id, 'admin', 'Not Allowed', array()));
            $this->assertWPError(HCCS_Threads::save_thread_view($other_agent_id, 'agent', 'Other User', array()));

            for ($index = 2; $index <= 10; $index++) {
                $saved = HCCS_Threads::save_thread_view($agent_id, 'agent', 'Saved View ' . $index, array('sort' => 'recent'));
                $this->assertIsArray($saved);
            }
            $this->assertCount(10, HCCS_Threads::saved_thread_views($agent_id, 'agent'));
            $limit_error = HCCS_Threads::save_thread_view($agent_id, 'agent', 'Eleventh View', array());
            $this->assertWPError($limit_error);
            $this->assertSame('hccs_saved_view_limit', $limit_error->get_error_code());

            $this->assertTrue(HCCS_Threads::delete_thread_view($agent_id, 'agent', $agent_saved['id']));
            $this->assertCount(9, HCCS_Threads::saved_thread_views($agent_id, 'agent'));
            $missing_delete = HCCS_Threads::delete_thread_view($agent_id, 'agent', $agent_saved['id']);
            $this->assertWPError($missing_delete);
            $this->assertSame('hccs_saved_view_missing', $missing_delete->get_error_code());

            wp_set_current_user($admin_id);
            $admin_saved = HCCS_Threads::save_thread_view($admin_id, 'admin', 'Supervisor Open Queue', array(
                'priority' => 'high',
                'sort' => 'oldest',
            ));
            $this->assertIsArray($admin_saved);
            $this->assertCount(1, HCCS_Threads::saved_thread_views($admin_id, 'admin'));
            $this->assertSame(array(), HCCS_Threads::saved_thread_views($agent_id, 'admin'));
        } finally {
            wp_set_current_user(0);
            foreach ($thread_ids as $thread_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_thread_notifications', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            }
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            wp_delete_user($admin_id);
            wp_delete_user($agent_id);
            wp_delete_user($other_agent_id);
            remove_role($role);
        }
    }



    public function test_smtp2go_message_id_webhook_matches_before_provider_email_id_is_known(): void {
        global $wpdb;
        $now = current_time('mysql', true);
        $inbox_address = 'early-webhook-' . strtolower(wp_generate_password(10, false, false)) . '@example.net';
        $customer_address = 'early-webhook-customer@example.org';
        $provider_message_id = '<early-webhook-' . wp_generate_uuid4() . '@example.net>';
        $provider_event_id = 'early-webhook-event-' . wp_generate_uuid4();

        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $inbox_address,
            'display_name' => 'Early SMTP2GO webhook test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $wpdb->insert($wpdb->prefix . 'hccs_threads', array(
            'customer_email' => $customer_address,
            'customer_name' => 'Early webhook customer',
            'subject' => 'Webhook before send response',
            'inbox_id' => $inbox_id,
            'status' => 'open',
            'priority' => 'normal',
            'last_message_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        $thread_id = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'hccs_messages', array(
            'thread_id' => $thread_id,
            'provider_message_id' => $provider_message_id,
            'sender_email' => $inbox_address,
            'recipient_email' => $customer_address,
            'subject' => 'Webhook before send response',
            'text_body' => 'Test outbound message.',
            'direction' => 'outbound',
            'visibility' => 'customer',
            'delivery_status' => 'queued',
            'provider_delivery_status' => 'unknown',
            'created_at' => $now,
        ));
        $message_id = (int) $wpdb->insert_id;

        try {
            $request = new WP_REST_Request('POST', '/hccs/v1/webhooks/smtp2go');
            $request->set_header('content-type', 'application/json');
            $request->set_body(wp_json_encode(array(
                'event' => 'delivered',
                'id' => $provider_event_id,
                'message-id' => $provider_message_id,
                'rcpt' => $customer_address,
                'message' => 'SMTP2GO reported delivery before the send API response was stored.',
            )));

            $response = HCCS_Delivery_Webhook::receive($request);
            $this->assertSame(200, $response->get_status());
            $this->assertTrue($response->get_data()['matched']);
            $this->assertSame($message_id, (int) $response->get_data()['message_id']);

            $event = $wpdb->get_row($wpdb->prepare(
                "SELECT message_id,provider_message_id,provider_email_id FROM {$wpdb->prefix}hccs_delivery_events WHERE provider_event_id=%s",
                $provider_event_id
            ), ARRAY_A);
            $this->assertSame($message_id, (int) $event['message_id']);
            $this->assertSame($provider_message_id, $event['provider_message_id']);
            $this->assertNull($event['provider_email_id']);

            $message = $wpdb->get_row($wpdb->prepare(
                "SELECT delivery_status,provider_delivery_status FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $message_id
            ), ARRAY_A);
            $this->assertSame('delivered', $message['delivery_status']);
            $this->assertSame('delivered', $message['provider_delivery_status']);
        } finally {
            $wpdb->delete($wpdb->prefix . 'hccs_delivery_events', array('provider_event_id' => $provider_event_id), array('%s'));
            if ($message_id) $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $message_id), array('%d'));
            if ($thread_id) $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
        }
    }

    public function test_end_to_end_inbound_agent_reply_smtp_delivery_customer_reply_and_closure(): void {
        global $wpdb;
        if (!defined('HCCS_SMTP2GO_API_KEY')) {
            define('HCCS_SMTP2GO_API_KEY', 'test-key-not-a-real-credential');
        }
        if (!defined('HCCS_SMTP2GO_WEBHOOK_TOKEN')) {
            define('HCCS_SMTP2GO_WEBHOOK_TOKEN', 'test-only-smtp2go-webhook-token-0123456789');
        }

        $role = 'hc_support_agent';
        $agent_role = get_role($role);
        if (!$agent_role) {
            add_role($role, 'HelpCenter Support Agent', array(
                'read' => true,
                'hc_agent_portal_access' => true,
                'hck_reply_tickets' => true,
            ));
        } else {
            $agent_role->add_cap('hc_agent_portal_access');
            $agent_role->add_cap('hck_reply_tickets');
        }

        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        $agent_id = self::factory()->user->create(array('role' => $role));
        $team_id = 0;
        $inbox_id = 0;
        $thread_id = 0;
        $outbound_message_id = 0;
        $outbox_id = 0;
        $provider_email_id = 'smtp2go-e2e-' . wp_generate_uuid4();
        $provider_event_id = 'smtp2go-event-e2e-' . wp_generate_uuid4();
        $early_provider_event_id = 'smtp2go-event-early-e2e-' . wp_generate_uuid4();
        $first_provider_message_id = '<e2e-inbound-' . wp_generate_uuid4() . '@example.org>';
        $second_provider_message_id = '<e2e-customer-reply-' . wp_generate_uuid4() . '@example.org>';
        $sender_domain = 'hccs-' . strtolower(wp_generate_password(12, false, false)) . '.example.net';
        $inbox_address = 'support@' . $sender_domain;
        $customer_address = 'lifecycle-customer@example.org';
        $smtp_requests = array();
        $early_webhook_results = array();

        $smtp_mock = static function ($preempt, $args, $url) use (
            &$smtp_requests,
            &$early_webhook_results,
            &$outbound_message_id,
            $provider_email_id,
            $early_provider_event_id,
            $customer_address
        ) {
            if ((string) $url !== 'https://api.smtp2go.com/v3/email/send') {
                return $preempt;
            }
            $smtp_requests[] = array(
                'url' => (string) $url,
                'headers' => $args['headers'] ?? array(),
                'payload' => json_decode((string) ($args['body'] ?? ''), true),
            );

            // Simulate SMTP2GO notifying delivery before its send API response
            // has returned and before provider_email_id can be persisted.
            global $wpdb;
            $stable_message_id = (string) $wpdb->get_var($wpdb->prepare(
                "SELECT provider_message_id FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $outbound_message_id
            ));
            $early_webhook = new WP_REST_Request('POST', '/hccs/v1/webhooks/smtp2go');
            $early_webhook->set_header('content-type', 'application/json');
            $early_webhook->set_body(wp_json_encode(array(
                'event' => 'delivered',
                'id' => $early_provider_event_id,
                'message-id' => $stable_message_id,
                'rcpt' => $customer_address,
                'message' => 'Early delivered event before the send API response.',
            )));
            $early_webhook_results[] = array(
                'message_id' => $stable_message_id,
                'response' => HCCS_Delivery_Webhook::receive($early_webhook),
            );

            return array(
                'headers' => array(),
                'body' => wp_json_encode(array(
                    'data' => array(
                        'succeeded' => 1,
                        'failed' => 0,
                        'email_id' => $provider_email_id,
                    ),
                )),
                'response' => array('code' => 200, 'message' => 'OK'),
                'cookies' => array(),
                'filename' => null,
            );
        };

        try {
            wp_set_current_user($admin_id);
            $created_team = HCCS_Teams::create(array(
                'team_name' => 'End-to-end email lifecycle ' . wp_generate_password(6, false, false),
            ));
            $this->assertNotWPError($created_team);
            $team_id = (int) $created_team;
            $this->assertTrue(HCCS_Teams::save_member($team_id, $agent_id, false, true, 5));
            $this->assertTrue(HCCS_Teams::set_agent_presence($agent_id, 'available', 5));

            $inbox = HCCS_Inboxes::create(array(
                'email_address' => $inbox_address,
                'display_name' => 'End-to-end Support',
                'receiving_enabled' => true,
                'sending_enabled' => true,
                'routing_mode' => 'team',
                'team_id' => $team_id,
            ));
            $this->assertNotWPError($inbox);
            $inbox_id = (int) $inbox['inbox_id'];

            $sender_table = $wpdb->prefix . 'hccs_sender_verifications';
            $now = current_time('mysql', true);
            $this->assertSame(1, $wpdb->insert($sender_table, array(
                'sender_type' => 'domain',
                'sender_value' => $sender_domain,
                'provider_status' => 'verified',
                'provider_data' => wp_json_encode(array('test_fixture' => true)),
                'last_checked_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            )));
            $this->assertTrue(HCCS_Sender_Verification::is_verified_sender($inbox_address));

            do_action('rest_api_init', rest_get_server());

            // 1. Receive a signed inbound email and verify automatic team assignment.
            $first_raw = "From: Lifecycle Customer <{$customer_address}>\r\n"
                . "To: {$inbox_address}\r\n"
                . "Message-ID: {$first_provider_message_id}\r\n"
                . "Subject: End-to-end email lifecycle\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . "I need help with an order. Please reply by email.";
            $first_body = wp_json_encode(array(
                'raw_mime' => base64_encode($first_raw),
                'envelope_recipient' => $inbox_address,
            ));
            $first_timestamp = (string) time();
            $first_request = new WP_REST_Request('POST', '/hccs/v1/inbound');
            $first_request->set_body($first_body);
            $first_request->set_header('content-type', 'application/json');
            $first_request->set_header('x-hccs-timestamp', $first_timestamp);
            $first_request->set_header(
                'x-hccs-signature',
                'sha256=' . hash_hmac('sha256', $first_timestamp . '.' . $first_body, HCCS_INBOUND_WEBHOOK_SECRET)
            );
            $first_response = rest_get_server()->dispatch($first_request);
            $this->assertInstanceOf(WP_REST_Response::class, $first_response);
            $this->assertSame(201, $first_response->get_status(), wp_json_encode($first_response->get_data()));
            $first_data = $first_response->get_data();
            $this->assertTrue($first_data['accepted']);
            $this->assertTrue($first_data['new_thread']);
            $thread_id = (int) $first_data['thread_id'];

            $thread = $wpdb->get_row($wpdb->prepare(
                "SELECT assigned_user_id,assigned_team_id,status FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_id
            ), ARRAY_A);
            $this->assertSame($agent_id, (int) $thread['assigned_user_id']);
            $this->assertSame($team_id, (int) $thread['assigned_team_id']);
            $this->assertSame('open', $thread['status']);

            // Confirm the automatically assigned thread appears in the agent inbox.
            wp_set_current_user($agent_id);
            $agent_list_request = new WP_REST_Request('GET', '/hccs/v1/agent/threads');
            $agent_list_response = rest_get_server()->dispatch($agent_list_request);
            $this->assertInstanceOf(WP_REST_Response::class, $agent_list_response);
            $this->assertSame(200, $agent_list_response->get_status());
            $agent_visible_ids = array_map('intval', wp_list_pluck($agent_list_response->get_data()['items'], 'thread_id'));
            $this->assertContains($thread_id, $agent_visible_ids);

            // 2. The assigned agent replies through the real REST endpoint.
            $reply_request = new WP_REST_Request('POST', '/hccs/v1/agent/threads/' . $thread_id . '/reply');
            $reply_request->set_header('content-type', 'application/json');
            $reply_request->set_body(wp_json_encode(array(
                'body' => 'Thank you for contacting support. We are checking your order now.',
            )));
            $reply_response = rest_get_server()->dispatch($reply_request);
            $this->assertInstanceOf(WP_REST_Response::class, $reply_response);
            $this->assertSame(202, $reply_response->get_status(), wp_json_encode($reply_response->get_data()));
            $this->assertSame('queued', $reply_response->get_data()['delivery_status']);
            $outbound_message_id = (int) $reply_response->get_data()['message_id'];
            $this->assertGreaterThan(0, $outbound_message_id);

            $queued_message = $wpdb->get_row($wpdb->prepare(
                "SELECT direction,visibility,delivery_status,actor_user_id,in_reply_to,references_header,text_body
                 FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $outbound_message_id
            ), ARRAY_A);
            $this->assertSame('outbound', $queued_message['direction']);
            $this->assertSame('customer', $queued_message['visibility']);
            $this->assertSame('queued', $queued_message['delivery_status']);
            $this->assertSame($agent_id, (int) $queued_message['actor_user_id']);
            $this->assertSame($first_provider_message_id, $queued_message['in_reply_to']);
            $this->assertStringContainsString($first_provider_message_id, (string) $queued_message['references_header']);

            $outbox_id = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT outbox_id FROM {$wpdb->prefix}hccs_outbox WHERE aggregate_id=%d AND event_type='email.send'",
                $outbound_message_id
            ));
            $this->assertGreaterThan(0, $outbox_id);

            // 3. Run the actual outbox worker with an intercepted SMTP2GO transport.
            add_filter('pre_http_request', $smtp_mock, 10, 3);
            HCCS_Outbound::process_batch();
            $this->assertCount(1, $smtp_requests, 'The worker should issue one SMTP2GO send request for this fixture.');
            $this->assertCount(1, $early_webhook_results, 'The mocked provider should deliver an event while the send request is in flight.');
            $this->assertSame($outbound_message_id, (int) $early_webhook_results[0]['response']->get_data()['message_id']);
            $this->assertTrue($early_webhook_results[0]['response']->get_data()['matched']);
            $this->assertSame($outbound_message_id, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT message_id FROM {$wpdb->prefix}hccs_delivery_events WHERE provider_event_id=%s",
                $early_provider_event_id
            )));
            $smtp_payload = $smtp_requests[0]['payload'];
            $this->assertSame($customer_address, $smtp_payload['to'][0]);
            $this->assertSame($inbox_address, (string) preg_replace('/^.*<([^>]+)>.*$/', '$1', $smtp_payload['sender']));
            $this->assertSame('Thank you for contacting support. We are checking your order now.', $smtp_payload['text_body']);
            $custom_headers = $smtp_payload['custom_headers'] ?? array();
            $reply_header_values = array();
            foreach ($custom_headers as $custom_header) {
                if (in_array($custom_header['header'] ?? '', array('In-Reply-To', 'References'), true)) {
                    $reply_header_values[$custom_header['header']] = (string) ($custom_header['value'] ?? '');
                }
            }
            $this->assertSame($first_provider_message_id, $reply_header_values['In-Reply-To'] ?? '');
            $this->assertStringContainsString($first_provider_message_id, $reply_header_values['References'] ?? '');
            $this->assertArrayHasKey('X-Smtp2go-Api-Key', $smtp_requests[0]['headers']);

            $sent_message = $wpdb->get_row($wpdb->prepare(
                "SELECT provider_message_id,provider_email_id,delivery_status,provider_delivery_status
                 FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $outbound_message_id
            ), ARRAY_A);
            $this->assertNotEmpty($sent_message['provider_message_id']);
            $this->assertSame($provider_email_id, $sent_message['provider_email_id']);
            // The worker's later API-acceptance update must not overwrite the
            // delivery event that was committed while the HTTP request was in flight.
            $this->assertSame('delivered', $sent_message['delivery_status']);
            $this->assertSame('delivered', $sent_message['provider_delivery_status']);
            $outbox = $wpdb->get_row($wpdb->prepare(
                "SELECT status,attempts FROM {$wpdb->prefix}hccs_outbox WHERE outbox_id=%d",
                $outbox_id
            ), ARRAY_A);
            $this->assertSame('sent', $outbox['status']);
            $this->assertSame(1, (int) $outbox['attempts']);

            // 4. Apply an authenticated SMTP2GO delivered webhook.
            $webhook_request = new WP_REST_Request('POST', '/hccs/v1/webhooks/smtp2go');
            $webhook_request->set_header('content-type', 'application/json');
            $webhook_request->set_header('authorization', 'Bearer ' . HCCS_SMTP2GO_WEBHOOK_TOKEN);
            $webhook_request->set_body(wp_json_encode(array(
                'event' => 'delivered',
                'id' => $provider_event_id,
                'email_id' => $provider_email_id,
                'rcpt' => $customer_address,
                'message' => 'Delivered to recipient mail server.',
                'time' => gmdate('Y-m-d H:i:s', time() + 5),
            )));
            $webhook_response = rest_get_server()->dispatch($webhook_request);
            $this->assertInstanceOf(WP_REST_Response::class, $webhook_response);
            $this->assertSame(200, $webhook_response->get_status(), wp_json_encode($webhook_response->get_data()));
            $delivered = $wpdb->get_row($wpdb->prepare(
                "SELECT delivery_status,provider_delivery_status FROM {$wpdb->prefix}hccs_messages WHERE message_id=%d",
                $outbound_message_id
            ), ARRAY_A);
            $this->assertSame('delivered', $delivered['delivery_status']);
            $this->assertSame('delivered', $delivered['provider_delivery_status']);
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_delivery_events WHERE provider_event_id=%s AND message_id=%d",
                $provider_event_id,
                $outbound_message_id
            )));

            // 5. A customer reply referencing the outbound Message-ID reuses the same thread.
            $second_raw = "From: Lifecycle Customer <{$customer_address}>\r\n"
                . "To: {$inbox_address}\r\n"
                . "Message-ID: {$second_provider_message_id}\r\n"
                . "In-Reply-To: {$sent_message['provider_message_id']}\r\n"
                . "References: {$first_provider_message_id} {$sent_message['provider_message_id']}\r\n"
                . "Subject: Re: End-to-end email lifecycle\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . "Thank you. I have the order details ready.";
            $second_body = wp_json_encode(array(
                'raw_mime' => base64_encode($second_raw),
                'envelope_recipient' => $inbox_address,
            ));
            $second_timestamp = (string) time();
            $second_request = new WP_REST_Request('POST', '/hccs/v1/inbound');
            $second_request->set_body($second_body);
            $second_request->set_header('content-type', 'application/json');
            $second_request->set_header('x-hccs-timestamp', $second_timestamp);
            $second_request->set_header(
                'x-hccs-signature',
                'sha256=' . hash_hmac('sha256', $second_timestamp . '.' . $second_body, HCCS_INBOUND_WEBHOOK_SECRET)
            );
            $second_response = rest_get_server()->dispatch($second_request);
            $this->assertInstanceOf(WP_REST_Response::class, $second_response);
            $this->assertSame(201, $second_response->get_status(), wp_json_encode($second_response->get_data()));
            $second_data = $second_response->get_data();
            $this->assertFalse($second_data['new_thread']);
            $this->assertSame($thread_id, (int) $second_data['thread_id']);
            $after_customer_reply = $wpdb->get_row($wpdb->prepare(
                "SELECT assigned_user_id,status FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",
                $thread_id
            ), ARRAY_A);
            $this->assertSame($agent_id, (int) $after_customer_reply['assigned_user_id']);
            $this->assertSame('open', $after_customer_reply['status']);
            $this->assertSame(2, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_messages WHERE thread_id=%d AND direction='inbound'",
                $thread_id
            )));
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_thread_notifications WHERE thread_id=%d AND user_id=%d AND event_type='customer_reply'",
                $thread_id,
                $agent_id
            )));

            // 6. Agent closure and supervisor reopening follow the existing role boundary.
            $closed = HCCS_Threads::close_for_agent($thread_id, $agent_id);
            $this->assertIsArray($closed);
            $this->assertSame('closed', $closed['status']);
            wp_set_current_user($admin_id);
            $reopened = HCCS_Threads::reopen_for_admin($thread_id);
            $this->assertIsArray($reopened);
            $this->assertSame('open', $reopened['status']);
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hccs_thread_notifications WHERE thread_id=%d AND user_id=%d AND event_type='reopened'",
                $thread_id,
                $agent_id
            )));
            wp_set_current_user($agent_id);
            $closed_again = HCCS_Threads::close_for_agent($thread_id, $agent_id);
            $this->assertIsArray($closed_again);
            $this->assertSame('closed', $closed_again['status']);

        } finally {
            remove_filter('pre_http_request', $smtp_mock, 10);
            wp_set_current_user(0);
            if ($thread_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_thread_notifications', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_messages', array('thread_id' => $thread_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            }
            if ($outbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_outbox', array('outbox_id' => $outbox_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_delivery_events', array('provider_event_id' => $provider_event_id), array('%s'));
            $wpdb->delete($wpdb->prefix . 'hccs_delivery_events', array('provider_event_id' => $early_provider_event_id), array('%s'));
            $inbound_request_ids = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT request_id FROM {$wpdb->prefix}hccs_inbound_events WHERE provider_message_id IN (%s,%s)",
                $first_provider_message_id,
                $second_provider_message_id
            ));
            foreach ($inbound_request_ids as $request_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_inbound_events', array('request_id' => $request_id), array('%s'));
            }
            foreach (array($first_provider_message_id, $second_provider_message_id) as $provider_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_inbound_events', array('provider_message_id' => $provider_id), array('%s'));
            }
            if ($inbox_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_routes', array('inbox_id' => $inbox_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
            }
            if ($team_id) {
                $wpdb->delete($wpdb->prefix . 'hccs_team_members', array('team_id' => $team_id), array('%d'));
                $wpdb->delete($wpdb->prefix . 'hccs_teams', array('team_id' => $team_id), array('%d'));
            }
            $wpdb->delete($wpdb->prefix . 'hccs_agent_presence', array('user_id' => $agent_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_sender_verifications', array('sender_type' => 'domain', 'sender_value' => $sender_domain), array('%s', '%s'));
            wp_delete_user($agent_id);
            wp_delete_user($admin_id);
        }
    }



    public function test_inbound_authentication_ignores_later_cloudflare_header_when_first_header_is_untrusted(): void {
        global $wpdb;
        $address = 'auth-' . str_replace('-', '', wp_generate_uuid4()) . '@example.net';
        $provider_id = '<' . wp_generate_uuid4() . '@example.net>';
        $inbox = HCCS_Inboxes::create(array(
            'email_address' => $address,
            'display_name' => 'Authentication header order test',
            'receiving_enabled' => true,
            'sending_enabled' => true,
            'routing_mode' => 'manual',
        ));
        $this->assertNotWPError($inbox);
        $inbox_id = (int) $inbox['inbox_id'];
        $thread_id = 0;
        $message_id = 0;

        try {
            $raw = "Authentication-Results: attacker.example; spf=pass; dkim=pass; dmarc=pass\r\n"
                . "Authentication-Results: mx.cloudflare.net; spf=pass; dkim=pass; dmarc=pass\r\n"
                . "From: Header Order Customer <header-order@example.org>\r\n"
                . "To: {$address}\r\n"
                . "Message-ID: {$provider_id}\r\n"
                . "Subject: Authentication header order\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
                . "Please check authentication header order.";
            $request = new WP_REST_Request('POST', '/hccs/v1/inbound');
            $request->set_body(wp_json_encode(array(
                'raw_mime' => base64_encode($raw),
                'envelope_recipient' => $address,
            )));

            $response = HCCS_Inbound::receive($request);
            $this->assertInstanceOf(WP_REST_Response::class, $response);
            $this->assertSame(201, $response->get_status());
            $data = $response->get_data();
            $thread_id = (int) $data['thread_id'];
            $message_id = (int) $data['message_id'];

            $event = $wpdb->get_row($wpdb->prepare(
                "SELECT outcome, reason_code, detail_message FROM {$wpdb->prefix}hccs_inbound_events WHERE provider_message_id=%s AND stage='sender_authentication' ORDER BY inbound_event_id DESC LIMIT 1",
                $provider_id
            ), ARRAY_A);
            $this->assertIsArray($event);
            $this->assertSame('unavailable', $event['outcome']);
            $this->assertSame('first_auth_results_not_cloudflare', $event['reason_code']);
            $this->assertStringContainsString('later duplicate fields were ignored', $event['detail_message']);
        } finally {
            $wpdb->delete($wpdb->prefix . 'hccs_inbound_events', array('provider_message_id' => $provider_id), array('%s'));
            if ($message_id) $wpdb->delete($wpdb->prefix . 'hccs_messages', array('message_id' => $message_id), array('%d'));
            if ($thread_id) $wpdb->delete($wpdb->prefix . 'hccs_threads', array('thread_id' => $thread_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'hccs_inboxes', array('inbox_id' => $inbox_id), array('%d'));
        }
    }


}

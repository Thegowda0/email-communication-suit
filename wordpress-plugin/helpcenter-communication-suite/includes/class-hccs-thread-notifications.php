<?php
if (!defined('ABSPATH')) { exit; }

/** Assignment and customer-email notifications, distinct from private staff chat alerts. */
final class HCCS_Thread_Notifications {
    private const EVENTS = array('assigned','reassigned','assignment_removed','customer_reply','reopened','closed','follow_up_due');

    public static function record(int $user_id,int $thread_id,string $event_type,int $actor_user_id=0): bool {
        global $wpdb;
        if($user_id<1||$thread_id<1||!in_array($event_type,self::EVENTS,true))return false;
        if($actor_user_id>0&&$actor_user_id===$user_id)return true;
        if(!get_user_by('id',$user_id))return false;
        return $wpdb->insert($wpdb->prefix.'hccs_thread_notifications',array(
            'user_id'=>$user_id,'thread_id'=>$thread_id,'actor_user_id'=>$actor_user_id?:null,
            'event_type'=>$event_type,'is_read'=>0,'created_at'=>current_time('mysql',true)
        ),array('%d','%d','%d','%s','%d','%s'))!==false;
    }

    public static function assignment_changed(int $thread_id,int $previous_user_id,int $new_user_id,int $actor_user_id=0): void {
        if($new_user_id>0&&$new_user_id!==$previous_user_id)self::record($new_user_id,$thread_id,$previous_user_id>0?'reassigned':'assigned',$actor_user_id);
        if($previous_user_id>0&&$previous_user_id!==$new_user_id)self::record($previous_user_id,$thread_id,'assignment_removed',$actor_user_id);
    }

    public static function customer_reply(int $thread_id): bool {
        global $wpdb;
        $user=(int)$wpdb->get_var($wpdb->prepare("SELECT assigned_user_id FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",$thread_id));
        return $user>0?self::record($user,$thread_id,'customer_reply',0):false;
    }

    public static function notify_assignee(int $thread_id,string $event_type,int $actor_user_id=0): bool {
        global $wpdb;
        if(!in_array($event_type,self::EVENTS,true))return false;
        $user=(int)$wpdb->get_var($wpdb->prepare("SELECT assigned_user_id FROM {$wpdb->prefix}hccs_threads WHERE thread_id=%d",$thread_id));
        return $user>0?self::record($user,$thread_id,$event_type,$actor_user_id):false;
    }

    public static function unread_for_user(int $user_id,int $limit=12): array {
        global $wpdb;
        $p=$wpdb->prefix.'hccs_';$limit=max(1,min(50,$limit));
        $items=$wpdb->get_results($wpdb->prepare(
            "SELECT n.notification_id,n.thread_id,n.event_type,n.created_at,t.subject,t.customer_name,t.customer_email,
                    i.email_address AS inbox_email,actor.display_name AS actor_name
             FROM {$p}thread_notifications n
             INNER JOIN {$p}threads t ON t.thread_id=n.thread_id
             INNER JOIN {$p}inboxes i ON i.inbox_id=t.inbox_id
             LEFT JOIN {$wpdb->users} actor ON actor.ID=n.actor_user_id
             WHERE n.user_id=%d AND n.is_read=0 ORDER BY n.notification_id DESC LIMIT %d",
            $user_id,$limit
        ),ARRAY_A)?:array();
        foreach($items as &$item){$item['notification_label']=self::event_label((string)$item['event_type']);$item['customer_label']=(string)($item['customer_name']?:$item['customer_email']);}
        unset($item);return $items;
    }

    public static function unread_count(int $user_id): int {
        global $wpdb;return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}hccs_thread_notifications WHERE user_id=%d AND is_read=0",$user_id));
    }
    public static function latest_id(int $user_id): int {
        global $wpdb;return (int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(notification_id),0) FROM {$wpdb->prefix}hccs_thread_notifications WHERE user_id=%d",$user_id));
    }

    public static function mark_read(int $user_id,array $notification_ids=array(),bool $all=false,int $thread_id=0): int|WP_Error {
        global $wpdb;if($user_id<1)return new WP_Error('hccs_thread_notification_user',__('A valid notification owner is required.','helpcenter-communication-suite'),array('status'=>400));
        $table=$wpdb->prefix.'hccs_thread_notifications';$now=current_time('mysql',true);
        if($all)$updated=$wpdb->query($wpdb->prepare("UPDATE {$table} SET is_read=1,read_at=%s WHERE user_id=%d AND is_read=0",$now,$user_id));
        elseif($thread_id>0)$updated=$wpdb->update($table,array('is_read'=>1,'read_at'=>$now),array('user_id'=>$user_id,'thread_id'=>$thread_id,'is_read'=>0),array('%d','%s'),array('%d','%d','%d'));
        else{
            $ids=array_values(array_unique(array_filter(array_map('absint',$notification_ids))));
            if(!$ids||count($ids)>100)return new WP_Error('hccs_thread_notification_ids',__('Select between 1 and 100 notifications, or mark all as read.','helpcenter-communication-suite'),array('status'=>400));
            $marks=implode(',',array_fill(0,count($ids),'%d'));
            $updated=$wpdb->query($wpdb->prepare("UPDATE {$table} SET is_read=1,read_at=%s WHERE user_id=%d AND is_read=0 AND notification_id IN ({$marks})",array_merge(array($now,$user_id),$ids)));
        }
        return $updated===false?new WP_Error('hccs_thread_notification_update',__('Could not update email notifications.','helpcenter-communication-suite'),array('status'=>500)):(int)$updated;
    }
    public static function mark_thread_read(int $user_id,int $thread_id): void { self::mark_read($user_id,array(),false,$thread_id); }
    public static function event_label(string $event): string {
        $labels=array('assigned'=>__('New conversation assigned to you','helpcenter-communication-suite'),'reassigned'=>__('Conversation reassigned to you','helpcenter-communication-suite'),'assignment_removed'=>__('Conversation reassigned away from you','helpcenter-communication-suite'),'customer_reply'=>__('New customer email received','helpcenter-communication-suite'),'reopened'=>__('Conversation reopened','helpcenter-communication-suite'),'closed'=>__('Conversation closed','helpcenter-communication-suite'),'follow_up_due'=>__('Scheduled follow-up is due','helpcenter-communication-suite'));
        return $labels[$event]??__('Email conversation updated','helpcenter-communication-suite');
    }
}

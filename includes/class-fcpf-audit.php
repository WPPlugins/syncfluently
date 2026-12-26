<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_Audit {
    private const SCHEMA='1';
    public static function table():string{global $wpdb;return $wpdb->prefix.'fcpf_fulfillment_audit';}
    public static function install(): bool { return self::verify_schema(true); }
    private static function verify_schema(bool $force = false): bool {
        global $wpdb;
        $t = self::table();
        $cc = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $t (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 order_id bigint unsigned NOT NULL,
 invoice_no varchar(100) NOT NULL DEFAULT '',
 user_id bigint unsigned NOT NULL DEFAULT 0,
 username varchar(60) NOT NULL DEFAULT '',
 display_name varchar(250) NOT NULL DEFAULT '',
 action varchar(32) NOT NULL DEFAULT '',
 result varchar(16) NOT NULL DEFAULT '',
 message varchar(500) NOT NULL DEFAULT '',
 created_at bigint unsigned NOT NULL,
 PRIMARY KEY  (id),
 KEY order_created (order_id,created_at),
 KEY user_created (user_id,created_at),
 KEY action_created (action,created_at),
 KEY result_created (result,created_at),
 KEY created_at (created_at)
) $cc;";
        return FCPF_Schema::ensure($t, $sql, 'fcpf_audit_schema_version', self::SCHEMA,
            [
            'id' => ['bigint unsigned', false, null, true],
            'order_id' => ['bigint unsigned', false, null, false],
            'invoice_no' => ['varchar(100)', false, '', false],
            'user_id' => ['bigint unsigned', false, '0', false],
            'username' => ['varchar(60)', false, '', false],
            'display_name' => ['varchar(250)', false, '', false],
            'action' => ['varchar(32)', false, '', false],
            'result' => ['varchar(16)', false, '', false],
            'message' => ['varchar(500)', false, '', false],
            'created_at' => ['bigint unsigned', false, null, false]
            ],
            [
            'PRIMARY' => [['id'], true],
            'order_created' => [['order_id','created_at'], false],
            'user_created' => [['user_id','created_at'], false],
            'action_created' => [['action','created_at'], false],
            'result_created' => [['result','created_at'], false],
            'created_at' => [['created_at'], false]
            ], $force);
    }
    public static function ensure(): bool {
        if (!self::verify_schema()) return false;
        return true;
    }
    public static function record_user_action(int $orderId,string $action,$result,string $message=''):void{
        if($orderId<1)return;$user=wp_get_current_user();$invoice='';
        if(class_exists('FluentCart\\App\\Models\\Order')){$order=\FluentCart\App\Models\Order::find($orderId);if($order)$invoice=trim((string)($order->invoice_no??''));}
        self::record(['order_id'=>$orderId,'invoice_no'=>$invoice,'user_id'=>(int)$user->ID,'username'=>(string)$user->user_login,'display_name'=>(string)$user->display_name,'action'=>$action,'result'=>is_wp_error($result)?'failure':'success','message'=>is_wp_error($result)?'Error code: '.sanitize_key($result->get_error_code()):$message]);
    }
    public static function record(array $data):void{
        global $wpdb;$orderId=(int)($data['order_id']??0);if($orderId<1)return;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Append to the dedicated fulfillment audit table.
        $wpdb->insert(self::table(),[
            'order_id'=>$orderId,'invoice_no'=>sanitize_text_field((string)($data['invoice_no']??'')),'user_id'=>(int)($data['user_id']??0),
            'username'=>sanitize_user((string)($data['username']??''),true),'display_name'=>sanitize_text_field((string)($data['display_name']??'')),
            'action'=>sanitize_key((string)($data['action']??'')),'result'=>sanitize_key((string)($data['result']??'')),
            'message'=>substr(sanitize_text_field((string)($data['message']??'')),0,500),'created_at'=>(int)($data['created_at']??time())
        ],['%d','%s','%d','%s','%s','%s','%s','%s','%d']);
    }
    public static function latest_for_orders(array $orderIds):array{
        global $wpdb;$ids=array_values(array_unique(array_filter(array_map('intval',$orderIds))));if(!$ids)return[];$t=self::table();$ph=implode(',',array_fill(0,count($ids),'%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The IN list contains only generated %d placeholders, one per integer ID; the two table identifiers precede the IDs in the argument array. Latest audit records must reflect current fulfillment events.
        $rows=$wpdb->get_results($wpdb->prepare("SELECT a.* FROM %i a INNER JOIN (SELECT order_id, MAX(id) latest_id FROM %i WHERE order_id IN ($ph) GROUP BY order_id) x ON a.id=x.latest_id",array_merge([$t,$t],$ids)),ARRAY_A);$out=[];foreach((array)$rows as $row)$out[(int)$row['order_id']]=$row;return$out;
    }
    /**
     * Delete only detached audit history, never records linked to a native
     * order or an active/submitted connector fulfillment.
     * @return int|WP_Error
     */
    public static function purge(int $days,int $batch=5000){
        if (!in_array($days,[7,14,30,60,90,180,365],true)) return new WP_Error('invalid_retention','Invalid audit retention period.');
        if (!self::ensure() || !FCPF_Order_Store::ensure()) return new WP_Error('audit_schema_failed','The audit or order table is not ready.');
        $batch=max(100,min(5000,$batch));global $wpdb;$cut=time()-($days*DAY_IN_SECONDS);$t=self::table();$total=0;
        $orders=FCPF_Order_Store::table();$fc=$wpdb->prefix.'fct_orders';
        for($i=0;$i<10;$i++){
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention checks current order and fulfillment references atomically.
            $deleted=$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE created_at<%d AND NOT EXISTS (SELECT 1 FROM %i f WHERE f.id=%i.order_id) AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.order_id=%i.order_id AND NOT (o.state='cancelled' AND (o.printful_order_id IS NULL OR o.printful_order_id=0) AND o.scheduled_at IS NULL AND o.submitted_at IS NULL AND o.shipped_at IS NULL AND o.attention_at IS NULL AND o.monitor_started_at IS NULL AND o.attention_type='' AND o.printful_status='' AND o.updated_at<%d)) ORDER BY id ASC LIMIT %d",$t,$cut,$fc,$t,$orders,$t,$cut,$batch));
            if ($deleted===false) return new WP_Error('audit_retention_failed','Audit cleanup failed. Earlier completed batches, if any, remain deleted.');
            $total+=(int)$deleted;
            if($deleted<$batch)break;
        }
        return $total;
    }
}

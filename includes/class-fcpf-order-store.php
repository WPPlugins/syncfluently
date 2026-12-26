<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_Order_Store {
    private const SCHEMA='4';
    public static function table():string{global $wpdb;return $wpdb->prefix.'fcpf_orders';}
    public static function install(): bool { return self::verify_schema(true); }
    private static function verify_schema(bool $force = false): bool {
        global $wpdb;
        $t = self::table();
        $cc = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $t (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 order_id bigint unsigned NOT NULL,
 invoice_no varchar(100) NOT NULL DEFAULT '',
 state varchar(32) NOT NULL DEFAULT 'not_submitted',
 printful_order_id bigint unsigned NULL,
 external_id varchar(100) NOT NULL DEFAULT '',
 printful_status varchar(64) NOT NULL DEFAULT '',
 attention_type varchar(64) NOT NULL DEFAULT '',
 attention_reason text NULL,
 attention_at bigint unsigned NULL,
 shipped_at bigint unsigned NULL,
 scheduled_at bigint unsigned NULL,
 submitted_at bigint unsigned NULL,
 monitor_started_at bigint unsigned NULL,
 updated_at bigint unsigned NOT NULL,
 created_at bigint unsigned NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY order_id (order_id),
 KEY state (state),
 KEY printful_order_id (printful_order_id),
 KEY external_id (external_id),
 KEY attention_type (attention_type),
 KEY attention_at (attention_at),
 KEY shipped_at (shipped_at),
 KEY created_at (created_at),
 KEY scheduled_at (scheduled_at),
 KEY submitted_at (submitted_at),
 KEY monitor_started_at (monitor_started_at)
) $cc;";
        return FCPF_Schema::ensure($t, $sql, 'fcpf_schema_version', self::SCHEMA,
            [
            'id' => ['bigint unsigned', false, null, true],
            'order_id' => ['bigint unsigned', false, null, false],
            'invoice_no' => ['varchar(100)', false, '', false],
            'state' => ['varchar(32)', false, 'not_submitted', false],
            'printful_order_id' => ['bigint unsigned', true, null, false],
            'external_id' => ['varchar(100)', false, '', false],
            'printful_status' => ['varchar(64)', false, '', false],
            'attention_type' => ['varchar(64)', false, '', false],
            'attention_reason' => ['text', true, null, false],
            'attention_at' => ['bigint unsigned', true, null, false],
            'shipped_at' => ['bigint unsigned', true, null, false],
            'scheduled_at' => ['bigint unsigned', true, null, false],
            'submitted_at' => ['bigint unsigned', true, null, false],
            'monitor_started_at' => ['bigint unsigned', true, null, false],
            'updated_at' => ['bigint unsigned', false, null, false],
            'created_at' => ['bigint unsigned', false, null, false]
            ],
            [
            'PRIMARY' => [['id'], true],
            'order_id' => [['order_id'], true],
            'state' => [['state'], false],
            'printful_order_id' => [['printful_order_id'], false],
            'external_id' => [['external_id'], false],
            'attention_type' => [['attention_type'], false],
            'attention_at' => [['attention_at'], false],
            'shipped_at' => [['shipped_at'], false],
            'created_at' => [['created_at'], false],
            'scheduled_at' => [['scheduled_at'], false],
            'submitted_at' => [['submitted_at'], false],
            'monitor_started_at' => [['monitor_started_at'], false]
            ], $force);
    }
    public static function ensure(): bool {
        if (!self::verify_schema()) return false;
        if (!get_option('fcpf_attention_safety_started_at')) update_option('fcpf_attention_safety_started_at', time(), false);
        return true;
    }
    public static function sync($order):void{if(!$order||empty($order->id))return;global $wpdb;$now=time();$id=(int)$order->id;$state=sanitize_key((string)$order->getMeta('fcpf_transmission_state','not_submitted'));$pf=(int)$order->getMeta('fcpf_printful_order_id',0);$scheduled=(int)$order->getMeta('fcpf_scheduled_for',0);$submitted=(int)$order->getMeta('fcpf_submitted_at',0);$monitorStarted=(int)$order->getMeta('fcpf_printful_monitor_started_at',$submitted);$created=!empty($order->created_at)?strtotime((string)$order->created_at):$now;if(!$created)$created=$now;$attentionType=sanitize_key((string)$order->getMeta('fcpf_printful_attention_type',''));$attentionReason=sanitize_text_field((string)$order->getMeta('fcpf_printful_attention_reason',''));$attentionAt=(int)$order->getMeta('fcpf_printful_attention_at',0);$shippedAt=(int)$order->getMeta('fcpf_package_shipped_at',0);$data=['order_id'=>$id,'invoice_no'=>sanitize_text_field((string)($order->invoice_no??'')),'state'=>$state?:'not_submitted','printful_order_id'=>$pf?:null,'external_id'=>'fc_'.$id,'printful_status'=>sanitize_text_field((string)$order->getMeta('fcpf_printful_status','')),'attention_type'=>$attentionType,'attention_reason'=>$attentionReason?:null,'attention_at'=>$attentionAt?:null,'shipped_at'=>$shippedAt?:null,'scheduled_at'=>$scheduled?:null,'submitted_at'=>$submitted?:null,'monitor_started_at'=>$monitorStarted?:null,'updated_at'=>$now,'created_at'=>$created];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh existence check against custom fulfillment index before write.
        $exists=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE order_id=%d",self::table(),$id));if($exists){
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update custom fulfillment index; no native WordPress entity API.
        $wpdb->update(self::table(),$data,['order_id'=>$id]);
        }else{
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert custom fulfillment index record.
        $wpdb->insert(self::table(),$data);
        }}
    public static function row_for_order(int $orderId):?array{global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh fulfillment state required for order reconciliation and submission safeguards.
        $r=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE order_id=%d',self::table(),$orderId),ARRAY_A);return is_array($r)?$r:null;}
    public static function fulfillment_id(int $orderId):int{$r=self::row_for_order($orderId);return (int)($r['id']??0);}
    public static function counts():array{global $wpdb;$t=self::table();$fc=$wpdb->prefix.'fct_orders';$now=time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live dashboard aggregates join custom fulfillment index and FluentCart orders.
        $rows=$wpdb->get_results($wpdb->prepare("SELECT idx.state state, COUNT(*) c FROM %i idx INNER JOIN %i fc ON fc.id=idx.order_id GROUP BY idx.state",$t,$fc),ARRAY_A);$out=['scheduled'=>0,'awaiting_approval'=>0,'overdue'=>0,'error'=>0,'sent'=>0,'cancelled'=>0,'attention'=>0];foreach((array)$rows as $r)$out[(string)$r['state']]=(int)$r['c'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Time-sensitive overdue count must reflect current orders.
        $out['overdue']=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i idx INNER JOIN %i fc ON fc.id=idx.order_id WHERE idx.state='scheduled' AND idx.scheduled_at IS NOT NULL AND idx.scheduled_at<=%d",$t,$fc,$now));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live attention count must reflect current fulfillment state.
        $out['attention']=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i idx INNER JOIN %i fc ON fc.id=idx.order_id WHERE idx.attention_type<>''",$t,$fc));return $out;}
    // Local retention. Preserve every record tied to an existing order or audit trail.
    public static function manual_cleanup(int $days=90){if(!in_array($days,[90,180,365],true))return new WP_Error('invalid_retention','Invalid order retention period.');global $wpdb;$t=self::table();$fc=$wpdb->prefix.'fct_orders';$audit=FCPF_Audit::table();$cut=time()-$days*DAY_IN_SECONDS;
        
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Manual maintenance checks current order and audit references atomically.
        $deleted=$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE state='cancelled' AND (printful_order_id IS NULL OR printful_order_id=0) AND scheduled_at IS NULL AND submitted_at IS NULL AND shipped_at IS NULL AND attention_at IS NULL AND monitor_started_at IS NULL AND attention_type='' AND printful_status='' AND updated_at<%d AND NOT EXISTS (SELECT 1 FROM %i f WHERE f.id=%i.order_id) AND NOT EXISTS (SELECT 1 FROM %i a WHERE a.order_id=%i.order_id) LIMIT 500",$t,$cut,$fc,$t,$audit,$t));
        return $deleted===false?new WP_Error('maintenance_failed','Order maintenance failed. No further cleanup was attempted.'):(int)$deleted;
    }
}

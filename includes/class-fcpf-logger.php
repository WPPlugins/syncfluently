<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_Logger {
    private const LEGACY_OPTION='fcpf_rc9_logs';
    private const SCHEMA='1';
    public static function table():string{global $wpdb;return $wpdb->prefix.'fcpf_logs';}
    public static function install(): bool { return self::verify_schema(true); }
    private static function verify_schema(bool $force = false): bool {
        global $wpdb;
        $t = self::table();
        $cc = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $t (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 created_at bigint unsigned NOT NULL,
 level varchar(20) NOT NULL DEFAULT 'info',
 subsystem varchar(40) NOT NULL DEFAULT 'general',
 message text NOT NULL,
 context longtext NULL,
 fulfillment_id bigint unsigned NULL,
 order_id bigint unsigned NULL,
 invoice_no varchar(100) NOT NULL DEFAULT '',
 external_id varchar(100) NOT NULL DEFAULT '',
 printful_order_id bigint unsigned NULL,
 PRIMARY KEY  (id),
 KEY created_at (created_at),
 KEY level (level),
 KEY subsystem (subsystem),
 KEY fulfillment_id (fulfillment_id),
 KEY order_id (order_id),
 KEY invoice_no (invoice_no),
 KEY external_id (external_id),
 KEY printful_order_id (printful_order_id)
) $cc;";
        return FCPF_Schema::ensure($t, $sql, 'fcpf_log_schema_version', self::SCHEMA,
            [
            'id' => ['bigint unsigned', false, null, true],
            'created_at' => ['bigint unsigned', false, null, false],
            'level' => ['varchar(20)', false, 'info', false],
            'subsystem' => ['varchar(40)', false, 'general', false],
            'message' => ['text', false, null, false],
            'context' => ['longtext', true, null, false],
            'fulfillment_id' => ['bigint unsigned', true, null, false],
            'order_id' => ['bigint unsigned', true, null, false],
            'invoice_no' => ['varchar(100)', false, '', false],
            'external_id' => ['varchar(100)', false, '', false],
            'printful_order_id' => ['bigint unsigned', true, null, false]
            ],
            [
            'PRIMARY' => [['id'], true],
            'created_at' => [['created_at'], false],
            'level' => [['level'], false],
            'subsystem' => [['subsystem'], false],
            'fulfillment_id' => [['fulfillment_id'], false],
            'order_id' => [['order_id'], false],
            'invoice_no' => [['invoice_no'], false],
            'external_id' => [['external_id'], false],
            'printful_order_id' => [['printful_order_id'], false]
            ], $force);
    }
    public static function ensure(): bool {
        if (!self::verify_schema()) return false;
        return self::migrate_legacy();
    }
    private static function migrate_legacy(): bool {
        if (get_option('fcpf_log_legacy_migrated')) return true;
        $logs = get_option(self::LEGACY_OPTION, null);
        if (!is_array($logs) || !$logs) {
            update_option('fcpf_log_legacy_migrated', 1, false);
            return true;
        }
        // Keep original data if any database write fails. Duplicate diagnostic
        // entries after an interrupted migration are preferable to lost records.
        foreach ($logs as $log) {
            if (!is_array($log)) continue;
            if (!self::insert((int)($log['time'] ?? time()), (string)($log['level'] ?? 'info'), (string)($log['message'] ?? ''), (array)($log['context'] ?? []))) return false;
        }
        update_option('fcpf_log_legacy_migrated', 1, false);
        if (!get_option('fcpf_log_legacy_migrated')) return false;
        delete_option(self::LEGACY_OPTION);
        return true;
    }
    public static function write(string $level,string $message,array $context=[]):void{
        // Keep operational logs actionable; order and fulfillment audit trails are separate.
        $level=sanitize_key($level);
        if($level!=='error')return;
        if(!self::ensure())return;
        self::insert(time(),$level,$message,$context);
    }
    private static function insert(int $time,string $level,string $message,array $context):bool{global $wpdb;$clean=self::clean($context);$sub=sanitize_key((string)($clean['subsystem']??'general'))?:'general';$refs=self::refs($clean);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom log table append; no WordPress entity API exists.
        return false !== $wpdb->insert(self::table(),['created_at'=>$time?:time(),'level'=>sanitize_key($level)?:'info','subsystem'=>$sub,'message'=>self::redact_text($message),'context'=>wp_json_encode($clean),'fulfillment_id'=>$refs['fulfillment_id']?:null,'order_id'=>$refs['order_id']?:null,'invoice_no'=>$refs['invoice_no'],'external_id'=>$refs['external_id'],'printful_order_id'=>$refs['printful_order_id']?:null]);}
    private static function refs(array $c):array{$order=(int)($c['order_id']??0);$external=sanitize_text_field((string)($c['external_id']??$c['connector_reference']??''));if(!$order&&preg_match('/^fc_(\d+)$/',$external,$m))$order=(int)$m[1];$row=$order&&class_exists('FCPF_Order_Store')?FCPF_Order_Store::row_for_order($order):null;return['fulfillment_id'=>(int)($c['fulfillment_id']??($row['id']??0)),'order_id'=>$order?:((int)($row['order_id']??0)),'invoice_no'=>sanitize_text_field((string)($c['invoice_no']??($row['invoice_no']??''))),'external_id'=>$external?:sanitize_text_field((string)($row['external_id']??($order?'fc_'.$order:''))),'printful_order_id'=>(int)($c['printful_order_id']??($row['printful_order_id']??0))];}
    public static function query(string $sub='',string $level='',string $search='',int $page=1,int $per=50):array{global $wpdb;$t=self::table();$where=[];$args=[];if($sub!==''){$where[]='subsystem=%s';$args[]=$sub;}if($level!==''){$where[]='level=%s';$args[]=$level;}if($search!==''){$raw=trim($search);$like='%'.$wpdb->esc_like($raw).'%';$parts=['message LIKE %s','invoice_no LIKE %s','external_id LIKE %s'];$sa=[$like,$like,$like];if(preg_match('/^FCPF-(\d+)$/i',$raw,$m)){$parts[]='fulfillment_id=%d';$sa[]=(int)$m[1];}if(ctype_digit($raw)){$parts[]='order_id=%d';$sa[]=(int)$raw;$parts[]='printful_order_id=%d';$sa[]=(int)$raw;$parts[]='fulfillment_id=%d';$sa[]=(int)$raw;}$where[]='('.implode(' OR ',$parts).')';array_push($args,...$sa);}$w=$where?' WHERE '.implode(' AND ',$where):'';$count="SELECT COUNT(*) FROM %i$w";
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed filter clauses and generated placeholders only; all search values and identifiers are prepared. Custom log count reflects newly recorded errors.
        $total=(int)$wpdb->get_var($wpdb->prepare($count,array_merge([$t],$args)));$qa=array_merge([$t],$args);$qa[]=$per;$qa[]=max(0,($page-1)*$per);$sql="SELECT * FROM %i$w ORDER BY id DESC LIMIT %d OFFSET %d";
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed filter clauses and generated placeholders only; all search values and identifiers are prepared. Custom log list reflects newly recorded errors.
        $rows=$wpdb->get_results($wpdb->prepare($sql,$qa),ARRAY_A);$rows=is_array($rows)?$rows:[];foreach($rows as &$r){$r['time']=(int)$r['created_at'];$r['context']=json_decode((string)$r['context'],true)?:[];}return['rows'=>$rows,'total'=>$total];}
    public static function all():array{return self::query('','','',1,500)['rows'];}
    public static function clear(){global $wpdb;if(!self::ensure())return new WP_Error('log_schema_failed','The log table is not ready.');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit log deletion must execute against the custom table.
        $result=$wpdb->query($wpdb->prepare('DELETE FROM %i',self::table()));return $result===false?new WP_Error('log_clear_failed','Unable to clear logs.'):(int)$result;}
    /** @return int|WP_Error */
    public static function purge(int $days){
        if (!in_array($days,[7,14,30,60,90,180,365],true)) return new WP_Error('invalid_retention','Invalid log retention period.');
        if (!self::ensure()) return new WP_Error('log_schema_failed','The log table is not ready.');
        global $wpdb;$cut=time()-$days*DAY_IN_SECONDS;$batch=5000;$total=0;
        for($i=0;$i<10;$i++){
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded retention deletion must execute against the custom table.
            $deleted=$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at<%d ORDER BY id ASC LIMIT %d',self::table(),$cut,$batch));
            if($deleted===false) return new WP_Error('log_retention_failed','Log cleanup failed. Earlier completed batches, if any, remain deleted.');
            $total+=(int)$deleted;
            if($deleted<$batch)break;
        }
        return $total;
    }
    /** Redact likely secrets and personal identifiers in arbitrary supplier error text. */
    private static function redact_text(string $value):string {
        $value=sanitize_text_field($value);
        $value=preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/-]+/i','Bearer [redacted]',$value);
        $value=preg_replace('/([?&](?:token|secret|key|code|authorization|password|access_token|refresh_token)=)[^\s&]+/i','$1[redacted]',$value);
        $value=preg_replace('/\b[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}\b/i','[email redacted]',$value);
        $value=preg_replace('/\b(?:sk|pk)_(?:live|test)_[A-Za-z0-9]+\b/i','[credential redacted]',$value);
        return substr($value,0,500);
    }
    private static function clean($value){if(is_array($value)){$out=[];foreach($value as $k=>$v){$key=sanitize_key((string)$k);if(in_array($key,['oauth_access_token','access_token','oauth_refresh_token','refresh_token','client_secret','oauth_client_secret','authorization','payment_data','password','secret','email','customer_email','phone','phone_number','name','first_name','last_name','full_name','address1','address2','address_1','address_2','street','street1','street2','zip','zipcode','postal_code','postalcode','recipient','customer','billing_address','shipping_address','response','request','payload','company','city','state','country','tracking_url'],true))$out[$key]='[redacted]';else$out[$key]=self::clean($v);}return$out;}if(is_bool($value)||is_int($value)||is_float($value)||$value===null)return$value;$v=(string)$value;if(strlen($v)>500)$v=substr($v,0,500).'…';return self::redact_text($v);}
}

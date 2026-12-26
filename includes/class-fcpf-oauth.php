<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_OAuth {
    private const BROKER='https://printfluently.com/wp-json/printfluently/v1/oauth';
    private const PENDING='fcpf_oauth_broker_pending';
    private static ?self $instance=null;
    public static function instance(): self { return self::$instance ??= new self(); }
    private function __construct(){
        add_action('rest_api_init',[$this,'routes']);
        add_action('admin_post_fcpf_oauth_start',[$this,'start']);
    }
    public function routes():void {
        register_rest_route('fcpf/v1','/oauth/callback',['methods'=>'GET','callback'=>[$this,'callback'],'permission_callback'=>static function(){return self::has_pending()?true:new WP_Error('fcpf_oauth_pending','No active authorization request.',['status'=>403]);}]);
    }
    public static function redirect_url():string { return rest_url('fcpf/v1/oauth/callback'); }
    public static function is_connected():bool { $s=FCPF_API::settings(); return self::stored_token($s,'oauth_access_token')!=='' && self::stored_token($s,'oauth_refresh_token')!==''; }
    private static function stored_token(array $s,string $key):string { return FCPF_Security::decrypt((string)($s[$key]??'')); }
    private static function broker_url(string $path):string { return self::BROKER.'/'.ltrim($path,'/'); }
    private static function proof():string { return rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'='); }
    public static function connect_url() {
        if (!current_user_can('manage_options')) return new WP_Error('forbidden','Permission denied.');
        return wp_nonce_url(admin_url('admin-post.php?action=fcpf_oauth_start'),'fcpf_oauth_start');
    }
    public function start():void {
        if (!current_user_can('manage_options')) wp_die('Permission denied.');
        check_admin_referer('fcpf_oauth_start');
        // The broker callback does not identify an administrator. Until the broker
        // supports session identifiers, prevent a second administrator from
        // replacing an in-flight proof and invalidating the first connection.
        $existing=get_transient(self::PENDING);
        if(is_array($existing)&&!empty($existing['proof'])) {
            $this->back('A Printful connection is already in progress. Please finish it or wait up to 10 minutes before trying again.','warning');
        }
        $proof=self::proof();
        set_transient(self::PENDING,['proof'=>$proof,'user_id'=>get_current_user_id(),'created'=>time()],10*MINUTE_IN_SECONDS);
        $response=wp_remote_post(self::broker_url('start'),['timeout'=>30,'redirection'=>0,'headers'=>['Accept'=>'application/json'],'body'=>[
            'site_url'=>home_url('/'),'return_url'=>self::redirect_url(),'proof'=>$proof,'edition'=>'free',
        ]]);
        if (is_wp_error($response)) { delete_transient(self::PENDING); $this->back('Unable to reach the Printfluently connection service. Please try again.','error'); }
        $status=(int)wp_remote_retrieve_response_code($response);$json=json_decode(wp_remote_retrieve_body($response),true);
        $url=is_array($json)?esc_url_raw((string)($json['authorization_url']??'')):'';
        if($status<200||$status>=300||$url===''||strtolower((string)wp_parse_url($url,PHP_URL_SCHEME))!=='https'||strtolower((string)wp_parse_url($url,PHP_URL_HOST))!=='www.printful.com'){
            delete_transient(self::PENDING);
            $this->back('Printful connection could not be started. Please try again.','error');
        }
        // Allow only the verified Printful authorization host for this redirect.
        $allow_printful=static function(array $hosts):array { $hosts[]='www.printful.com'; return $hosts; };
        add_filter('allowed_redirect_hosts',$allow_printful);
        $redirected=wp_safe_redirect($url,302,'Printfluently');
        remove_filter('allowed_redirect_hosts',$allow_printful);
        if(!$redirected){delete_transient(self::PENDING);$this->back('Printful authorization redirect failed.','error');}
        exit;
    }
    public function callback(WP_REST_Request $r) {
        $pending=get_transient(self::PENDING);
        if(!is_array($pending)||empty($pending['proof'])) return new WP_REST_Response(['success'=>false,'message'=>'Invalid or expired Printfluently connection request.'],400);
        $result=sanitize_key((string)$r->get_param('fcpf_oauth'));
        if($result==='cancelled'){return new WP_REST_Response(['success'=>false,'message'=>'Authorization cancellation must be confirmed from the original connection session.'],400);}
        if($result!=='claim'){
            $reason=sanitize_key((string)$r->get_param('reason'));
            // Never reflect unauthenticated broker_error text into an admin redirect.
            // An unauthenticated callback must never cancel a pending connection.
            if($reason==='token_exchange')$msg='Printful authorization succeeded, but the secure token exchange failed.'.' Check the Printfluently connection service for the exact broker status.';
            elseif($reason==='missing_code')$msg='Printful returned without an authorization code. Please try again.';
            else $msg='Printful connection failed. Please restart authorization.';
            return new WP_REST_Response(['success'=>false,'message'=>$msg],400);
        }
        $claim=sanitize_text_field((string)$r->get_param('claim'));
        if($claim===''){return new WP_REST_Response(['success'=>false,'message'=>'Missing authorization claim.'],400);}
        $response=wp_remote_post(self::broker_url('claim'),['timeout'=>30,'redirection'=>0,'headers'=>['Accept'=>'application/json'],'body'=>[
            'claim'=>$claim,'proof'=>(string)$pending['proof'],'site_url'=>home_url('/'),
        ]]);
        if(is_wp_error($response))$this->back('Unable to complete the Printful connection. Please try again.','error');
        $status=(int)wp_remote_retrieve_response_code($response);$json=json_decode(wp_remote_retrieve_body($response),true);$tokens=is_array($json)?($json['tokens']??null):null;
        if($status<200||$status>=300||!is_array($tokens)||empty($tokens['access_token']))$this->back('Printful connection could not be completed. Please reconnect.','error');
        try {
            self::store_tokens($tokens);
            delete_transient('fcpf_admin_catalog_snapshot_v1');delete_transient('fcpf_admin_catalog_fallback_v1');delete_option('fcpf_catalog_last_snapshot');delete_transient('fcpf_catalog_rate_until');delete_option('fcpf_catalog_import_job');
        } catch (Throwable $error) {
            // Do not expose credential material or broker responses in the URL or logs.
            $this->back('Unable to securely save the connection. Please try again.','error');
        }
        delete_transient(self::PENDING);
        $webhook=FCPF_Webhooks::ensure_registered();
        $notice=is_wp_error($webhook)?'Printful connected. Webhooks still need attention: '.$webhook->get_error_message():'Printful connected successfully.';
        $this->back($notice,is_wp_error($webhook)?'warning':'success');
    }
    private static function store_tokens(array $tokens):string {
        if(empty($tokens['refresh_token']) && !self::is_connected())throw new RuntimeException('Refresh authorization missing.');
        $s=FCPF_API::settings();$access=FCPF_Security::encrypt((string)$tokens['access_token']);
        if($access==='')throw new RuntimeException('Credential encryption is unavailable.');
        $s['oauth_access_token']=$access;
        if(!empty($tokens['refresh_token'])){ $refresh=FCPF_Security::encrypt((string)$tokens['refresh_token']);if($refresh==='')throw new RuntimeException('Credential encryption is unavailable.');$s['oauth_refresh_token']=$refresh; }
        $s['oauth_expires_at']=(int)($tokens['expires_at']??(time()+(int)($tokens['expires_in']??3600)));

        FCPF_API::save_settings($s);
        $stored=FCPF_API::settings();
        if(!hash_equals($access,(string)$stored['oauth_access_token']) || !hash_equals((string)$s['oauth_refresh_token'],(string)$stored['oauth_refresh_token']) || (int)$stored['oauth_expires_at']!==(int)$s['oauth_expires_at'])throw new RuntimeException('Credential storage verification failed.');
        delete_option('fcpf_printful_store_currency');return (string)$tokens['access_token'];
    }
    public static function refresh_access_token(bool $force=false) {
        $s=FCPF_API::settings();$token=self::stored_token($s,'oauth_access_token');$expires=(int)($s['oauth_expires_at']??0);
        if(!$force&&$token!==''&&$expires>time()+300)return $token;
        global $wpdb;
        $lock='fcpf_oauth_'.substr(hash('sha256',DB_NAME.':'.$wpdb->prefix),0,40);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize credential renewal across requests; cached locks are unsafe.
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1)return new WP_Error('oauth_busy','Authorization renewal is in progress. Please retry shortly.');
        try {
            // Another request may have renewed credentials while this request waited.
            wp_cache_delete('fcpf_settings','options');
            wp_cache_delete('alloptions','options');
            $s=FCPF_API::settings();
            $current=self::stored_token($s,'oauth_access_token');
            if($current!==''&&(int)($s['oauth_expires_at']??0)>time()+300&&(!$force||$current!==$token))return $current;
        $refresh=self::stored_token($s,'oauth_refresh_token');if($refresh==='')return new WP_Error('oauth','Printful refresh token is missing. Reconnect Printful.');
        $response=wp_remote_post(self::broker_url('refresh'),['timeout'=>30,'redirection'=>0,'headers'=>['Accept'=>'application/json'],'body'=>['refresh_token'=>$refresh,'edition'=>'free']]);
        if(is_wp_error($response))return new WP_Error('oauth','Unable to reach the Printfluently connection service. Please try again.');
        $status=(int)wp_remote_retrieve_response_code($response);$json=json_decode(wp_remote_retrieve_body($response),true);$tokens=is_array($json)?($json['tokens']??null):null;
        if($status>=200&&$status<300&&is_array($tokens)&&!empty($tokens['access_token'])){
            try { return self::store_tokens($tokens); }
            catch (Throwable $error) { return new WP_Error('oauth_storage','Unable to securely save refreshed authorization. Reconnect Printful if the problem persists.'); }
        }
        $message=is_array($json)?sanitize_text_field((string)($json['message']??'')):'';
        return new WP_Error('oauth',$message!==''?$message:'Printful authorization has expired. Reconnect Printful.');
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the connection-scoped renewal lock.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }
    public static function access_token() { $s=FCPF_API::settings();$token=self::stored_token($s,'oauth_access_token');if($token==='')return new WP_Error('not_connected','Printful is not connected.');return ((int)($s['oauth_expires_at']??0)<=time()+300)?self::refresh_access_token():$token; }
    public static function has_pending():bool { $p=get_transient(self::PENDING);return is_array($p)&&!empty($p['proof']); }
    public static function cancel_pending():void { if(current_user_can("manage_options"))delete_transient(self::PENDING); }
    public static function disconnect():void {
        $s=FCPF_API::settings();
        $s['oauth_access_token']='';$s['oauth_refresh_token']='';$s['oauth_registry_key']='';$s['oauth_expires_at']=0;FCPF_API::save_settings($s);
        delete_transient('fcpf_admin_catalog_snapshot_v1');delete_transient('fcpf_admin_catalog_fallback_v1');delete_option('fcpf_catalog_last_snapshot');delete_transient('fcpf_catalog_rate_until');delete_option('fcpf_catalog_import_job');
        delete_option('fcpf_webhook_registered_at');delete_option('fcpf_webhook_last_received_at');delete_option('fcpf_webhook_last_error');
        delete_option('fcpf_printful_store_currency');delete_transient(self::PENDING);delete_transient('fcpf_broker_access');
    }
    private function back(string $notice,string $type='info'):void { wp_safe_redirect(add_query_arg(['page'=>'fcpf-connection','fcpf_notice'=>rawurlencode($notice),'fcpf_notice_type'=>$type],admin_url('admin.php')));exit; }
}

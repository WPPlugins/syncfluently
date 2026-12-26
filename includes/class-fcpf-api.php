<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_API {
    private const BASE = 'https://api.printful.com/';
    public static function defaults(): array {
        return [
            'oauth_access_token'=>'','oauth_refresh_token'=>'','oauth_registry_key'=>'','oauth_expires_at'=>0,'store_domain'=>'',
            'shipping_mode'=>'live','shipping_disabled'=>0,'standard_shipping_enabled'=>1,'express_shipping_enabled'=>0,'ddp_shipping_enabled'=>0,'free_shipping_enabled'=>0,'shipping_label'=>'Shipping',
            'shipping_method'=>'STANDARD'
        ];
    }
    public static function settings(): array {
        $defaults=self::defaults();
        $raw=array_intersect_key((array)get_option('fcpf_settings', []),$defaults);
        $settings=array_replace($defaults,$raw);
        $services=self::shipping_service_keys();
        $enabled=false;
        foreach($services as $key){
            $settings[$key]=empty($settings[$key])?0:1;
            $enabled=$enabled||$settings[$key]===1;
        }
        // Legacy and separately distributed editions share these storage fields.
        // All services off is an explicit choice to let FluentCart manage checkout shipping.
        $disabled=($settings['shipping_mode']==='disabled')||!empty($settings['shipping_disabled'])||!$enabled;
        $settings['shipping_mode']=$disabled?'disabled':'live';
        $settings['shipping_disabled']=$disabled?1:0;
        $settings['shipping_label']='Free Shipping';
        if($disabled)foreach($services as $key)$settings[$key]=0;
        return $settings;
    }
    /** The free connector provides all four supported customer shipping switches. */
    public static function shipping_service_keys(): array {
        return ['standard_shipping_enabled','express_shipping_enabled','ddp_shipping_enabled','free_shipping_enabled'];
    }
    /** Preserve unrelated settings; no checkout rate restrictions when all four switches are off. */
    public static function shipping_settings_from_input(array $input,array $stored): array {
        $enabled=false;
        foreach(self::shipping_service_keys() as $key){
            $stored[$key]=isset($input[$key])&&in_array($input[$key],[1,'1',true],true)?1:0;
            $enabled=$enabled||$stored[$key]===1;
        }
        $stored['shipping_mode']=$enabled?'live':'disabled';
        $stored['shipping_disabled']=$enabled?0:1;
        return $stored;
    }
    public static function save_settings(array $settings): void { $raw=(array)get_option('fcpf_settings', []); $allowed=['oauth_access_token','oauth_refresh_token','oauth_registry_key','oauth_expires_at','store_domain']; foreach($allowed as $key){if(array_key_exists($key,$settings))$raw[$key]=$settings[$key];} update_option('fcpf_settings',$raw,false); }


    public static function fluentcart_currency(): string {
        $currency=class_exists('FluentCart\App\Helpers\Helper')?strtoupper(trim((string)\FluentCart\App\Helpers\Helper::shopConfig('currency'))):'';
        return preg_match('/^[A-Z]{3}$/',$currency)?$currency:'USD';
    }
    public static function printful_store_currency(bool $force=false): string {
        if (!FCPF_OAuth::is_connected()) return '';
        $cached=(array)get_option('fcpf_printful_store_currency',[]);
        if (!$force && !empty($cached['currency']) && !empty($cached['checked_at']) && (int)$cached['checked_at']>time()-12*HOUR_IN_SECONDS) {
            $currency=strtoupper((string)$cached['currency']);
            if (preg_match('/^[A-Z]{3}$/',$currency)) return $currency;
        }
        $variantId=0;
        if (class_exists('FCPF_Products')) {
            foreach ((array)FCPF_Products::maps() as $map) {
                $candidate=(int)($map['catalog_variant_id']??0);
                if ($candidate>0) { $variantId=$candidate; break; }
            }
        }
        if (!$variantId) {
            $list=self::get('store/products',['limit'=>1,'offset'=>0],['log_context'=>['subsystem'=>'connection','diagnostic'=>'currency_detection']]);
            if (!is_wp_error($list)) {
                $products=array_values(array_filter((array)($list['result']??[]),'is_array'));
                $productId=(int)($products[0]['id']??0);
                if ($productId>0) {
                    $detail=self::get('store/products/'.$productId,[],['log_context'=>['subsystem'=>'connection','diagnostic'=>'currency_detection']]);
                    if (!is_wp_error($detail)) {
                        $variants=array_values(array_filter((array)($detail['result']['sync_variants']??[]),'is_array'));
                        $variantId=(int)($variants[0]['variant_id']??($variants[0]['product']['variant_id']??0));
                    }
                }
            }
        }
        if (!$variantId) return '';
        $destinations=[
            ['country_code'=>'US','state_code'=>'CA','zip'=>'90001'],
            ['country_code'=>'CA','state_code'=>'NS','zip'=>'B3H 1Y2'],
            ['country_code'=>'GB','zip'=>'SW1A 1AA'],
        ];
        foreach ($destinations as $recipient) {
            $rates=self::post('shipping/rates',['recipient'=>$recipient,'items'=>[['variant_id'=>$variantId,'quantity'=>1]],'locale'=>'en_US'],[],['log_context'=>['subsystem'=>'connection','diagnostic'=>'currency_detection']]);
            if (is_wp_error($rates)) continue;
            foreach ((array)($rates['result']??[]) as $rate) {
                if (!is_array($rate)) continue;
                $currency=strtoupper(trim((string)($rate['currency']??'')));
                if (preg_match('/^[A-Z]{3}$/',$currency)) {
                    update_option('fcpf_printful_store_currency',['currency'=>$currency,'checked_at'=>time(),'variant_id'=>$variantId],false);
                    return $currency;
                }
            }
        }
        return '';
    }
    public static function currency_compatibility(bool $force=false): array {
        $fluent=self::fluentcart_currency();
        $printful=self::printful_store_currency($force);
        return ['fluentcart'=>$fluent,'printful'=>$printful,'known'=>$printful!=='','match'=>$printful!==''&&hash_equals($fluent,$printful)];
    }
    public static function catalog_wait(): int {
        return max(0, (int)get_transient('fcpf_catalog_rate_until') - time());
    }
    public static function request(string $method, string $path, array $body=[], array $query=[], array $options=[]) {
        $catalog = strtoupper($method)==='GET' && (strpos(ltrim($path,'/'),'store/products')===0 || strpos(ltrim($path,'/'),'products')===0 || strpos(ltrim($path,'/'),'categories')===0 || strpos(ltrim($path,'/'),'sync/products')===0);
        if ($catalog && self::catalog_wait()) return new WP_Error('fcpf_printful_429',__('Printful catalog requests are temporarily paused.','syncfluently'),['status'=>429,'retry_after'=>self::catalog_wait()]);
        $token=FCPF_OAuth::access_token(); if (is_wp_error($token)) return $token;
        $url=self::BASE.ltrim($path,'/'); if ($query) $url=add_query_arg($query,$url);
        $args=['method'=>strtoupper($method),'headers'=>['Authorization'=>'Bearer '.trim((string)$token),'Content-Type'=>'application/json','Accept'=>'application/json','User-Agent'=>'Printful-for-FluentCart/'.FCPF_VERSION],'timeout'=>30,'redirection'=>0];
        if ($body && in_array(strtoupper($method),['POST','PUT','PATCH'],true)) $args['body']=wp_json_encode($body);
        $logContext=is_array($options['log_context']??null)?$options['log_context']:[];
        $response=wp_remote_request($url,$args); if (is_wp_error($response)) { $transportCode=$response->get_error_code();$response->add_data(['status'=>0,'path'=>$path,'response'=>null,'transport_code'=>$transportCode]);update_option('fcpf_last_api_error',['time'=>time(),'status'=>0,'type'=>'connection','message'=>$response->get_error_message(),'path'=>$path],false);  FCPF_Logger::write('error','Printful transport error',array_merge(['subsystem'=>'connection'], $logContext, ['wp_error_code'=>$transportCode,'status'=>0,'path'=>$path,'printful_message'=>$response->get_error_message()])); return $response; }
        $code=(int)wp_remote_retrieve_response_code($response); $json=json_decode(wp_remote_retrieve_body($response),true);
        if ($code===429) {
            $header=wp_remote_retrieve_header($response,'retry-after');
            $wait=is_numeric($header)?(int)ceil((float)$header):($header && strtotime((string)$header)!==false?max(1,strtotime((string)$header)-time()):60);
            $wait=max(1,$wait)+2;
            set_transient('fcpf_catalog_rate_until',time()+$wait,$wait);
            FCPF_Logger::write('error','Printful rate limit reached',['subsystem'=>'connection','path'=>$path,'retry_after'=>$wait]);
            return new WP_Error('fcpf_printful_429',__('Printful request limit reached. Please wait before retrying.','syncfluently'),['status'=>429,'retry_after'=>$wait]);
        }
        if ($catalog && $code>=200 && $code<300) {
            $remaining=wp_remote_retrieve_header($response,'x-ratelimit-remaining');
            if (is_numeric($remaining) && (int)$remaining===0) {
                $reset=wp_remote_retrieve_header($response,'x-ratelimit-reset');
                $seconds=is_numeric($reset)?(int)ceil((float)$reset):60;
                if($seconds>1000000000)$seconds=max(1,$seconds-time());
                $wait=max(1,$seconds)+2;
                set_transient('fcpf_catalog_rate_until',time()+$wait,$wait);
            }
        }
        if ($code===401 && empty($options['retried'])) { $refresh=FCPF_OAuth::refresh_access_token(true); if (!is_wp_error($refresh)) { $options['retried']=1; return self::request($method,$path,$body,$query,$options); } }
        // Some read-only catalog resources legitimately return 404 when a feature is
        // not available for that product (for example, a product without a size guide).
        // Callers may opt into treating that specific response as an empty result so an
        // expected absence does not pollute the connector's API-error health state.
        if ($code===404 && !empty($options['optional_not_found'])) {
            update_option('fcpf_last_api_success_at',time(),false);
            return ['code'=>404,'result'=>[]];
        }
        if ($code<200 || $code>=300) {
            $detail=is_array($json)?($json['error']['message']??$json['error']['reason']??$json['result']??''):'';
            $message=is_scalar($detail)&&$detail!==''?sanitize_text_field((string)$detail):'Printful API HTTP '.$code;
                        // Currency-detection probes deliberately try several destinations. A product restricted
            // to one region can return HTTP 400 for another; this is an expected probe miss,
            // not a checkout failure or a site-wide connection error.
            if ($code===400 && ($logContext['diagnostic']??'')==='currency_detection'
                && stripos($message,'ships to')!==false
                && stripos($message,'outside of this region')!==false) {
                return new WP_Error('fcpf_currency_probe_region_unavailable',$message,['status'=>$code,'path'=>$path]);
            }
// A region-restricted item is an expected shipping quote outcome, not an API outage.
            // Keep the WP_Error so checkout can refuse the destination, but do not
            // create connection-error logs, support alerts, or overwrite API health.
            if ($code===400 && trim($path,'/')==='shipping/rates'
                && stripos($message,'ships to')!==false
                && stripos($message,'outside of this region')!==false) {
                return new WP_Error('fcpf_shipping_region_unavailable',$message,['status'=>$code,'path'=>$path]);
            }
            $errorCode='fcpf_printful_'.$code;$errorData=['status'=>$code,'path'=>$path,'response'=>$json];update_option('fcpf_last_api_error',['time'=>time(),'status'=>$code,'type'=>$code===401?'connection':'request','message'=>$message,'path'=>$path],false); FCPF_Logger::write('error',$code===401?'Printful authorization failed':'Printful API communication failed',array_merge(['subsystem'=>'connection'], $logContext, ['wp_error_code'=>$errorCode,'status'=>$code,'path'=>$path,'printful_message'=>$message,'response'=>$json])); return new WP_Error($errorCode,$message,$errorData);
        }
        if (!is_array($json)) { update_option('fcpf_last_api_error',['time'=>time(),'status'=>$code,'type'=>'compatibility','message'=>'Unexpected Printful API response','path'=>$path],false); FCPF_Logger::write('error','Unexpected Printful API response',array_merge(['subsystem'=>'connection'], $logContext, ['path'=>$path,'status'=>$code])); return new WP_Error('invalid_response','Unexpected Printful API response',['status'=>$code,'path'=>$path]); }
        update_option('fcpf_last_api_success_at',time(),false);
        return $json;
    }
    public static function get(string $path,array $query=[],array $options=[]) { return self::request('GET',$path,[],$query,$options); }
    public static function post(string $path,array $body=[],array $query=[],array $options=[]) { return self::request('POST',$path,$body,$query,$options); }
}

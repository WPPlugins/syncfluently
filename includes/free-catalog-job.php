<?php
if(!defined('ABSPATH'))exit;
final class FCPF_Free_Catalog_Job {
    private function acquire_catalog_lock():bool {
        global $wpdb;
        $name='fcpf_catalog_'.substr(hash('sha256',DB_NAME.':'.$wpdb->prefix),0,40);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic connection-scoped advisory lock; caching would defeat mutual exclusion.
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$name))!==1)return false;
        // WordPress AJAX JSON responses terminate execution; release on shutdown too.
        register_shutdown_function(static function() use ($name){
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the connection-scoped advisory lock.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));
        });
        return true;
    }
    public function catalog_import_start():void{
        if(!current_user_can('manage_options'))wp_send_json_error(['message'=>'Not authorized.'],403);
        check_ajax_referer('fcpf_catalog_import','nonce');
        if(!FCPF_OAuth::is_connected())wp_send_json_error(['message'=>'Connect Printful first.'],400);
        if(!$this->acquire_catalog_lock())wp_send_json_error(['message'=>__('A catalog request is already running. Please retry shortly.','syncfluently')],409);
        $existing=get_option('fcpf_catalog_import_job',[]);
        // Resume persisted unfinished work; the advisory lock is request-scoped.
        if(is_array($existing)&&($existing['state']??'')==='running'){
            wp_send_json_success($this->catalog_import_public_status($existing));
        }
        $products=FCPF_Products::list_printful_products(true);
        if(is_wp_error($products))wp_send_json_error(['message'=>$products->get_error_message(),'retry_after'=>FCPF_API::catalog_wait()],400);
        // Compare lightweight catalogue summaries before importing.
        $imported=FCPF_Products::imported_product_index();
        $fingerprints=(array)get_option('fcpf_catalog_sync_fingerprints',[]);
        $previousFailures=array_map('intval',(array)($existing['failed_ids']??[]));
        $ids=[];$unchanged=0;$new=0;$changed=0;
        foreach((array)$products as $product){
            if(!is_array($product))continue;
            $id=(int)($product['id']??0);
            if($id<=0)continue;
            if(!isset($imported[$id])){$ids[]=$id;$new++;continue;}
            // Known failures must always be retried.
            $signature=self::catalog_product_fingerprint($product);
            if(in_array($id,$previousFailures,true)||(!isset($fingerprints[$id])||$fingerprints[$id]!==$signature)){$ids[]=$id;$changed++;}
            else{$unchanged++;}
        }
        $ids=array_values(array_unique($ids));
        // A successful catalogue fetch makes intentionally hidden products eligible
        // again, consistent with the existing explicit full-catalogue command.
        if($products){update_option('fcpf_removed_product_ids',[],false);}
        $job=['state'=>$ids?'running':'complete','ids'=>$ids,'cursor'=>0,'total'=>count($ids),'done'=>0,'failed'=>0,'errors'=>[],'new'=>$new,'changed'=>$changed,'unchanged'=>$unchanged,'catalogue_total'=>count($products),'catalogue_fingerprints'=>[],'started'=>time(),'updated'=>time()];
        foreach((array)$products as $product){if(is_array($product)&&!empty($product['id']))$job['catalogue_fingerprints'][(int)$product['id']]=self::catalog_product_fingerprint($product);}
        if(!$ids){update_option('fcpf_catalog_sync_fingerprints',$job['catalogue_fingerprints'],false);unset($job['catalogue_fingerprints']);}
        update_option('fcpf_catalog_import_job',$job,false);
        wp_send_json_success($this->catalog_import_public_status($job));
    }
    private static function catalog_product_fingerprint(array $product):string{
        $fields=['id','name','thumbnail_url','external_id','variants','synced','is_ignored','updated','updated_at','modified','modified_at'];
        $stable=[];
        foreach($fields as $key){if(array_key_exists($key,$product))$stable[$key]=$product[$key];}
        return hash('sha256',wp_json_encode($stable));
    }
    private function catalog_import_public_status(array $job):array{
        return ['state'=>(string)($job['state']??'none'),'total'=>(int)($job['total']??0),'processed'=>(int)($job['cursor']??0),'done'=>(int)($job['done']??0),'failed'=>(int)($job['failed']??0),'unchanged'=>(int)($job['unchanged']??0),'new'=>(int)($job['new']??0),'changed'=>(int)($job['changed']??0),'catalogue_total'=>(int)($job['catalogue_total']??0),'retry_after'=>FCPF_API::catalog_wait(),'errors'=>array_slice((array)($job['errors']??[]),-5)];
    }
    public function catalog_import_step():void{
        if(!current_user_can('manage_options'))wp_send_json_error(['message'=>'Not authorized.'],403);
        check_ajax_referer('fcpf_catalog_import','nonce');
        if(!$this->acquire_catalog_lock())wp_send_json_error(['message'=>__('A catalog request is already running. Please retry shortly.','syncfluently')],409);
        $job=get_option('fcpf_catalog_import_job',[]);
        if(!is_array($job)||empty($job['state']))wp_send_json_error(['message'=>'No import job started.'],400);
        if(($job['state']??'')!=='running')wp_send_json_success($this->catalog_import_public_status($job));
        if(!FCPF_OAuth::is_connected())wp_send_json_error(['message'=>'Connect Printful first.'],400);
        if(FCPF_API::catalog_wait()){ $job['updated']=time();update_option('fcpf_catalog_import_job',$job,false);wp_send_json_success($this->catalog_import_public_status($job)); }
        // The advisory lock is held from before the job read until request shutdown.
        {
            $ids=(array)($job['ids']??[]);
            $limit=min(count($ids),(int)$job['cursor']+1);
            while((int)$job['cursor']<$limit){
                $id=(int)$ids[(int)$job['cursor']];
                $r=FCPF_Products::import_product($id);
                if(!is_wp_error($r) && !FCPF_Products::find_fc_product_by_printful($id)){$r=new WP_Error('fcpf_import_unverified','Import returned success but the FluentCart product mapping could not be verified. Review Technical Logs before retrying.');}
                if(is_wp_error($r) && ($r->get_error_code()==='fcpf_printful_429'||FCPF_API::catalog_wait())){ $job['updated']=time();update_option('fcpf_catalog_import_job',$job,false);wp_send_json_success($this->catalog_import_public_status($job)); }
                if(is_wp_error($r) && in_array($r->get_error_code(),['http_request_failed','http_request_timeout'],true)){
                    $job['updated']=time();update_option('fcpf_catalog_import_job',$job,false);
                    wp_send_json_error(['message'=>__('Connection interrupted. Saved progress is retained; click Import / Sync to resume.','syncfluently')],503);
                }
                if(is_wp_error($r)){
                    $job['failed']++;
                    $job['failed_ids'][]=$id;
                    $job['errors'][]='#'.$id.': '.$r->get_error_message();
                    $job['errors']=array_slice($job['errors'],-20);
                    FCPF_Logger::write('error','Catalogue import/sync failed',['subsystem'=>'products','printful_product_id'=>$id,'result'=>$r->get_error_message()]);
                }else{
                    $job['done']++;
                    $saved=(array)get_option('fcpf_catalog_sync_fingerprints',[]);
                    if(isset($job['catalogue_fingerprints'][$id])){$saved[$id]=$job['catalogue_fingerprints'][$id];update_option('fcpf_catalog_sync_fingerprints',$saved,false);}
                    
                }
                $job['cursor']++;
                $job['updated']=time();
                update_option('fcpf_catalog_import_job',$job,false);
            }
            if((int)$job['cursor']>=count($ids)){
                $job['state']='complete';unset($job['ids']);
                // Only successful imports receive a new fingerprint; failed products
                // retain their old fingerprint so the next run can retry them.
                $saved=(array)get_option('fcpf_catalog_sync_fingerprints',[]);
                foreach((array)($job['catalogue_fingerprints']??[]) as $pfId=>$fingerprint){
                    if(!in_array((int)$pfId,(array)($job['failed_ids']??[]),true))$saved[(int)$pfId]=$fingerprint;
                }
                update_option('fcpf_catalog_sync_fingerprints',$saved,false);
                unset($job['catalogue_fingerprints']);
                update_option('fcpf_catalog_import_job',$job,false);
                // Catalog summary remains usable during a supplier cooldown.
            }
        }
        wp_send_json_success($this->catalog_import_public_status($job));
    }
}
$fcpf_free_catalog_job=new FCPF_Free_Catalog_Job();
add_action('wp_ajax_fcpf_catalog_import_start',[$fcpf_free_catalog_job,'catalog_import_start']);
add_action('wp_ajax_fcpf_catalog_import_step',[$fcpf_free_catalog_job,'catalog_import_step']);

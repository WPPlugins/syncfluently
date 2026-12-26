<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_Orders {
    private static ?self $instance=null; private const META_ID='fcpf_printful_order_id'; private const META_STATUS='fcpf_printful_status'; private const META_ERROR='fcpf_printful_error';
    public static function instance():self { return self::$instance ??= new self(); }
    private function __construct(){ add_action('fluent_cart/order_paid_done',[$this,'paid'],20,1);add_action('fcpf_rc9_submit_order',[$this,'scheduled'],10,1); }
    /** Include connector-owned physical products even if their mapping is missing. */
    private static function has_mapped_products($order):bool {
        return is_object($order) && !empty(self::resolve_fulfillment_items($order));
    }
    public function paid($event):void {
        $order=is_array($event)?($event['order']??null):null;if(!$order||(string)$order->payment_status!=='paid')return;
        // Test payments never authorize a supplier production shipment.
        if(self::payment_error($order)) return;
        if(!self::has_mapped_products($order)) return;
        if(self::requires_manual_fulfillment($order)){FCPF_Order_Store::sync($order);return;}
        if(in_array((string)$order->getMeta('fcpf_transmission_state',''),['cancelled','manual_fulfillment'],true)) return;
        if(in_array((string)$order->getMeta('fcpf_transmission_state',''),['scheduled','awaiting_approval'],true)) return;
        $r=$this->submit((int)$order->id);
        FCPF_Audit::record(['order_id'=>(int)$order->id,'invoice_no'=>(string)($order->invoice_no??''),'action'=>'automatic_submission','result'=>is_wp_error($r)?'failure':'success','message'=>is_wp_error($r)?'Error code: '.sanitize_key($r->get_error_code()):'Processed paid order.']);
        if(is_wp_error($r))FCPF_Logger::write('error','Printful order submission failed',['subsystem'=>'orders','order_id'=>(int)$order->id,'error'=>$r->get_error_message()]);
    }
    // Events carried over from older installations remain held until a merchant acts.
    public function scheduled($id):void {
        $this->with_lock((int)$id, function() use ($id) {
            $order=\FluentCart\App\Models\Order::find((int)$id);
            if($order && (string)$order->getMeta('fcpf_transmission_state','')==='scheduled') {
                $order->updateMeta('fcpf_transmission_state','awaiting_approval');
                FCPF_Order_Store::sync($order);
            }
        });
    }
    public static function payment_error($order) {
        if ((string)($order->payment_status??'')!=='paid') return new WP_Error('unpaid','Only paid orders can be submitted.');
        if ((string)($order->mode??'')==='test') return new WP_Error('test_order','Test orders cannot be submitted for production.');
        if (in_array(strtolower((string)($order->status??'')), ['canceled','cancelled','refunded','failed','completed','on-hold'],true))
            return new WP_Error('order_closed','Review the FluentCart order status before submitting.');
        return null;
    }
    /** Detect existing personalized order references; never read, edit or produce artwork here. */
    public static function requires_manual_fulfillment($order):bool {
        if (FCPF_Checkout_Safety::legacy_design((array)($order->config??[]))
            || $order->getMeta('fcpf_manual_personalization_hold',false)
            || $order->getMeta('fcpf_studio_109_draft',[])
            || $order->getMeta('fcpf_studio_109_committed',[])) return true;
        foreach (self::collection_items($order->order_items??null) as $item) {
            if (FCPF_Checkout_Safety::legacy_design((array)($item->other_info??[]))) return true;
        }
        return false;
    }
    public function submit(int $id){ return $this->with_lock($id, fn()=> $this->submit_unlocked($id,false)); }
    /** Explicit merchant recovery of existing paid, ordinary orders; no scheduled hold creation. */
    public function recover(int $id) {
        if (!current_user_can('manage_options')) return new WP_Error('forbidden','Permission denied.');
        return $this->with_lock($id, fn()=> $this->submit_unlocked($id,true));
    }
    /** Transfer responsibility to the merchant without sending, cancelling or refunding at the supplier. */
    public function manual_fulfillment(int $id) {
        if (!current_user_can('manage_options')) return new WP_Error('forbidden','Permission denied.');
        return $this->with_lock($id,function() use ($id) {
            $order=\FluentCart\App\Models\Order::query()->with(['order_items'])->find($id);
            if (!$order || !self::has_mapped_products($order) || (int)$order->getMeta(self::META_ID,0)>0)
                return new WP_Error('manual_invalid','Only unsubmitted connector orders can be marked for manual fulfillment.');
            $state=(string)$order->getMeta('fcpf_transmission_state','');
            if (!in_array($state,['scheduled','awaiting_approval','error','not_submitted',''],true) && !self::requires_manual_fulfillment($order))
                return new WP_Error('manual_invalid','This order cannot be marked for manual fulfillment.');
            $order->updateMeta('fcpf_transmission_state','manual_fulfillment');
            $check=\FluentCart\App\Models\Order::find($id);
            if (!$check || (string)$check->getMeta('fcpf_transmission_state','')!=='manual_fulfillment')
                return new WP_Error('manual_save_failed','Unable to record manual fulfillment.');
            FCPF_Scheduler::cancel_order($id);
            $check->deleteMeta('fcpf_scheduled_for');
            FCPF_Order_Store::sync($check);
            return 'Manual fulfillment recorded. Review the original order and any existing supplier drafts separately. No supplier order or refund was created.';
        });
    }
    private function submit_unlocked(int $id,bool $confirmed_recovery=false){
        if(!class_exists('FluentCart\\App\\Models\\Order'))return new WP_Error('fc','FluentCart order model unavailable.');
        $order=\FluentCart\App\Models\Order::query()->with(['order_items','customer','shipping_address','billing_address'])->find($id);
        if(!$order)return new WP_Error('missing','FluentCart order not found.');
        if($error=self::payment_error($order))return $error;
        if(!self::has_mapped_products($order))return new WP_Error('no_physical_items','No connector fulfillment products were found.');
        $state=(string)$order->getMeta('fcpf_transmission_state','');
        $existing=(int)$order->getMeta(self::META_ID,0);
        if($existing)return ['printful_order_id'=>$existing,'existing'=>true];
        if(in_array($state,['cancelled','manual_fulfillment'],true))return new WP_Error('manual_or_cancelled','This order was removed from automatic fulfillment.');
        if(self::requires_manual_fulfillment($order))return new WP_Error('artwork_review','This order contains existing customization instructions. Review and manage it manually; ordinary product submission is not safe.');
        if(in_array($state,['scheduled','awaiting_approval'],true) && !$confirmed_recovery)return new WP_Error('held','This order must be reviewed before fulfillment.');
        if($confirmed_recovery && !in_array($state,['scheduled','awaiting_approval','not_submitted','error','sending',''],true))
            return new WP_Error('invalid_recovery','This order is not eligible for submission recovery.');
        // Shared canonical resolver validates connector-owned products and ignores
        // independent merchant products. Never send unrelated items to the supplier.
        $external='fc_'.$id;
        $remote=FCPF_API::get('orders/@'.rawurlencode($external),[],['optional_not_found'=>true,'log_context'=>['order_id'=>$id,'external_id'=>$external]]);
        if(is_wp_error($remote))return $this->fail($order,$remote);
        if(!empty($remote['result']['id'])) {
            $pf=(array)$remote['result'];
            if((string)($pf['external_id']??'')!==$external)return $this->fail($order,new WP_Error('remote_reference','Supplier order identity could not be verified.'));
            if(!$this->store($order,$pf))return new WP_Error('remote_save','Supplier order exists but local recording failed. Retry reconciliation; do not create a separate order.');return ['printful_order_id'=>(int)$pf['id'],'recovered'=>true];
        }
        if((int)($remote['code']??0)!==404)return $this->fail($order,new WP_Error('remote_unknown','Supplier lookup was inconclusive. No new order was created.'));
        $items=$this->items($order);if(is_wp_error($items))return $this->fail($order,$items);if(!$items)return ['skipped'=>true];$recipient=$this->recipient($order);if(is_wp_error($recipient))return $this->fail($order,$recipient);
        $selection=FCPF_Shipping::selection_for_order($order);
        // FluentCart persists the selected carrier/rate in order config independently
        // of our draft-order metadata. Never let a missing capture silently become STANDARD.
        $fcConfig=(array)($order->config??[]);
        $fcCarrier=strtolower((string)($fcConfig['shipping_carrier']??''));
        $fcRate=(string)($fcConfig['shipping_method_id']??'');
        $bridgeOrigin=($fcCarrier==='printfluently' || strpos($fcRate,'printfluently:')===0
            || (string)$order->getMeta('fcpf_bridge_shipping_origin','')==='bridge_v3');
        if ($bridgeOrigin && (($selection['source']??'')!=='bridge_v3'
            || empty($selection['rate_id']) || empty($selection['combined_rate_id'])
            || $fcRate!=='' && $fcRate!==(string)$selection['combined_rate_id'])) {
            return $this->fail($order,new WP_Error('bridge_shipping_missing','The purchased Printful shipping service was not captured or does not match the order. Fulfillment blocked.'));
        }
        if ((string)$order->getMeta('fcpf_bridge_shipping_capture_error','') !== '') {
            return $this->fail($order, new WP_Error('bridge_shipping_capture', 'The selected Printful shipping service was not captured. Review the order before fulfillment.'));
        }
        $ship=(string)($selection['rate_id']??'');
        if (($selection['source']??'') === 'bridge_v3') {
            // Never substitute STANDARD for a paid bridge selection. Check that the
            // exact purchased service is still available for this order's parcel.
            if ($ship === '' || empty($selection['combined_rate_id'])) {
                return $this->fail($order, new WP_Error('bridge_shipping_missing', 'The paid Printful shipping service is missing.'));
            }
            $original=(array)($selection['destination']??[]);
            if (!$original || self::bridge_address_key($original['country']??'') !== self::bridge_address_key($recipient['country_code']??'')
                || self::bridge_address_key($original['state']??'') !== self::bridge_address_key($recipient['state_code']??'')
                || self::bridge_address_key($original['postcode']??'', true) !== self::bridge_address_key($recipient['zip']??'', true)
                || self::bridge_address_key($original['city']??'') !== self::bridge_address_key($recipient['city']??'')
                || self::bridge_address_key($original['address1']??'') !== self::bridge_address_key($recipient['address1']??'')
                || self::bridge_address_key($original['address2']??'') !== self::bridge_address_key($recipient['address2']??'') ) {
                return $this->fail($order,new WP_Error('bridge_shipping_destination_changed','Shipping destination changed after checkout. Review the purchased service before fulfillment.'));
            }
            $eligible=$this->fulfillment_services($recipient,$items,$id);
            if (is_wp_error($eligible)) return $this->fail($order,$eligible);
            if ($ship==='FCPF_FREE') $ship='STANDARD';
            if (!in_array($ship,$eligible,true)) {
                return $this->fail($order,new WP_Error('bridge_shipping_ineligible','The purchased Printful shipping service is no longer available for this destination. Review before submitting.'));
            }
        } elseif ($ship===''||strpos($ship,'FCPF_')===0) {
            $ship=$this->fulfillment_service($recipient,$items,$id);
            if(is_wp_error($ship))return $this->fail($order,$ship);
        }
        // Re-read payment and lifecycle state immediately before the external write.
        $latest=\FluentCart\App\Models\Order::query()->with(['order_items'])->find($id);
        if(!$latest)return new WP_Error('missing','Order disappeared during verification.');
        if($error=self::payment_error($latest))return $error;
        if((string)$latest->getMeta('fcpf_transmission_state','')!==$state || self::requires_manual_fulfillment($latest))
            return new WP_Error('state_changed','The order changed during review. No submission was made.');
        if((int)$latest->getMeta(self::META_ID,0)>0)return ['printful_order_id'=>(int)$latest->getMeta(self::META_ID,0),'existing'=>true];
        FCPF_Scheduler::cancel_order($id);
        $payload=['external_id'=>$external,'shipping'=>$ship,'recipient'=>$recipient,'items'=>$items];$order->updateMeta('fcpf_transmission_state','sending');$check=\FluentCart\App\Models\Order::find($id);if(!$check||(string)$check->getMeta('fcpf_transmission_state','')!=='sending')return new WP_Error('state_save','Unable to record submission state. No order was sent.');$created=FCPF_API::post('orders',$payload,['confirm'=>1,'update_existing'=>0],['log_context'=>['order_id'=>$id,'external_id'=>$external]]);if(is_wp_error($created))return $this->fail($order,$created);$pf=(array)($created['result']??[]);if(empty($pf['id']))return $this->fail($order,new WP_Error('pfid','Printful returned no order ID.'));if(isset($pf['external_id']) && (string)$pf['external_id']!==$external)return $this->fail($order,new WP_Error('remote_reference','Supplier order identity could not be verified.'));if(!$this->store($order,$pf))return new WP_Error('remote_save','Supplier order may have been created but local recording failed. Retry reconciliation; do not create a separate order.');return ['printful_order_id'=>(int)$pf['id']];
    }
    /**
     * Normalize a FluentCart/Laravel Collection or iterable without casting
     * the Collection object's internal properties to an array.
     * Preserves the contained OrderItem model objects.
     */
    public static function collection_items($value):array{
        if(is_array($value))return array_values($value);
        if(is_object($value)&&is_callable([$value,'all'])){
            try{$items=$value->all();}catch(\Throwable $e){$items=[];}
            return is_array($items)?array_values($items):[];
        }
        if($value instanceof \Traversable){
            try{return array_values(iterator_to_array($value,false));}catch(\Throwable $e){return [];}
        }
        return [];
    }

    /** Imported-product provenance survives a missing variant mapping. */
    private static function is_connector_product(int $productId):bool {
        return $productId>0 && (int)get_post_meta($productId,'_fcpf_printful_product_id',true)>0;
    }

    /**
     * Canonical FluentCart purchase -> Printfluently mapping resolver.
     * Used by both View Order and Printful payload construction.
     */
    public static function resolve_fulfillment_items($order):array{
        $raw=[];
        if(is_object($order)&&is_callable([$order,'getProductItems'])){
            try{$raw=self::collection_items($order->getProductItems());}catch(\Throwable $e){$raw=[];}
        }
        if(!$raw)$raw=self::collection_items($order->order_items??null);
        $productItems=[];
        foreach($raw as $item){
            $postId=(int)($item->post_id??$item->product_id??0);
            $vid=(int)($item->object_id??$item->variation_id??0);
            $type=strtolower(trim((string)($item->fulfillment_type??'')));
            // Compatibility fallback may expose raw order_items. Never promote
            // an explicitly non-physical item; only product-looking rows proceed.
            if(in_array($type,['digital','service','fee','signup_fee','signup-fee'],true))continue;
            if($postId<=0&&$vid<=0)continue;
            $productItems[]=$item;
        }

        $variationIds=[];$productIds=[];
        foreach($productItems as $item){
            $vid=(int)($item->object_id??$item->variation_id??0);
            $pid=(int)($item->post_id??$item->product_id??0);
            if($vid>0)$variationIds[]=$vid;if($pid>0)$productIds[]=$pid;
        }
        $variations=[];
        if($variationIds&&class_exists('FluentCart\\App\\Models\\ProductVariation')){
            $rows=\FluentCart\App\Models\ProductVariation::query()->whereIn('id',array_values(array_unique($variationIds)))->get();
            foreach($rows as $row)$variations[(int)$row->id]=$row;
        }
        foreach($variations as $variation){$pid=(int)($variation->post_id??0);if($pid>0)$productIds[]=$pid;}
        $details=[];
        if($productIds&&class_exists('FluentCart\\App\\Models\\ProductDetail')){
            $rows=\FluentCart\App\Models\ProductDetail::query()->whereIn('post_id',array_values(array_unique($productIds)))->get();
            foreach($rows as $row)$details[(int)$row->post_id]=$row;
        }

        $maps=FCPF_Mapping::all();$out=[];
        foreach($productItems as $item){
            $itemId=(int)($item->id??0);
            $vid=(int)($item->object_id??$item->variation_id??0);
            $variation=$vid>0?($variations[$vid]??null):null;
            $pid=(int)($item->post_id??$item->product_id??($variation->post_id??0));
            $detail=$pid>0?($details[$pid]??null):null;
            $snapshotType=strtolower(trim((string)($item->fulfillment_type??'')));
            $variationType=strtolower(trim((string)($variation->fulfillment_type??'')));
            $detailType=strtolower(trim((string)($detail->fulfillment_type??'')));
            $map=($vid>0&&isset($maps[$vid])&&is_array($maps[$vid]))?$maps[$vid]:null;
            // Native physical products are not connector fulfillment items.
            // A connector-imported product with a missing mapping is retained so
            // diagnostics and submission continue to fail safely rather than silently
            // skipping a broken supplier mapping.
            if (!is_array($map) && !self::is_connector_product($pid)) continue;

            $explicitNonPhysical=in_array($snapshotType,['digital','service','fee','signup_fee','signup-fee'],true);
            $physical=!$explicitNonPhysical&&(
                $snapshotType==='physical'||$variationType==='physical'||$detailType==='physical'||is_array($map)
            );
            if(!$physical)continue;

            $qty=(int)($item->quantity??0);
            $sync=(int)($map['sync_variant_id']??0);
            $catalog=(int)($map['catalog_variant_id']??0);
            $productTitle=trim((string)($item->post_title??''));
            if($productTitle===''&&$pid>0)$productTitle=trim((string)get_the_title($pid));
            $variantTitle=trim((string)($item->title??''));
            if($variantTitle===''&&$variation)$variantTitle=trim((string)($variation->variation_title??''));
            $sku=$variation?trim((string)($variation->sku??'')):trim((string)($item->sku??''));
            $thumb='';
            // Prefer FluentCart/variation-associated image fields when exposed.
            foreach([$item->image??null,$item->image_url??null,$variation->image??null,$variation->image_url??null] as $candidate){
                if(is_string($candidate)&&filter_var($candidate,FILTER_VALIDATE_URL)){$thumb=$candidate;break;}
                if(is_array($candidate)){foreach(['url','src','full_url'] as $key){if(!empty($candidate[$key])&&filter_var($candidate[$key],FILTER_VALIDATE_URL)){$thumb=(string)$candidate[$key];break 2;}}}
            }
            if($thumb===''&&$pid>0)$thumb=(string)(get_the_post_thumbnail_url($pid,'thumbnail')?:'');

            $out[]=[
                'order_item'=>$item,'order_item_id'=>$itemId,'product_id'=>$pid,'variation_id'=>$vid,
                'quantity'=>$qty,'unit_price'=>(int)($item->unit_price??0),
                'product_title'=>$productTitle,'variation_title'=>$variantTitle,'sku'=>$sku,'thumbnail'=>$thumb,
                'snapshot_fulfillment_type'=>$snapshotType,'variation_fulfillment_type'=>$variationType,
                'detail_fulfillment_type'=>$detailType,'map'=>$map,'sync_variant_id'=>$sync,
                'catalog_variant_id'=>$catalog,'ready'=>$vid>0&&$qty>0&&is_array($map)&&$sync>0,
            ];
        }
        return $out;
    }

    private function items($order){
        $resolved=self::resolve_fulfillment_items($order);
        if(!$resolved)return new WP_Error('no_physical_items','Cannot release order: no physical fulfillment products could be resolved.');
        $out=[];
        foreach($resolved as $r){
            $vid=(int)$r['variation_id'];$qty=(int)$r['quantity'];$sync=(int)$r['sync_variant_id'];
            $name=trim((string)$r['product_title']);if($name==='')$name='variation #'.$vid;
            if($vid<=0)return new WP_Error('variation','Cannot release order: product "'.$name.'" has no valid FluentCart variation ID.');
            if($qty<=0)return new WP_Error('quantity','Cannot release order: product "'.$name.'" has an invalid quantity.');
            if(!is_array($r['map']))return new WP_Error('unmapped','Cannot release order: product "'.$name.'" is not mapped to a Printful variant.');
            if($sync<=0)return new WP_Error('sync','Cannot release order: mapped product "'.$name.'" has no valid Printful sync variant ID.');
            if ((int)$r['catalog_variant_id']<=0 || ((int)$r['product_id']>0 && !empty($r['map']['fc_product_id']) && (int)$r['map']['fc_product_id']!==(int)$r['product_id']))
                return new WP_Error('mapping_identity','Cannot release order: mapped product identity is incomplete or does not match the purchased product.');
            $out[]=['external_id'=>'fcitem_'.(int)$r['order_item_id'],'sync_variant_id'=>$sync,'quantity'=>$qty,'retail_price'=>number_format(((int)$r['unit_price'])/100,2,'.','')];
        }
        return $out;
    }
    /** Comparison-only normalization; never rewrite the fulfillment address. */
    public static function bridge_address_key($value, bool $postal = false): string {
        $value = strtoupper(trim((string)$value));
        if ($postal) return preg_replace('/[^A-Z0-9]/', '', $value);
        $value = preg_replace('/[.,#]/', ' ', $value);
        return trim(preg_replace('/\s+/', ' ', $value));
    }
    private function recipient($order){$a=$order->shipping_address?:$order->billing_address;if(!$a)return new WP_Error('address','No address exists on the paid order.');return array_filter(['name'=>(string)($a->name?:($order->customer->full_name??'')),'company'=>(string)($a->company_name??''),'address1'=>(string)$a->address_1,'address2'=>(string)$a->address_2,'city'=>(string)$a->city,'state_code'=>(string)$a->state,'country_code'=>strtoupper((string)$a->country),'zip'=>(string)$a->postcode,'phone'=>(string)($a->phone??''),'email'=>(string)($a->email?:($order->customer->email??''))],static fn($v)=>$v!=='');}
    private function fulfillment_service(array $recipient,array $items,int $orderId=0){$services=$this->fulfillment_services($recipient,$items,$orderId);if(is_wp_error($services))return $services;foreach($services as $service)if(strtoupper($service)==='STANDARD')return $service;return new WP_Error('standard','Printful STANDARD is unavailable for this order.');}
    private function fulfillment_services(array $recipient,array $items,int $orderId=0){$rateItems=[];$maps=FCPF_Mapping::all();foreach($items as $i){$map=null;foreach($maps as $m)if((int)($m['sync_variant_id']??0)===(int)$i['sync_variant_id']){$map=$m;break;}if(!$map||empty($map['catalog_variant_id']))return new WP_Error('catalog','Could not resolve catalog variant for fulfillment shipping.');$rateItems[]=['variant_id'=>(int)$map['catalog_variant_id'],'quantity'=>(int)$i['quantity'],'value'=>(string)$i['retail_price']];}$currency=class_exists('FluentCart\App\Helpers\Helper')?strtoupper((string)\FluentCart\App\Helpers\Helper::shopConfig('currency')):'USD';$r=FCPF_API::post('shipping/rates',['recipient'=>$recipient,'items'=>$rateItems,'currency'=>$currency?:'USD','locale'=>'en_US'],['expedited'=>true,'is_billing_phone_number_mandatory'=>false],['log_context'=>$orderId?['order_id'=>$orderId,'external_id'=>'fc_'.$orderId]:[]]);if(is_wp_error($r))return $r;$rates=array_values(array_filter((array)($r['result']??[]),'is_array'));if(!$rates)return new WP_Error('rates','Printful returned no fulfillment shipping services.');return array_values(array_unique(array_filter(array_map(static fn($rate) => (string)($rate['id']??''), $rates))));}
    private function store($order,array $pf):bool{$order->updateMeta(self::META_ID,(int)$pf['id']);$order->updateMeta(self::META_STATUS,sanitize_text_field((string)($pf['status']??'pending')));$order->updateMeta('fcpf_transmission_state','sent');$order->deleteMeta('fcpf_scheduled_for');$order->updateMeta('fcpf_printful_last_sync',time());$order->updateMeta('fcpf_submitted_at',time());$order->updateMeta('fcpf_printful_monitor_started_at',time());$order->deleteMeta(self::META_ERROR);$check=\FluentCart\App\Models\Order::find((int)$order->id);if(!$check||(int)$check->getMeta(self::META_ID,0)!==(int)$pf['id'])return false;FCPF_Order_Store::sync($check);return true;}
    private function fail($order,WP_Error $e):WP_Error{$order->updateMeta(self::META_ERROR,$e->get_error_message());$order->updateMeta('fcpf_transmission_state','error');$order->updateMeta('fcpf_printful_last_failure',time());FCPF_Order_Store::sync($order);$data=$e->get_error_data();$ctx=['subsystem'=>'orders','order_id'=>(int)$order->id,'external_id'=>'fc_'.(int)$order->id,'wp_error_code'=>$e->get_error_code(),'error'=>$e->get_error_message()];if(is_array($data)){$ctx['status']=(int)($data['status']??0);$ctx['path']=sanitize_text_field((string)($data['path']??''));if(array_key_exists('response',$data))$ctx['response']=$data['response'];if(!empty($data['transport_code']))$ctx['transport_code']=sanitize_text_field((string)$data['transport_code']);}FCPF_Logger::write('error','Order-specific Printful submission operation failed',$ctx);return $e;}
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory locks are connection-scoped atomic operations; cached results cannot acquire or release a lock.
    private function with_lock(int $id, callable $callback){global $wpdb;$name='fcpf_order_'.get_current_blog_id().'_'.$id;$got=(int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$name));if($got!==1)return new WP_Error('busy','This fulfillment order is already being processed. Refresh and try again.');try{return $callback();}finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));}}
    public static function webhook_order_matches(array $pf):bool {
        $external=(string)($pf['external_id']??'');
        if(!preg_match('/^fc_([1-9][0-9]*)$/D',$external,$matches) || !class_exists('FluentCart\\App\\Models\\Order'))return false;
        $order=\FluentCart\App\Models\Order::find((int)$matches[1]);
        if(!$order)return false;
        $received=(int)($pf['id']??0);
        if($received<=0)return false;
        $existing=(int)$order->getMeta(self::META_ID,0);
        if($existing>0)return $existing===$received;
        // A webhook must not create an association to an unrelated native order.
        $state=(string)$order->getMeta('fcpf_transmission_state','');
        if(!in_array($state,['sending','sent','error'],true))return false;
        // Verify the missing association against the authenticated supplier API.
        // Never adopt an ID supplied only by an incoming webhook.
        $remote=FCPF_API::get('orders/@'.rawurlencode($external),[],['ignore'=>[404],'log_context'=>['order_id'=>(int)$matches[1]]]);
        if(is_wp_error($remote) || !is_array($remote))return false;
        $verified=(array)($remote['result']??[]);
        return (int)($verified['id']??0)===$received && (string)($verified['external_id']??'')===$external;
    }
    /** Persist a verified supplier webhook update and confirm the essential metadata was saved. */
    public static function update_remote(array $pf):bool {
        $external=(string)($pf['external_id']??'');
        if(!preg_match('/^fc_([1-9][0-9]*)$/D',$external,$m) || !class_exists('FluentCart\App\Models\Order'))return false;
        $o=\FluentCart\App\Models\Order::find((int)$m[1]);
        if(!$o)return false;
        $remoteId=(int)($pf['id']??0);
        if($remoteId<=0)return false;
        $known=(int)$o->getMeta(self::META_ID,0);if($known&&$known!==$remoteId)return false;
        $o->updateMeta(self::META_ID,$remoteId);
        $status=isset($pf['status'])?sanitize_text_field((string)$pf['status']):'';
        if($status!=='')$o->updateMeta(self::META_STATUS,$status);
        $o->updateMeta('fcpf_printful_last_sync',time());
        // Read from a new model instance to avoid accepting only an in-memory update.
        $check=\FluentCart\App\Models\Order::find((int)$m[1]);
        if(!$check || (int)$check->getMeta(self::META_ID,0)!==$remoteId)return false;
        if($status!=='' && (string)$check->getMeta(self::META_STATUS,'')!==$status)return false;
        FCPF_Order_Store::sync($check);
        return true;
    }
    public static function webhook_attention(string $type,array $data):void{
        $pf=(array)($data['order']??[]);$external=(string)($pf['external_id']??'');
        if(!preg_match('/^fc_(\d+)$/',$external,$m)||!class_exists('FluentCart\\App\\Models\\Order'))return;
        $o=\FluentCart\App\Models\Order::find((int)$m[1]);if(!$o)return;
        $reason=sanitize_text_field((string)($data['reason']??''));$now=time();
        if($type==='order_remove_hold'){$o->deleteMeta('fcpf_printful_attention_type');$o->deleteMeta('fcpf_printful_attention_reason');$o->deleteMeta('fcpf_printful_attention_at');$o->updateMeta('fcpf_printful_monitor_started_at',$now);}
        elseif(in_array($type,['order_put_hold','order_put_hold_approval','order_failed','order_canceled','package_returned'],true)){
            $o->updateMeta('fcpf_printful_attention_type',$type);$o->updateMeta('fcpf_printful_attention_reason',$reason);$o->updateMeta('fcpf_printful_attention_at',$now);
            if($type==='package_returned'){$shipment=(array)($data['shipment']??[]);$o->updateMeta('fcpf_printful_return',['reason'=>$reason,'received_at'=>$now,'shipment_id'=>(int)($shipment['id']??0),'carrier'=>sanitize_text_field((string)($shipment['carrier']??'')),'service'=>sanitize_text_field((string)($shipment['service']??'')),'tracking_number'=>sanitize_text_field((string)($shipment['tracking_number']??'')),'tracking_url'=>esc_url_raw((string)($shipment['tracking_url']??''))]);}
        }
        $o->updateMeta('fcpf_printful_last_sync',$now);FCPF_Order_Store::sync($o);
    }
    public static function tracking(int $id,array $shipment):void{if(!class_exists('FluentCart\\App\\Models\\Order'))return;$o=\FluentCart\App\Models\Order::find($id);if(!$o)return;$all=$o->getMeta('fcpf_tracking',[]);if(!is_array($all))$all=[];$entry=['shipment_id'=>(int)($shipment['id']??0),'carrier'=>sanitize_text_field((string)($shipment['carrier']??'')),'service'=>sanitize_text_field((string)($shipment['service']??'')),'tracking_number'=>sanitize_text_field((string)($shipment['tracking_number']??'')),'tracking_url'=>esc_url_raw((string)($shipment['tracking_url']??''))];$key=(string)($entry['shipment_id']?:md5($entry['tracking_number'].$entry['tracking_url']));$all[$key]=$entry;$o->updateMeta('fcpf_tracking',$all);$o->updateMeta('fcpf_package_shipped_at',time());$o->deleteMeta('fcpf_printful_attention_type');$o->deleteMeta('fcpf_printful_attention_reason');$o->deleteMeta('fcpf_printful_attention_at');$o->updateMeta('fcpf_printful_last_sync',time());if(!in_array((string)$o->shipping_status,['shipped','delivered'],true)){$o->shipping_status='shipped';$o->save();}FCPF_Order_Store::sync($o);}
}

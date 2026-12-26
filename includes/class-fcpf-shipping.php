<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_Shipping {
    private const CART_KEY='fcpf_rc9_shipping'; private const ZONE='FCPF RC9 Shipping Bridge'; private const LOCK='fcpf_rc9_shipping_lock';
    private static ?self $instance=null; private array $enabled=[]; private bool $locked=false; private bool $shutdown=false;
    public static function instance():self { return self::$instance ??= new self(); }
    private function __construct() {
        // A merchant can delegate all customer shipping to FluentCart.
        // Do not register checkout hooks in that mode, including old cart capture.
        if (!self::enabled()) return;
        // The native carrier path owns checkout when orchestration v3 is active.
        if (class_exists('FCPF_Shipping_Bridge_V3', false) && FCPF_Shipping_Bridge_V3::enabled()) return;
        add_action('wp_ajax_fluent_cart_checkout_routes',[$this,'prime_checkout'],1); add_action('wp_ajax_nopriv_fluent_cart_checkout_routes',[$this,'prime_checkout'],1);
        add_action('wp_ajax_fluent_cart_place_order',[$this,'prime_order'],1); add_action('wp_ajax_nopriv_fluent_cart_place_order',[$this,'prime_order'],1);
        add_filter('fluent_cart/checkout/before_patch_checkout_data',[$this,'before_patch'],5,2);
        add_action('fluent_cart/checkout/form_data_changed',[$this,'form_data_changed'],5,1);
        add_action('fluent_cart/after_shipping_fields_section',[$this,'shipping_notice'],20,1);
        add_action('fluent_cart/cart/cart_data_items_updated',[$this,'items_changed'],5,1);
        add_filter('fluent_cart/checkout/validate_before_process',[$this,'final_validate'],5,2);
        // FluentCart's central rate-list filter (where available) keeps merchant zone rates
        // out of mapped-only carts without disabling the merchant's shipping configuration.
        add_filter('fluent_cart/shipping/available_rates',[$this,'isolate_checkout_rates'],30,2);
        add_action('fluent_cart/order/after_items_calculated',[$this,'capture_order_shipping'],5,1);
        add_action('template_redirect',[$this,'prime_render'],1);
        add_action('wp_enqueue_scripts',[$this,'checkout_assets'],20);
        add_action('fluent_cart/after_shipping_fields_section',[$this,'load_checkout_assets'],5);
    }
    /** Classify local cart items without sending unrelated product details to the supplier. */
    private static function cart_scope(array $items):string {
        $mapped=0; $otherPhysical=0;
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $type=strtolower((string)($item['fulfillment_type']??''));
            if ($type!=='physical') continue;
            $vid=(int)($item['object_id']??$item['variation_id']??0);
            if ($vid>0 && FCPF_Mapping::get($vid)) $mapped++;
            else $otherPhysical++;
        }
        if ($mapped && $otherPhysical) return 'mixed_physical';
        return $mapped?'mapped':'native';
    }
    /**
     * Isolate the rate *selection* for connector-only carts. Never mutate merchant
     * ShippingMethod records, disable zones globally, or change the quoted prices.
     * The mixed-physical final checkout guard remains in force.
     * This requires FluentCart's available_rates filter; older versions without
     * that hook retain their existing presentation and final validation.
     */
    public function isolate_checkout_rates($rates,$context) {
        if (!is_array($rates) || !self::enabled() || !class_exists('FluentCart\App\Helpers\CartHelper')) return $rates;
        $cart=\FluentCart\App\Helpers\CartHelper::getCart();
        if (!$cart || !$cart->requireShipping()) return $rates;
        $items=is_array($context) && isset($context['items']) && is_array($context['items']) ? $context['items'] : (array)$cart->cart_data;
        if (!in_array(self::cart_scope($items), ['mapped','mixed_physical'], true)) return $rates;
        $hash=(string)($cart->cart_hash??'');
        if ($hash==='') return $rates;
        $filtered=[];
        foreach ($rates as $rate) {
            if (!is_array($rate) || (string)($rate['carrier']??'')!=='manual') continue;
            $settings=(array)($rate['settings']??[]);
            if (!empty($settings['fcpf_rc9']) && hash_equals($hash,(string)($settings['cart_hash']??''))) {
                $filtered[]=$rate;
            }
        }
        // No connector quote available: fail closed rather than offering a native
        // zone price that does not cover this mapped-only shipment.
        return $filtered;
    }
    private static function mixed_cart_message():string {
        return 'Some physical items in your cart need to be purchased separately. Please adjust your cart to continue.';
    }
    private static function public_shipping_message($error):string {
        $message=is_wp_error($error)?$error->get_error_message():(string)$error;
        if (stripos($message,'ships to')!==false && stripos($message,'outside of this region')!==false)
            return 'This product cannot be shipped to your selected country. Please change the delivery address or remove the unavailable product from your cart.';
        if (is_wp_error($error) && $error->get_error_code()==='fcpf_mixed_physical') return self::mixed_cart_message();
        return 'Shipping options are temporarily unavailable. Please try again or contact the store.';
    }
    public static function enabled():bool { return FCPF_API::settings()['shipping_mode']!=='disabled'; }
    public function checkout_assets():void {
        if (is_admin() || !self::enabled()) return;
        $id=class_exists('FluentCart\\App\\Helpers\\Helper')?(int)\FluentCart\App\Helpers\Helper::shopConfig('checkout_page_id'):0;
        $post=get_queried_object();
        if(($id&&is_page($id)) || ($post instanceof WP_Post && (has_shortcode($post->post_content,'fluent_cart_checkout') || strpos($post->post_content,'wp:fluent-cart/checkout')!==false)))$this->load_checkout_assets();
    }
    public function load_checkout_assets():void {
        if(is_admin() || !self::enabled())return;
        wp_enqueue_script('fcpf-checkout-shipping',plugins_url('assets/checkout-shipping.js',FCPF_FILE),[],FCPF_VERSION,true);
    }
    public function prime_checkout():void {
        if (!self::enabled() || !class_exists('FluentCart\\App\\Helpers\\CartHelper')) return;
        $nonce = isset($_SERVER['HTTP_X_WP_NONCE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WP_NONCE'])) : '';
        if (!wp_verify_nonce($nonce, 'fluentcart') && !wp_verify_nonce($nonce, 'wp_rest')) return;
        $action=sanitize_key((string)wp_unslash($_REQUEST['fc_checkout_action']??'')); if (!in_array($action,['get_shipping_methods_list_view','save_checkout_data','get_checkout_summary_view'],true)) return;
        $cart=\FluentCart\App\Helpers\CartHelper::getCart(); if (!$cart || !$cart->requireShipping() || self::cart_scope((array)$cart->cart_data)==='native' || !$this->lock()) return;
        $state=(array)($cart->checkout_data[self::CART_KEY]??[]); $this->enable_ids((array)($state['method_ids']??[]));
        if ($action==='get_shipping_methods_list_view') {
            $form=(array)($cart->checkout_data['form_data']??[]);
            $request = ['country_code'=>sanitize_text_field(wp_unslash($_REQUEST['country_code']??'')), 'state'=>sanitize_text_field(wp_unslash($_REQUEST['state']??''))];
            $address=$this->list_view_address($form,$request);
            if (!$this->rate_address_ready($address)) {
                // Printful rate estimates need country, plus state/province for US/CA/AU. Other address fields are optional.
                if ($this->uses_shipping_address($form,$request)) $this->clear_cart_state($cart);
                return;
            }
            $rates=$this->quote((array)$cart->cart_data,$address);
            if (is_wp_error($rates) || !$rates) { $this->mark_cart_unavailable($cart,$address,self::public_shipping_message($rates)); return; }
            $native=$this->sync_methods($cart,$rates,$address);
            if (!$native) { $this->clear_cart_state($cart); return; }
            $this->enable_ids(array_column($native,'method_id'));
            $checkout=(array)$cart->checkout_data;
            $selected=$this->find_rate($native,(int)($checkout['shipping_data']['shipping_method_id']??0))?:($native[0]??null);
            if ($selected) {
                $checkout[self::CART_KEY]=['status'=>'ready','method_ids'=>array_map('intval',array_column($native,'method_id')),'rates'=>$native,'address'=>$address,'selected_method_id'=>(int)$selected['method_id'],'selected_rate_id'=>(string)$selected['rate_id'],'updated_at'=>time()];
                $cart->checkout_data=$checkout; $cart->save();
            }
        }
    }
    public function prime_order():void {
        if (!self::enabled() || !class_exists('FluentCart\\App\\Helpers\\CartHelper')) return;
        $nonce = isset($_SERVER['HTTP_X_WP_NONCE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WP_NONCE'])) : '';
        if (!wp_verify_nonce($nonce, 'fluentcart') && !wp_verify_nonce($nonce, 'wp_rest')) return;
        // FluentCart validates fc_selected_shipping_method but browser selection is fc_shipping_method.
        // Normalize both names before FluentCart reads request data.
        $selected=absint(wp_unslash($_REQUEST['fc_selected_shipping_method']??0)); $radio=absint(wp_unslash($_REQUEST['fc_shipping_method']??0)); $id=$selected?:$radio;
        if ($id) { $_REQUEST['fc_selected_shipping_method']=$id; $_REQUEST['fc_shipping_method']=$id; $_POST['fc_selected_shipping_method']=$id; $_POST['fc_shipping_method']=$id; }
        $cart=\FluentCart\App\Helpers\CartHelper::getCart(); if (!$cart || !$cart->requireShipping() || self::cart_scope((array)$cart->cart_data)==='native' || !$this->lock()) return;
        $state=(array)($cart->checkout_data[self::CART_KEY]??[]); $this->enable_ids((array)($state['method_ids']??[]));
    }
    public function prime_render():void {
        if (is_admin() || wp_doing_ajax() || !self::enabled() || !class_exists('FluentCart\\App\\Helpers\\CartHelper')) return;
        $cart=\FluentCart\App\Helpers\CartHelper::getCart(); if (!$cart || !$cart->requireShipping() || self::cart_scope((array)$cart->cart_data)==='native' || !$this->lock()) return;
        $state=(array)($cart->checkout_data[self::CART_KEY]??[]); $this->enable_ids((array)($state['method_ids']??[]));
    }
    public function before_patch($fill,$data) {
        if (!self::enabled()) return $fill; $cart=$data['cart']??null; if (!$cart || !$cart->requireShipping() || self::cart_scope((array)($fill['cart_data']??$cart->cart_data))==='native' || !$this->lock()) return $fill;
        $changes=(array)($data['changes']??[]); $watch=['ship_to_different','shipping_country','shipping_state','shipping_postcode','shipping_city','shipping_address_1','shipping_address_2','shipping_phone','billing_country','billing_state','billing_postcode','billing_city','billing_address_1','billing_address_2','billing_phone','shipping_method_id'];
        if ($changes && !array_intersect(array_keys($changes),$watch)) return $fill;
        $address=$this->address((array)($fill['checkout_data']['form_data']??[]));
        if (!$this->address_ready($address)) {
            // Keep a confirmed regional restriction while the customer edits other address fields.
            // Otherwise a partial form update hides the real shipping failure.
            $previous=(array)($fill['checkout_data'][self::CART_KEY]??[]);
            $sameCountry=strtoupper((string)($previous['address']['country_code']??''))===strtoupper((string)($address['country_code']??''));
            if (($previous['status']??'')==='unavailable' && $sameCountry
                && $this->expected_region_message((string)($previous['message']??''))) return $fill;
            $this->clear_state($fill,$cart); return $fill;
        }
        $rates=$this->quote((array)($fill['cart_data']??[]),$address); if (is_wp_error($rates) || !$rates) { if (!$this->expected_region_restriction($rates)) { FCPF_Logger::write('error','Shipping quote failed',['subsystem'=>'shipping','error'=>is_wp_error($rates)?$rates->get_error_message():'No rates','destination'=>$this->safe_destination($address)]); } $this->clear_state($fill,$cart); $fill['checkout_data'][self::CART_KEY]=['status'=>'unavailable','address'=>$address,'message'=>self::public_shipping_message($rates),'updated_at'=>time()]; return $fill; }
        $native=$this->sync_methods($cart,$rates,$address); if (!$native) { $this->clear_state($fill,$cart); return $fill; } $this->enable_ids(array_column($native,'method_id'));
        $requested=(int)($fill['checkout_data']['shipping_data']['shipping_method_id']??0); $selected=$this->find_rate($native,$requested) ?: $native[0];
        $method=\FluentCart\App\Models\ShippingMethod::query()->find((int)$selected['method_id']); if ($method) {
            $calc=\FluentCart\App\Helpers\CartHelper::calculateShippingMethodCharge($method,(array)$fill['cart_data'],'items');
            $fill['cart_data']=(array)($calc['items']??$fill['cart_data']); $fill['checkout_data']['shipping_data']['shipping_method_id']=(int)$method->id; $fill['checkout_data']['shipping_data']['shipping_charge']=(int)($calc['shipping_amount']??round((float)$selected['rate']*100));
        }
        $fill['checkout_data'][self::CART_KEY]=['status'=>'ready','method_ids'=>array_map('intval',array_column($native,'method_id')),'rates'=>$native,'address'=>$address,'selected_method_id'=>(int)$selected['method_id'],'selected_rate_id'=>(string)$selected['rate_id'],'updated_at'=>time()];
        $fill['hook_changes']['shipping']=true;
        
        return $fill;
    }

    public function form_data_changed($data):void {
        if (!self::enabled()) return;
        $cart=is_array($data)?($data['cart']??null):null;
        if (!$cart || !$cart->requireShipping() || self::cart_scope((array)$cart->cart_data)==='native' || !$this->lock()) return;
        $form=(array)($cart->checkout_data['form_data']??[]);
        $address=$this->address($form);
        if (!$this->rate_address_ready($address)) { $this->clear_cart_state($cart); return; }
        $rates=$this->quote((array)$cart->cart_data,$address);
        if (is_wp_error($rates) || !$rates) {
            $this->mark_cart_unavailable($cart,$address,self::public_shipping_message($rates));
            if (!$this->expected_region_restriction($rates)) { FCPF_Logger::write('error','Shipping unavailable for destination',['subsystem'=>'shipping','destination'=>$this->safe_destination($address),'error'=>is_wp_error($rates)?$rates->get_error_message():'No rates returned']); }
            return;
        }
        $native=$this->sync_methods($cart,$rates,$address);
        if (!$native) { $this->mark_cart_unavailable($cart,$address,'No shipping methods are available for this cart and destination.'); return; }
        $this->enable_ids(array_column($native,'method_id'));
        $checkout=(array)$cart->checkout_data;
        $old=(int)($checkout['shipping_data']['shipping_method_id']??0);
        $selected=$this->find_rate($native,$old)?:($native[0]??null);
        if (!$selected) { $this->mark_cart_unavailable($cart,$address,'No shipping methods are available for this cart and destination.'); return; }
        $method=\FluentCart\App\Models\ShippingMethod::query()->find((int)$selected['method_id']);
        $charge=(int)round((float)$selected['rate']*100);
        if ($method) {
            $calc=\FluentCart\App\Helpers\CartHelper::calculateShippingMethodCharge($method,(array)$cart->cart_data,'items');
            $cart->cart_data=(array)($calc['items']??$cart->cart_data);
            $charge=(int)($calc['shipping_amount']??$charge);
        }
        $checkout=(array)$cart->checkout_data;
        $checkout[self::CART_KEY]=['status'=>'ready','method_ids'=>array_map('intval',array_column($native,'method_id')),'rates'=>$native,'address'=>$address,'selected_method_id'=>(int)$selected['method_id'],'selected_rate_id'=>(string)$selected['rate_id'],'updated_at'=>time()];
        $checkout['shipping_data']['shipping_method_id']=(int)$selected['method_id'];
        $checkout['shipping_data']['shipping_charge']=$charge;
        $cart->checkout_data=$checkout;
        $cart->save();
        
    }
    public function shipping_notice($data):void {
        if (!self::enabled()) return;
        $cart=is_array($data)?($data['cart']??null):null;
        if (!$cart || !$cart->requireShipping() || self::cart_scope((array)$cart->cart_data)==='native') return;
        $state=(array)($cart->checkout_data[self::CART_KEY]??[]);
        if (($state['status']??'')!=='unavailable') return;
        $message=(string)($state['message']??'');
        $notice=$this->expected_region_message($message) ?: self::public_shipping_message($message);
        if ($message===self::mixed_cart_message()) $notice=$message;
        echo '<div class="fcpf-shipping-unavailable" role="alert" style="margin-top:12px;padding:12px 14px;border:1px solid #d99b91;border-radius:8px;background:#fff4f2;color:#8a2f24;"><strong>Shipping unavailable</strong><br>'.esc_html($notice).'</div>';
    }

    public function items_changed($data):void {
        if (!self::enabled()) return; $scope=is_array($data)?(string)($data['scope']??''):''; if (in_array($scope,['apply_coupons','discounts_recalculated','remove_coupon','payment_method_fee_recalculate'],true)) return;
        $cart=is_array($data)?($data['cart']??null):null; if (!$cart || !$cart->requireShipping() || self::cart_scope((array)$cart->cart_data)==='native' || !$this->lock()) return; $address=$this->address((array)($cart->checkout_data['form_data']??[])); if (!$this->address_ready($address)) return;
        $rates=$this->quote((array)$cart->cart_data,$address); if (is_wp_error($rates)||!$rates) return; $native=$this->sync_methods($cart,$rates,$address); $this->enable_ids(array_column($native,'method_id'));
        $checkout=(array)$cart->checkout_data; $old=(int)($checkout['shipping_data']['shipping_method_id']??0); $selected=$this->find_rate($native,$old)?:($native[0]??null); if (!$selected) return;
        $checkout[self::CART_KEY]=['status'=>'ready','method_ids'=>array_map('intval',array_column($native,'method_id')),'rates'=>$native,'address'=>$address,'selected_method_id'=>(int)$selected['method_id'],'selected_rate_id'=>(string)$selected['rate_id'],'updated_at'=>time()]; $cart->checkout_data=$checkout; $cart->save();
    }
    public function final_validate($validation,$data) {
        if (is_wp_error($validation) || !self::enabled() || !class_exists('FluentCart\\App\\Helpers\\CartHelper')) return $validation;
        $cart=\FluentCart\App\Helpers\CartHelper::getCart();
        if (!$cart || !$cart->requireShipping()) return $validation;
        // A connector method can be globally visible while another checkout is quoting.
        // Never allow a native-only cart to submit a connector-owned method.
        // This protects order acceptance, but does not hide leaked methods in the UI.
        if (self::cart_scope((array)$cart->cart_data)==='native') {
            $selected=absint($data['fc_selected_shipping_method']??$data['fc_shipping_method']??0);
            if ($selected>0 && class_exists('FluentCart\App\Models\ShippingMethod')) {
                $method=\FluentCart\App\Models\ShippingMethod::query()->find($selected);
                if ($method) {
                    $settings=is_array($method->settings)?$method->settings:[];
                    if (!empty($settings['fcpf_rc9'])) {
                        return new WP_Error('fcpf_cross_cart_shipping','This shipping option is unavailable for your cart. Please refresh checkout and choose another option.');
                    }
                }
            }
            return $validation;
        }
        // Mixed physical carts are accepted only when the bridge can quote and
        // revalidate one complete, independently priced shipping method.
        if (!$this->lock()) return new WP_Error('fcpf_busy','Shipping is busy. Please try again.');
        $form=(array)($cart->checkout_data['form_data']??[]); foreach(['ship_to_different','billing_address_1','billing_address_2','billing_city','billing_state','billing_country','billing_postcode','billing_phone','shipping_address_1','shipping_address_2','shipping_city','shipping_state','shipping_country','shipping_postcode','shipping_phone'] as $k) if (array_key_exists($k,$data)) $form[$k]=sanitize_text_field((string)$data[$k]);
        // FluentCart resolves returning customers' saved address IDs later in
        // CheckoutApi::prepareAddressData(). This validation hook runs earlier.
        // Use FluentCart's own ownership-checked address helper here so a saved
        // postcode (and the other address fields) is available before validation.
        // Do not modify the customer's saved record or bypass address checks.
        if (class_exists('FluentCart\App\Helpers\AddressHelper')) {
            $helper='FluentCart\App\Helpers\AddressHelper';
            foreach (['billing_address_id','shipping_address_id'] as $key) {
                if (!empty($data[$key])) $form[$key]=absint($data[$key]);
            }
            $form=$helper::maybePushAddressDataForCheckout($form,'billing');
            if ((string)($form['ship_to_different']??'no')==='yes') {
                $form=$helper::maybePushAddressDataForCheckout($form,'shipping');
            }
        }
        $address=$this->address($form); if (!$this->address_ready($address)) {
            // A partial address still needs FluentCart's normal address validation.
            // Do not mask a previously confirmed regional shipping restriction.
            $state=(array)($cart->checkout_data[self::CART_KEY]??[]);
            $reason=$this->expected_region_message((string)($state['message']??''));
            if ($reason && ($state['status']??'')==='unavailable'
                && strtoupper((string)($state['address']['country_code']??''))===strtoupper((string)($address['country_code']??''))) {
                return new WP_Error('fcpf_shipping_region_unavailable',$reason);
            }
            return new WP_Error('fcpf_address','Please complete the delivery address before placing the order.');
        }
        $rates=$this->quote((array)$cart->cart_data,$address); if (is_wp_error($rates)||!$rates) {
            $message=self::public_shipping_message($rates);
            return new WP_Error('fcpf_shipping',$this->expected_region_message($message)?:self::public_shipping_message($rates));
        }
        $native=$this->sync_methods($cart,$rates,$address); $this->enable_ids(array_column($native,'method_id'));
        $selected=absint($data['fc_selected_shipping_method']??$data['fc_shipping_method']??0); $chosen=$this->find_rate($native,$selected);
        FCPF_Logger::write($chosen?'info':'error','Final shipping validation',['subsystem'=>'shipping','selected_method'=>$selected,'available_method_ids'=>array_column($native,'method_id'),'result'=>$chosen?'pass':'fail']);
        if (!$chosen) return new WP_Error('fcpf_shipping_changed','The selected shipping method is no longer available. Please select a current shipping option.');
        if (self::cart_scope((array)$cart->cart_data)==='mixed_physical') {
            $method=\FluentCart\App\Models\ShippingMethod::query()->find((int)$chosen['method_id']);
            $actual=$method?\FluentCart\App\Helpers\CartHelper::calculateShippingMethodCharge($method,(array)$cart->cart_data):-1;
            if ((int)$actual!==(int)round((float)$chosen['rate']*100)) return new WP_Error('fcpf_shipping_changed','Shipping has changed. Please refresh checkout and select a shipping option again.');
        }
        $checkout=(array)$cart->checkout_data; $checkout[self::CART_KEY]=['status'=>'ready','method_ids'=>array_map('intval',array_column($native,'method_id')),'rates'=>$native,'address'=>$address,'selected_method_id'=>(int)$chosen['method_id'],'selected_rate_id'=>(string)$chosen['rate_id'],'updated_at'=>time()]; $checkout['shipping_data']['shipping_method_id']=(int)$chosen['method_id']; $checkout['shipping_data']['shipping_charge']=(int)round((float)$chosen['rate']*100); $cart->checkout_data=$checkout; $cart->save();
        return $validation;
    }
    public function capture_order_shipping($event):void {
        if (!self::enabled()) return;
        $order=is_array($event)?($event['order']??null):null; $cart=is_array($event)?($event['cart']??null):null;
        if (!$order || !$cart) return;
        $state=(array)($cart->checkout_data[self::CART_KEY]??[]);
        $chosen=$this->find_rate((array)($state['rates']??[]),(int)($state['selected_method_id']??0));
        if ($chosen && method_exists($order,'updateMeta')) $order->updateMeta('fcpf_shipping_selection',$chosen);
    }
    /** Reuse the existing Printful rate engine without legacy DB shipping methods. */
    public function quoteForCarrier(array $cartData, array $address) { return self::enabled()?$this->quote($cartData, $address):[]; }
    private function quote(array $cartData,array $address) {
        $settings=FCPF_API::settings();
        $mapped=$this->mapped_items($cartData);if(is_wp_error($mapped))return$mapped;if(!$mapped)return[];
        $currency=class_exists('FluentCart\\App\\Helpers\\Helper')?strtoupper((string)\FluentCart\App\Helpers\Helper::shopConfig('currency')):'USD';$currency=$currency?:'USD';
        $standard=!empty($settings['standard_shipping_enabled']);$express=!empty($settings['express_shipping_enabled']);$ddp=!empty($settings['ddp_shipping_enabled']);$free=!empty($settings['free_shipping_enabled']);
        $out=[];
        if($standard||$express||$ddp||$free){
            if(!FCPF_OAuth::is_connected())return new WP_Error('not_connected','Printful is not connected.');
            // Store shipping-method diagnostics require a scope unavailable to store-level Public Apps.
            // Live checkout quotes use shipping/rates below.
            $locale=(string)get_locale();if($locale==='')$locale='en_US';
            $payload=['recipient'=>$address,'items'=>array_map(static fn($i)=>array_filter(['variant_id'=>$i['variant_id'],'quantity'=>$i['quantity'],'value'=>$i['value']??null],static fn($v)=>$v!==null&&$v!==''),$mapped),'currency'=>$currency,'locale'=>$locale];
            $query=['expedited'=>true,'is_billing_phone_number_mandatory'=>false];
            
            $r=FCPF_API::post('shipping/rates',$payload,$query);if(is_wp_error($r))return$r;
            $allRates=array_values(array_filter((array)($r['result']??[]),'is_array'));$standardAvailable=false;
            $serviceLog=[];foreach($allRates as $x)$serviceLog[]=['id'=>sanitize_text_field((string)($x['id']??'')),'name'=>sanitize_text_field((string)($x['name']??'')),'rate'=>sanitize_text_field((string)($x['rate']??'')),'currency'=>sanitize_text_field((string)($x['currency']??''))];
            
            foreach($allRates as $rate){
                $id=sanitize_text_field((string)($rate['id']??''));if($id==='')continue;$serviceName=sanitize_text_field((string)($rate['name']??$id));$upperId=strtoupper($id);$upperName=strtoupper($serviceName);
                $isDdp=str_contains($upperId,'DDP')||str_contains($upperName,'DDP');$isExpress=!$isDdp&&(str_contains($upperId,'EXPRESS')||str_contains($upperId,'EXPEDIT')||str_contains($upperName,'EXPRESS')||str_contains($upperName,'EXPEDIT'));$isStandard=$upperId==='STANDARD';if($isStandard)$standardAvailable=true;
                if(($isStandard&&!$standard)||($isExpress&&!$express)||($isDdp&&!$ddp)||(!$isStandard&&!$isExpress&&!$isDdp))continue;
                $customerName=$isStandard?'Standard Shipping':($isDdp?'Standard DDP':($isExpress?'Express Shipping':$this->customer_label($serviceName)));
                // Printful's minDeliveryDays/maxDeliveryDays describe estimated
                // delivery, NOT necessarily transit after fulfillment. Only an
                // explicitly labelled transit window may be described as such.
                $minDays=max(0,(int)($rate['minDeliveryDays']??$rate['min_delivery_days']??0));
                $maxDays=max(0,(int)($rate['maxDeliveryDays']??$rate['max_delivery_days']??0));
                $estimate='';
                if (preg_match('/\b(\d{1,2})\s*[-–—]\s*(\d{1,2})\s+business\s+days?\s+after\s+fulfil(?:l)?ment\b/i', $serviceName, $matches)
                    && (int)$matches[1]>0 && (int)$matches[2]>=(int)$matches[1]) {
                    $estimate=(int)$matches[1].'–'.(int)$matches[2].' business days after fulfillment';
                } elseif (preg_match('/\b(\d{1,2})\s+business\s+days?\s+after\s+fulfil(?:l)?ment\b/i', $serviceName, $matches)
                    && (int)$matches[1]>0) {
                    $estimate=(int)$matches[1].' business day'.((int)$matches[1]===1?'':'s').' after fulfillment';
                }
                // FluentCart renders the rate title; keep one simple visible line.
                // Prefer an explicit shipping-transit window when the API supplies one.
                // Delivery-day totals are deliberately NOT relabelled as transit time.
                if ($estimate === '') {
                    $transit = is_array($rate['transit'] ?? null) ? $rate['transit'] : [];
                    $minTransit = (int)($rate['minTransitDays'] ?? $rate['min_transit_days'] ?? $transit['minDays'] ?? $transit['min_days'] ?? 0);
                    $maxTransit = (int)($rate['maxTransitDays'] ?? $rate['max_transit_days'] ?? $transit['maxDays'] ?? $transit['max_days'] ?? 0);
                    if ($minTransit > 0 && $maxTransit >= $minTransit && $maxTransit <= 90) {
                        $estimate = ($minTransit === $maxTransit ? (string)$minTransit : $minTransit.'–'.$maxTransit)
                            .' business day'.($maxTransit === 1 ? '' : 's').' after fulfillment';
                    }
                }
                // Diagnostic metadata contains only rate field names and day counts;
                // never log recipient data, OAuth tokens or the full supplier response.
                
                // Printful's delivery-day fields are delivery estimates, not proven
                // transit-after-fulfillment durations. Show them with accurate wording
                // only when the API does not supply an explicit transit estimate.
                if ($estimate === '' && $minDays > 0 && $maxDays >= $minDays && $maxDays <= 90) {
                    $range = $minDays === $maxDays ? (string)$minDays : $minDays.'–'.$maxDays;
                    $estimate = 'estimated delivery: '.$range.' business day'.($maxDays === 1 ? '' : 's');
                }
                // FluentCart displays the rate title, including on mixed carts.
                $visibleName=$customerName.($estimate!==''?' ('.$estimate.')':'');
                $out[]=['id'=>$id,'name'=>$visibleName,'service_name'=>$serviceName,'rate'=>number_format(max(0,(float)($rate['rate']??0)),2,'.',''),'currency'=>strtoupper(sanitize_text_field((string)($rate['currency']??$currency))),'fulfillment_policy'=>'customer_selected','description'=>'','min_delivery_days'=>$minDays?:null,'max_delivery_days'=>$maxDays?:null];
            }
        }
        $freeLabel=trim((string)($settings['shipping_label']??''));if($freeLabel==='')$freeLabel='Free Shipping';
        if($free&&!empty($standardAvailable))$out[]=['id'=>'FCPF_FREE','name'=>$freeLabel,'rate'=>'0.00','currency'=>$currency,'fulfillment_policy'=>'standard'];
        $seen=[];$unique=[];foreach($out as $rate){$freeRate=((float)($rate['rate']??0)===0.0)&&str_contains(strtoupper((string)($rate['id']??'')),'FREE');$key=$freeRate?'FCPF_FREE_COMBINED':(string)($rate['id']??'');if(isset($seen[$key]))continue;$seen[$key]=1;$unique[]=$rate;}
        return$unique;
    }
    private function mapped_items(array $cartData) {
        $items=[]; foreach($cartData as $item){ if ((string)($item['fulfillment_type']??'')!=='physical') continue; $vid=(int)($item['object_id']??0); $map=$vid?FCPF_Mapping::get($vid):null; if (!$map && self::cart_scope($cartData)==='mixed_physical') continue; if (!$map){ FCPF_Logger::write('error','Unmapped physical cart item',array_merge(['subsystem'=>'shipping','title'=>(string)($item['title']??$item['product_title']??'')],FCPF_Mapping::diagnose($item))); return new WP_Error('unmapped','A physical cart item is not mapped to Printful (FluentCart variation '.$vid.').'); } $catalog=(int)($map['catalog_variant_id']??0); if (!$catalog){ FCPF_Logger::write('error','Mapped item missing catalog variant',array_merge(['subsystem'=>'shipping','title'=>(string)($item['title']??$item['product_title']??'')],FCPF_Mapping::diagnose($item))); return new WP_Error('catalog_variant','Mapped FluentCart variation '.$vid.' has no Printful catalog variant ID.'); }  $e=['variant_id'=>$catalog,'quantity'=>max(1,(int)($item['quantity']??1))]; if ((int)($item['unit_price']??0)>0)$e['value']=number_format((int)$item['unit_price']/100,2,'.',''); $items[]=$e; } return $items;
    }
    /**
     * Compose a supplier quote and a merchant zone quote without counting the
     * supplier item in per-item merchant zone fees. All amounts are in cents.
     * The bridge method is per-order and FluentCart adds its own shipping-class
     * fees for the whole cart; subtract that exact amount from the base rate.
     * If a non-negative, representable rate cannot be built, fail closed.
     */
    private function mixed_shipping_rates(array $items,array $supplierRates,array $address):array {
        $helper='FluentCart\App\Helpers\CartHelper';
        $methodClass='FluentCart\App\Models\ShippingMethod';
        // Bridge amounts are authored in store currency. Fail closed when
        // FluentCart is quoting a different currency until conversion is audited.
        if (class_exists('FluentCart\App\Modules\MultiCurrency\Services\CartCurrency')) {
            $quote=\FluentCart\App\Modules\MultiCurrency\Services\CartCurrency::currentQuote();
            $current=strtoupper((string)($quote['currency']??''));
            $base=strtoupper((string)\FluentCart\App\Helpers\Helper::shopConfig('currency'));
            if ($current!=='' && $base!=='' && $current!==$base) return [];
        }
        if (!class_exists($helper)||!class_exists($methodClass)) return [];
        $native=[];
        foreach ($items as $item) {
            if (!is_array($item) || strtolower((string)($item['fulfillment_type']??''))!=='physical') continue;
            $vid=(int)($item['object_id']??$item['variation_id']??0);
            if ($vid && FCPF_Mapping::get($vid)) continue;
            $native[]=$item;
        }
        if (!$native) return [];
        $country=(string)($address['country_code']??'');
        $state=(string)($address['state_code']??'');
        $methods=$methodClass::getApplicableForCountry($country,$state?:null);
        $result=[];
        foreach ($methods as $method) {
            $settings=(array)$method->settings;
            if (!empty($settings['fcpf_rc9']) || !$method->is_enabled) continue;
            if (!$helper::shippingMethodCoversItems($method,$native)) continue;
            $nativeCents=$helper::calculateShippingMethodCharge($method,$native);
            if (!is_numeric($nativeCents) || $nativeCents<0) continue;
            // Calculate exactly what core will add to a bridge per-order method.
            $feeMethod=clone $method;
            $feeMethod->amount=0;
            $feeMethod->type='flat_rate';
            $feeMethod->settings=['configure_rate'=>'per_order','class_aggregation'=>'sum_all'];
            $fullFees=$helper::calculateShippingMethodCharge($feeMethod,$items);
            if (!is_numeric($fullFees) || $fullFees<0) continue;
            foreach ($supplierRates as $rate) {
                $supplierCents=(int)round((float)($rate['rate']??0)*100);
                $total=(int)$nativeCents+$supplierCents;
                $base=$total-(int)$fullFees;
                if ($base<0 || $total<0) continue;
                $combined=$rate;
                $combined['sync_key']='MIXED_'.(int)$method->id.'_'.sanitize_key((string)($rate['id']??''));
                $combined['name']='Combined '.(string)($rate['name']??'Shipping');
                $combined['rate']=number_format($base/100,2,'.','');
                $combined['total_rate']=number_format($total/100,2,'.','');
                $combined['native_method_id']=(int)$method->id;
                $result[]=$combined;
            }
        }
        return $result;
    }
    private function sync_methods($cart,array $rates,array $address):array {
        if (!class_exists('FluentCart\\App\\Models\\ShippingZone')||!class_exists('FluentCart\\App\\Models\\ShippingMethod')) return [];
        $zone=$this->zone(); if (!$zone) return []; $cartHash=(string)($cart->cart_hash??''); if ($cartHash==='') return [];
        $existing=\FluentCart\App\Models\ShippingMethod::query()->where('zone_id',(int)$zone->id)->get(); $byRate=[];$owned=[];
        foreach($existing as $m){ $s=is_array($m->settings)?$m->settings:[]; if (empty($s['fcpf_rc9']) || (string)($s['cart_hash']??'')!==$cartHash) continue; $owned[]=$m; $byRate[(string)($s['rate_id']??'')]=$m; }
        if (self::cart_scope((array)$cart->cart_data)==='mixed_physical') {
            $rates=$this->mixed_shipping_rates((array)$cart->cart_data,$rates,$address);
            if (!$rates) {
                FCPF_Logger::write('error','Mixed cart shipping could not be safely combined',['subsystem'=>'shipping']);
                return [];
            }
        }
        $keep=[];$out=[];$order=1; foreach($rates as $rate){ $rid=sanitize_text_field((string)($rate['sync_key']??$rate['id']??'')); if ($rid==='')continue; $m=$byRate[$rid]??null; $settings=['configure_rate'=>'per_order','class_aggregation'=>'sum_all','fcpf_rc9'=>1,'cart_hash'=>$cartHash,'rate_id'=>$rid,'supplier_rate_id'=>sanitize_text_field((string)($rate['id']??$rid)),'fulfillment_policy'=>sanitize_key((string)($rate['fulfillment_policy']??'standard')),'updated_at'=>time()];
            $description=sanitize_text_field((string)($rate['description']??''));
            $meta=['fcpf_rc9'=>1];if($description!=='')$meta['description']=$description;
            $data=['zone_id'=>(int)$zone->id,'title'=>$this->customer_label((string)($rate['name']??'Shipping')),'type'=>'flat_rate','settings'=>$settings,'amount'=>(float)($rate['rate']??0),'is_enabled'=>0,'order'=>$order++,'states'=>[],'meta'=>$meta];
            if(!$m)$m=\FluentCart\App\Models\ShippingMethod::query()->create($data); else { foreach($data as $k=>$v)$m->{$k}=$v; $m->save(); } if(!$m)continue; $keep[(int)$m->id]=1; $out[]=['method_id'=>(int)$m->id,'rate_id'=>sanitize_text_field((string)($rate['id']??$rid)),'name'=>$data['title'],'rate'=>number_format((float)($rate['total_rate']??$data['amount']),2,'.',''),'currency'=>strtoupper((string)($rate['currency']??'')),'fulfillment_policy'=>$settings['fulfillment_policy']]; }
        foreach($owned as $m) if(!isset($keep[(int)$m->id]))$m->delete(); return $out;
    }
    private function zone(){ $z=\FluentCart\App\Models\ShippingZone::query()->where('name',self::ZONE)->first(); if($z){$meta=(array)$z->meta;if(!empty($meta['fcpf_rc9']))return $z;} return \FluentCart\App\Models\ShippingZone::query()->create(['name'=>self::ZONE,'region'=>'all','order'=>999,'shipping_class_id'=>0,'meta'=>['fcpf_rc9'=>1]]); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory locks are connection-scoped atomic operations; cached results cannot acquire or release a lock.
    private function lock():bool { if($this->locked)return true; global $wpdb; if(!$wpdb||!method_exists($wpdb,'get_var'))return false; $r=$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)',self::LOCK,5)); if((string)$r!=='1')return false; $this->locked=true;$this->shutdown();$this->recover_stale_methods();return true; }
    /** Clean up only connector-owned temporary methods before switching off the connector. */
    public function prepare_native_shipping(): bool {
        // Current v3 never persists rate methods. Older installations may still have them.
        if (!class_exists('FluentCart\App\Models\ShippingZone') || !class_exists('FluentCart\App\Models\ShippingMethod')) return true;
        try {
            $zone=\FluentCart\App\Models\ShippingZone::query()->where('name',self::ZONE)->first();
            if (!$zone || empty(((array)$zone->meta)['fcpf_rc9'])) return true;
            if (!$this->lock()) return false;
            $methods=\FluentCart\App\Models\ShippingMethod::query()->where('zone_id',(int)$zone->id)->get();
            foreach ($methods as $method) {
                $settings=is_array($method->settings)?$method->settings:[];
                if (!empty($settings['fcpf_rc9']) && $method->is_enabled) return false;
            }
            return true;
        } catch (\Throwable $error) {
            return false;
        } finally {
            $this->release();
        }
    }
    /** Recover connector-owned rates left enabled after a killed PHP worker.
     * This runs only while holding the same cross-request advisory lock.
     * Merchant shipping methods are never changed. Current-request rates are
     * enabled explicitly after this recovery pass.
     */
    private function recover_stale_methods():void {
        if (!$this->locked || !class_exists('FluentCart\App\Models\ShippingZone') || !class_exists('FluentCart\App\Models\ShippingMethod')) return;
        try {
            $zone=\FluentCart\App\Models\ShippingZone::query()->where('name',self::ZONE)->first();
            if (!$zone || empty(((array)$zone->meta)['fcpf_rc9'])) return;
            $methods=\FluentCart\App\Models\ShippingMethod::query()->where('zone_id',(int)$zone->id)->get();
            foreach ($methods as $method) {
                $settings=is_array($method->settings)?$method->settings:[];
                if (empty($settings['fcpf_rc9']) || !$method->is_enabled) continue;
                $method->is_enabled=0;
                $method->save();
            }
        } catch (\Throwable $e) {
            FCPF_Logger::write('error','Unable to recover connector shipping methods',['subsystem'=>'shipping']);
        }
    }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory locks are connection-scoped atomic operations; cached results cannot acquire or release a lock.
    public function release():void { if(!$this->locked)return; foreach(array_unique($this->enabled) as $id){$m=\FluentCart\App\Models\ShippingMethod::query()->find((int)$id); if($m){$s=is_array($m->settings)?$m->settings:[];if(!empty($s['fcpf_rc9'])){$m->is_enabled=0;$m->save();}}} $this->enabled=[]; global $wpdb; if($wpdb) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',self::LOCK)); $this->locked=false; }
    private function shutdown():void { if($this->shutdown)return;$this->shutdown=true;register_shutdown_function([$this,'release']); }
    private function enable_ids(array $ids):void { if(!$this->locked)return; foreach(array_unique(array_filter(array_map('intval',$ids))) as $id){$m=\FluentCart\App\Models\ShippingMethod::query()->find($id);if(!$m)continue;$s=is_array($m->settings)?$m->settings:[];if(empty($s['fcpf_rc9']))continue;if(!$m->is_enabled){$m->is_enabled=1;$m->save();}$this->enabled[]=$id;} }
    private function clear_state(array &$fill,$cart):void { $old=(array)($cart->checkout_data[self::CART_KEY]??[]); $this->disable_ids((array)($old['method_ids']??[])); $fill['checkout_data'][self::CART_KEY]=[];$fill['checkout_data']['shipping_data']=['shipping_method_id'=>null,'shipping_charge'=>0];$fill['hook_changes']['shipping']=true; }
    private function disable_ids(array $ids):void { foreach(array_unique(array_filter(array_map('intval',$ids))) as $id){$m=\FluentCart\App\Models\ShippingMethod::query()->find($id);if(!$m)continue;$s=is_array($m->settings)?$m->settings:[];if(!empty($s['fcpf_rc9'])){$m->is_enabled=0;$m->save();}} }
    private function uses_shipping_address(array $form,array $request=[]):bool {
        $requestedCountry=strtoupper(sanitize_text_field((string)($request['country_code']??'')));
        $billingCountry=strtoupper(sanitize_text_field((string)($form['billing_country']??'')));
        $shippingCountry=strtoupper(sanitize_text_field((string)($form['shipping_country']??'')));

        // FluentCart's lightweight shipping refresh does not include ship_to_different.
        // When its requested destination clearly matches one of the two saved addresses,
        // treat that destination as authoritative. This is especially important when the
        // customer unchecks "Ship to a Different Address": the saved form may still say
        // yes for one refresh while FluentCart has already switched country/state back
        // to billing.
        if ($requestedCountry!=='') {
            if ($billingCountry!=='' && $shippingCountry!=='' && $billingCountry!==$shippingCountry) {
                if ($requestedCountry===$billingCountry) return false;
                if ($requestedCountry===$shippingCountry) return true;
            }
            if ($requestedCountry!==$billingCountry) {
                if ($shippingCountry===$requestedCountry) return true;
                if (!empty($form['shipping_address_1'])||!empty($form['shipping_city'])||!empty($form['shipping_postcode'])) return true;
            }
        }
        return (string)($form['ship_to_different']??'no')==='yes';
    }
    private function list_view_address(array $form,array $request):array {
        $useShipping=$this->uses_shipping_address($form,$request);$p=$useShipping?'shipping_':'billing_';
        $country=strtoupper((string)($request['country_code']??''));
        $state=strtoupper((string)($request['state']??''));
        if($country!=='')$form[$p.'country']=$country;
        if($state!=='')$form[$p.'state']=$state;
        // Force address() to use the destination selected for this refresh rather than
        // a stale saved ship_to_different value.
        $form['ship_to_different']=$useShipping?'yes':'no';
        return $this->address($form);
    }
    private function expected_region_restriction($result):bool {
        return is_wp_error($result) && $result->get_error_code()==='fcpf_shipping_region_unavailable';
    }
    private function expected_region_message(string $message):string {
        if (stripos($message,'ships to')===false || stripos($message,'outside of this region')===false) return '';
        // Do not expose untrusted Printful text as HTML; all output is escaped.
        return 'This product cannot be shipped to your selected country. Please change the delivery address or remove the unavailable product from your cart.';
    }
    private function mark_cart_unavailable($cart,array $address,string $message):void {
        $checkout=(array)$cart->checkout_data;$old=(array)($checkout[self::CART_KEY]??[]);
        $this->disable_ids((array)($old['method_ids']??[]));
        $checkout[self::CART_KEY]=['status'=>'unavailable','address'=>$address,'message'=>($message===self::mixed_cart_message()?self::mixed_cart_message():self::public_shipping_message($message)),'updated_at'=>time()];
        $checkout['shipping_data']=['shipping_method_id'=>null,'shipping_charge'=>0];
        $cart->checkout_data=$checkout;$cart->save();
    }
    private function clear_cart_state($cart):void {
        $checkout=(array)$cart->checkout_data;$old=(array)($checkout[self::CART_KEY]??[]);
        $this->disable_ids((array)($old['method_ids']??[]));
        $checkout[self::CART_KEY]=[];
        $checkout['shipping_data']=['shipping_method_id'=>null,'shipping_charge'=>0];
        $cart->checkout_data=$checkout;$cart->save();
    }
    private function address(array $form):array { $different=(string)($form['ship_to_different']??'no')==='yes';$p=$different?'shipping_':'billing_';$phone=sanitize_text_field((string)($form[$p.'phone']??''));if($phone===''&&$different)$phone=sanitize_text_field((string)($form['billing_phone']??''));return ['address1'=>sanitize_text_field((string)($form[$p.'address_1']??'')),'address2'=>sanitize_text_field((string)($form[$p.'address_2']??'')),'city'=>sanitize_text_field((string)($form[$p.'city']??'')),'state_code'=>strtoupper(sanitize_text_field((string)($form[$p.'state']??''))),'country_code'=>strtoupper(sanitize_text_field((string)($form[$p.'country']??''))),'zip'=>sanitize_text_field((string)($form[$p.'postcode']??'')),'phone'=>$phone]; }
    private function safe_destination(array $a):array { $zip=preg_replace('/[^A-Za-z0-9]/','',(string)($a['zip']??'')); return ['country_code'=>(string)($a['country_code']??''),'state_code'=>(string)($a['state_code']??''),'postal_prefix'=>substr($zip,0,3)]; }
    private function rate_address_ready(array $a):bool { if(empty($a['country_code']))return false;return !in_array($a['country_code'],['US','CA','AU'],true)||!empty($a['state_code']); }
    private function address_ready(array $a):bool { if(empty($a['country_code'])||empty($a['address1'])||empty($a['city'])||empty($a['zip']))return false;return !in_array($a['country_code'],['US','CA','AU'],true)||!empty($a['state_code']); }
    private function customer_label(string $name):string { $label=trim((string)preg_replace('/\bPrintful\b\s*[-–—:]?\s*/i','',$name)); if($label===''||strcasecmp($label,'shipping rate')===0)return 'Shipping'; return sanitize_text_field($label); }
    private function find_rate(array $rates,int $id):?array { foreach($rates as $r)if((int)($r['method_id']??0)===$id)return $r;return null; }
    public static function selection_for_order($order):array { $s=$order->getMeta('fcpf_shipping_selection',[]);return is_array($s)?$s:[]; }
}

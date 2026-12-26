<?php
if (!defined('ABSPATH')) { exit; }
/** Checkout-local carrier orchestration. Does not persist or enable shipping methods. */
final class FCPF_Shipping_Bridge_V3 {
    private static ?FCPF_Carrier_Registry_Adapter $adapter = null;
    private static array $providers = [];
    private static bool $activated = false;
    /** Validated shipping selection, scoped to this PHP checkout request and cart. */
    private static array $validatedSelection = [];

    public static function enabled(): bool {
        // Every merchant may enable or disable connector checkout shipping.
        return FCPF_Shipping::enabled();
    }
    public static function boot(): void {
        if (!self::enabled()) return;
        add_action('wp_loaded', [__CLASS__, 'activateForCheckout'], 5);
        add_action('template_redirect', [__CLASS__, 'activateForCheckout'], 0);
        add_action('rest_api_init', [__CLASS__, 'activateForCheckout'], 0);
        add_action('admin_init', [__CLASS__, 'activateForCheckout'], 0);
        add_filter('fluent_cart/checkout/validate_before_process', [__CLASS__, 'validateCheckout'], 1, 2);
        add_action('fluent_cart/order/after_items_calculated', [__CLASS__, 'captureOrderShipping'], 5, 1);
        add_action('shutdown', [__CLASS__, 'restore'], 0);
        add_filter('gettext', ['FCPF_Orchestrated_Carrier','translateEmptyShipping'], 20, 3);
    }
    public static function activateForCheckout(): void {
        if (self::$activated || !self::enabled() || (is_admin() && !wp_doing_ajax())) return;
        $managerClass = 'FluentCart\\App\\Modules\\Shipping\\Carriers\\Core\\CarrierManager';
        $cartClass = 'FluentCart\\App\\Helpers\\CartHelper';
        if (!class_exists($managerClass) || !class_exists($cartClass)) return;
        $cart = $cartClass::getCart();
        if (!$cart || !$cart->requireShipping()) return;
        $partition = FCPF_Shipping_Orchestrator::partition((array)$cart->cart_data, static function ($id) {
            return (bool) FCPF_Mapping::get($id);
        });
        if (!$partition['printful']) return; // Native-only carts are untouched.
        $manager = $managerClass::getInstance();
        $adapter = new FCPF_Carrier_Registry_Adapter($manager);
        $providers = $adapter->snapshot();
        if (!$providers) return; // FluentCart's carrier framework has not booted.
        $carrier = new FCPF_Orchestrated_Carrier();
        // Keep a registered manual carrier slot so FluentCart does not auto-inject zone rates.
        // Its checkout quote is empty; the orchestrator obtains merchant-only manual rates.
        if (!$adapter->replace(['manual' => new FCPF_Bridge_Manual_Suppressor(), 'printfluently' => $carrier])) return;
        self::$providers = $providers;
        self::$adapter = $adapter;
        self::$activated = true;
    }
    /** Fail closed if the carrier substitution failed or a native-only rate was submitted. */
    public static function validateCheckout($validation, $data) {
        if (is_wp_error($validation) || !self::enabled()) return $validation;
        $cartClass = 'FluentCart\\App\\Helpers\\CartHelper';
        if (!class_exists($cartClass)) return $validation;
        $cart = $cartClass::getCart();
        if (!$cart || !$cart->requireShipping()) return $validation;
        $partition = FCPF_Shipping_Orchestrator::partition((array)$cart->cart_data, static function ($id) {
            return (bool)FCPF_Mapping::get($id);
        });
        if (!$partition['printful']) return $validation;
        if (!self::$activated) self::activateForCheckout();
        if (!self::$activated) { FCPF_Logger::write('error','Combined shipping bridge unavailable during checkout validation',['subsystem'=>'shipping']); return new \WP_Error('fcpf_bridge_unavailable', 'Shipping is temporarily unavailable. Please refresh checkout.'); }
        $selected = (string)($data['shipping_method_id'] ?? $data['fc_selected_shipping_method'] ?? $data['fc_shipping_method']
            ?? $cart->checkout_data['shipping_data']['shipping_method_id'] ?? '');
        if (strpos($selected, 'printfluently:') !== 0) {
            return new \WP_Error('fcpf_bridge_invalid_selection', 'Please select a valid combined shipping option.');
        }
        $helper = 'FluentCart\\App\\Helpers\\AddressHelper';
        if (!class_exists($helper)) return new \WP_Error('fcpf_bridge_unavailable', 'Shipping validation is unavailable.');
        $address = (array)$cart->getShippingAddress();
        $rate = $helper::resolveSelectedRate(
            (string)($address['country'] ?? ''), (string)($address['state'] ?? ''),
            (array)$cart->cart_data, $selected, $address
        );
        $parts = is_array($rate) ? ($rate['components'] ?? null) : null;
        $supplier = is_array($parts) ? ($parts['printful'] ?? null) : null;
        $merchant = is_array($parts) ? ($parts['merchant'] ?? null) : null;
        if (!is_array($supplier) || !is_string($supplier['id'] ?? null) || $supplier['id'] === ''
            || ($partition['merchant'] && !is_array($merchant))
            || !isset($rate['cost'], $rate['currency']) || !is_int($rate['cost'])
            || $rate['cost'] < 0 || !preg_match('/^[A-Z]{3}$/', (string)$rate['currency'])) {
            return new \WP_Error('fcpf_bridge_service_missing', FCPF_Orchestrated_Carrier::shippingNotice() ?: 'Shipping service could not be verified. Please refresh checkout.');
        }
        if (!$rate || (string)($rate['carrier'] ?? '') !== 'printfluently') {
            return new \WP_Error('fcpf_bridge_invalid_selection', 'Shipping has changed. Please select a current option.');
        }
        // This filter executes before FluentCart creates an order or initiates payment.
        // Retain the exact rate validated here for draft-order capture in this request.
        $cartKey = (string)($cart->cart_hash ?? '');
        if ($cartKey !== '' && (string)($rate['id'] ?? '') === $selected) {
            self::$validatedSelection[$cartKey] = [
                'id' => $selected, 'rate' => $rate,
                'destination' => self::destinationKey($address)
            ];
        }
        return $validation;
    }
    /** Prevent a stale in-request quote being reused after the address changes. */
    private static function destinationKey(array $address): string {
        $field = static function (array $keys) use ($address): string {
            foreach ($keys as $key) {
                if (array_key_exists($key, $address)) {
                    return strtoupper(trim(preg_replace('/\s+/', ' ', (string)($address[$key] ?? ''))));
                }
            }
            return '';
        };
        return hash('sha256', serialize([
            $field(['country']), $field(['state']),
            preg_replace('/[^A-Z0-9]/', '', $field(['postcode', 'postal_code', 'zip'])),
            $field(['city']), $field(['address_1', 'address1']), $field(['address_2', 'address2'])
        ]));
    }
    /** Persist the selected supplier service at draft-order creation, before payment/holds. */
    public static function captureOrderShipping($event): void {
        $order = is_array($event) ? ($event['order'] ?? null) : null;
        $cart = is_array($event) ? ($event['cart'] ?? null) : null;
        if (!$order || !$cart || !self::enabled()) return;
        $partition = FCPF_Shipping_Orchestrator::partition((array)$cart->cart_data, static function ($id) {
            return (bool) FCPF_Mapping::get($id);
        });
        if (!$partition['printful']) return;
        if (!self::$activated) self::activateForCheckout();
        if (!self::$activated) self::abortCapture($order, 'carrier_unavailable');
        $checkout = (array)$cart->checkout_data;
        $config = (array)($order->config ?? []);
        $selected = (string)($config['shipping_method_id'] ?? $checkout['shipping_data']['shipping_method_id'] ?? '');
        if (strpos($selected, 'printfluently:') === 0) {
            $order->updateMeta('fcpf_bridge_shipping_origin', 'bridge_v3');
        }
        $address = (array)$cart->getShippingAddress();
        $helper = 'FluentCart\App\Helpers\AddressHelper';
        $cartKey = (string)($cart->cart_hash ?? '');
        $validated = $cartKey !== '' ? (self::$validatedSelection[$cartKey] ?? null) : null;
        // Reuse the checkout-validated quote rather than obtaining a new live
        // carrier quote after the draft is created. Never trust a different cart
        // or a different selected method.
        $rate = is_array($validated) && ($validated['id'] ?? '') === $selected
            && ($validated['destination'] ?? null) === self::destinationKey($address)
            ? ($validated['rate'] ?? null) : null;
        // The pre-payment validation is authoritative. Do not silently substitute
        // a fresh quotation after the draft is created; that could change service or cost.

        $components = is_array($rate) ? ($rate['components'] ?? null) : null;
        $supplier = is_array($components) ? ($components['printful'] ?? null) : null;
        $merchant = is_array($components) ? ($components['merchant'] ?? null) : null;
        if (!is_array($supplier) || !is_string($supplier['id'] ?? null) || $supplier['id'] === ''
            || (string)($rate['id'] ?? '') !== $selected || (string)($rate['carrier'] ?? '') !== 'printfluently'
            || ($partition['merchant'] && !is_array($merchant))
            || !isset($rate['cost'], $rate['currency']) || !is_int($rate['cost'])
            || $rate['cost'] < 0 || !preg_match('/^[A-Z]{3}$/', (string)$rate['currency'])) {
            self::abortCapture($order, 'invalid_selection');
        }
        $selection = [
            'source' => 'bridge_v3',
            'rate_id' => $supplier['id'],
            'combined_rate_id' => $selected,
            'printful_cost' => (int)($supplier['cost'] ?? 0),
            'merchant' => $merchant ? [
                'carrier' => (string)($merchant['carrier'] ?? ''),
                'rate_id' => (string)($merchant['id'] ?? ''),
                'provider_rate_id' => (string)($merchant['provider_rate_id'] ?? ''),
                'cost' => (int)($merchant['cost'] ?? 0),
            ] : null,
            'combined_cost' => (int)($rate['cost'] ?? 0),
            'currency' => (string)($rate['currency'] ?? ''),
            'destination' => [
                'country' => strtoupper((string)($address['country'] ?? '')),
                'state' => strtoupper((string)($address['state'] ?? '')),
                'postcode' => strtoupper(preg_replace('/\s+/', '', (string)($address['postcode'] ?? $address['postal_code'] ?? $address['zip'] ?? ''))),
                'city' => strtoupper(trim((string)($address['city'] ?? ''))),
                'address1' => strtoupper(trim(preg_replace('/\s+/', ' ', (string)($address['address_1'] ?? $address['address1'] ?? '')))),
                'address2' => strtoupper(trim(preg_replace('/\s+/', ' ', (string)($address['address_2'] ?? $address['address2'] ?? '')))),
            ],
        ];
        try {
            if (!method_exists($order, 'updateMeta') || !method_exists($order, 'getMeta')) self::abortCapture($order, 'metadata_api_missing');
            $order->updateMeta('fcpf_shipping_selection', $selection);
            $persisted = $order->getMeta('fcpf_shipping_selection', []);
            if (!is_array($persisted) || $persisted !== $selection) self::abortCapture($order, 'metadata_readback_failed');
            if (method_exists($order, 'deleteMeta')) $order->deleteMeta('fcpf_bridge_shipping_capture_error');
        } catch (\Throwable $e) {
            self::abortCapture($order, 'metadata_write_failed');
        }
    }
    /** Called before FluentCart finalizeOrder() invokes a payment gateway. */
    private static function abortCapture($order, string $reason): void {
        try {
            if ($order && method_exists($order, 'updateMeta')) $order->updateMeta('fcpf_bridge_shipping_capture_error', $reason);
            if ($order && method_exists($order, 'updateMeta')) $order->updateMeta('fcpf_bridge_shipping_origin', 'bridge_v3');
            if (class_exists('FCPF_Logger')) FCPF_Logger::write('error', 'Shipping selection capture failed before payment', [
                'subsystem' => 'shipping', 'order_id' => (int)($order->id ?? 0), 'reason' => $reason
            ]);
        } catch (\Throwable $ignored) {}
        // This hook is synchronous in FluentCart Free 2.3.3: after draft creation,
        // before finalizeOrder() and the gateway. The JSON response terminates checkout.
        wp_send_json(['status' => 'failed', 'message' => 'Shipping could not be confirmed. Please refresh checkout and try again.'], 422);
        exit;
    }
    public static function providers(): array { return self::$providers; }
    public static function restore(): void {
        if (self::$adapter) self::$adapter->restore();
        self::$adapter = null;
        self::$providers = [];
        self::$validatedSelection = [];
        self::$activated = false;
    }
}

/** No persisted settings: this carrier exists only in a scoped checkout. */
final class FCPF_Orchestrated_Carrier_Settings extends \FluentCart\App\Modules\Shipping\Carriers\Core\BaseCarrierSettings {
    public function getDefaults(): array { return ['is_active' => 'yes']; }
    public function get($key = '') { return $key === '' ? $this->getDefaults() : ($key === 'is_active' ? 'yes' : null); }
}

final class FCPF_Orchestrated_Carrier extends \FluentCart\App\Modules\Shipping\Carriers\Core\AbstractShippingCarrier {
    private static array $quotes = [];
    private static string $shippingNotice = '';
    private static array $notices = [];
    public static function shippingNotice(): string { return self::$shippingNotice; }
    public static function translateEmptyShipping($translated, $original, $domain) {
        if ($domain === 'fluent-cart' && self::$shippingNotice !== '' && in_array($original, ['No shipping methods available for this address.', 'No shipping options available for the provided address'], true)) return self::$shippingNotice;
        return $translated;
    }
    private static function explainFailure(array $items, string $country, $error): string {
        $names = []; $usOnly = true; $budget = 4;
        foreach ($items as $item) {
            $map = FCPF_Mapping::get((int)($item['object_id'] ?? $item['variation_id'] ?? 0));
            $variant = (int)($map['catalog_variant_id'] ?? 0);
            if (!$variant) continue;
            $meta = get_transient('fcpf_catalog_info_'.$variant);
            $product = (int)($meta['catalog_product_id'] ?? 0);
            if (!$product) {
                $product = (int)get_transient('fcpf_region_variant_'.$variant);
                if (!$product && $budget > 0 && !FCPF_API::catalog_wait()) {
                    --$budget; $r = FCPF_API::get('products/variant/'.$variant);
                    if (!is_wp_error($r)) { $product = (int)($r['result']['product']['id'] ?? 0); if ($product) set_transient('fcpf_region_variant_'.$variant,$product,DAY_IN_SECONDS); }
                }
            }
            if (!$product) continue;
            $countries = get_transient('fcpf_region_countries_'.$product);
            if (!is_array($countries) && $budget > 0 && !FCPF_API::catalog_wait()) {
                --$budget; $r = FCPF_API::get('v2/catalog-products/'.$product.'/shipping-countries');
                if (!is_wp_error($r) && !empty($r['data']) && is_array($r['data'])) {
                    $codes = []; foreach ($r['data'] as $row) { $code = is_array($row) ? ($row['code'] ?? '') : ''; if (!is_string($code) || !preg_match('/^[A-Z]{2}$/D',$code)) { $codes = []; break; } $codes[] = $code; }
                    if ($codes) { $countries = array_values(array_unique($codes)); set_transient('fcpf_region_countries_'.$product,$countries,6*HOUR_IN_SECONDS); }
                }
            }
            if (is_array($countries) && $countries && !in_array($country,$countries,true)) {
                $name = sanitize_text_field((string)($item['title'] ?? $item['product_title'] ?? ''));
                $names[] = $name ?: __('An item in your cart','syncfluently');
                $usOnly = $usOnly && $countries === ['US'];
            }
        }
        if ($names) {
            if ($usOnly) {
                /* translators: %s: names of products restricted to US delivery. */
                $message = __('%s: delivery is available only within the United States. Please change your delivery address or remove the affected items.', 'syncfluently');
            } else {
                /* translators: %s: names of products unavailable in the selected country. */
                $message = __('%s: delivery is unavailable in your selected country. Please change your delivery address or remove the affected items.', 'syncfluently');
            }
            return sprintf($message, implode(', ', array_unique($names)));
        }
        if (is_wp_error($error) && $error->get_error_code() === 'fcpf_shipping_region_unavailable') return __('One or more items cannot be delivered to your selected country. Please change your delivery address or remove the affected items.','syncfluently');
        if (is_wp_error($error) && stripos($error->get_error_message(),'out of stock') !== false) return __('One or more items are currently unavailable for this delivery address. Please adjust your cart or contact the store.','syncfluently');
        return '';
    }
    public function __construct() { parent::__construct(new FCPF_Orchestrated_Carrier_Settings()); }
    public function meta(): array { return ['slug' => 'printfluently', 'name' => 'SyncFluently Combined Shipping', 'supports' => ['rates']]; }
    public function fields(): array { return []; }
    public function isEnabled(): bool { return true; }
    private static function destinationFromArgs(array $args): array {
        $cartClass = 'FluentCart\\App\\Helpers\\CartHelper';
        $saved = [];
        if (class_exists($cartClass)) {
            $cart = $cartClass::getCart();
            if ($cart && method_exists($cart, 'getShippingAddress')) {
                $saved = (array)$cart->getShippingAddress();
            }
        }
        $country = strtoupper(trim((string)(array_key_exists('country', $args) ? $args['country'] : ($saved['country'] ?? ''))));
        $savedCountry = strtoupper(trim((string)($saved['country'] ?? '')));
        // Never borrow an address from another destination country.
        if ($savedCountry !== '' && $savedCountry !== $country) $saved = [];
        $field = static function (array $keys) use ($args, $saved): string {
            foreach ($keys as $key) {
                if (array_key_exists($key, $args)) return trim((string)($args[$key] ?? ''));
            }
            foreach ($keys as $key) {
                if (isset($saved[$key]) && trim((string)$saved[$key]) !== '') return trim((string)$saved[$key]);
            }
            return '';
        };
        return [
            'country_code' => $country,
            'state_code' => strtoupper($field(['state', 'state_code'])),
            'zip' => $field(['postcode', 'postal_code', 'zip']),
            'city' => $field(['city']),
            'address1' => $field(['address_1', 'address1']),
            'address2' => $field(['address_2', 'address2']),
            'phone' => $field(['phone']),
        ];
    }
    /** Resolve a region using FluentCart's own localization data, not a static list. */
    private static function normalizeRateRegion(array $destination): ?array {
        $country = strtoupper(trim((string)($destination['country_code'] ?? '')));
        if (!preg_match('/^[A-Z]{2}$/', $country)) return null;
        if (!in_array($country, ['US', 'CA', 'AU'], true)) return $destination;
        $state = trim((string)($destination['state_code'] ?? ''));
        if ($state === '') return null;
        $localization = 'FluentCart\App\Services\Localization\LocalizationManager';
        if (!class_exists($localization)) return null;
        $options = $localization::getInstance()->statesOptions($country);
        if (!is_array($options) || !$options) return null;
        foreach ($options as $option) {
            if (!is_array($option)) continue;
            $code = trim((string)($option['value'] ?? ''));
            $name = trim((string)($option['label'] ?? $option['name'] ?? ''));
            if ($code === '') continue;
            if (strcasecmp($state, $code) === 0 || ($name !== '' && strcasecmp($state, $name) === 0)) {
                $destination['state_code'] = strtoupper($code);
                return $destination;
            }
        }
        return null;
    }
    public function getRates(array $args): array {
        self::$shippingNotice = '';
        $items = isset($args['items']) && is_array($args['items']) ? $args['items'] : [];
        $partition = FCPF_Shipping_Orchestrator::partition($items, static function ($id) { return (bool)FCPF_Mapping::get($id); });
        if (!$partition['printful']) return []; // Never quote an unrelated parcel.
        $currency = strtoupper((string)($args['currency'] ?? ''));
        $baseCurrency = strtoupper((string)($args['base_currency'] ?? $currency));
        // The current Printful quote engine uses the store currency, not an arbitrary quote currency.
        if (!preg_match('/^[A-Z]{3}$/', $currency) || $currency !== $baseCurrency) return [];
        $country = strtoupper((string)($args['country'] ?? ''));
        if (!preg_match('/^[A-Z]{2}$/', $country)) return [];
        // FluentCart may request a preliminary quote without a destination, then
        // re-quote during place-order with the saved billing/shipping address.
        // Normalize both paths using the same address source and field names.
        $destination = self::destinationFromArgs($args);
        // Incomplete region codes are normal during address entry; do not query Printful.
        $destination = self::normalizeRateRegion($destination);
        if ($destination === null) return [];
        $key = hash('sha256', serialize([$partition, $destination, $currency]));
        // Only cart identity + postal destination determine the *selection ID*.
        // Contact details, address formatting and transient cart price/tax fields
        // must not invalidate a previously selected service at place-order.
        $identity = [];
        foreach (['printful', 'merchant'] as $group) {
            foreach ($partition[$group] as $item) {
                $identity[] = [
                    $group, (string)($item['object_id'] ?? $item['variation_id'] ?? ''),
                    max(1, (int)($item['quantity'] ?? 1)),
                ];
            }
        }
        sort($identity);
        $fingerprint = hash('sha256', serialize([
            $identity, $currency, $destination['country_code'],
            $destination['state_code'], strtoupper(preg_replace('/\s+/', '', $destination['zip'])),
            strtoupper(trim($destination['city'])),
        ]));
        if (isset(self::$quotes[$key])) { self::$shippingNotice = self::$notices[$key] ?? ''; return self::$quotes[$key]; }
        $supplier = FCPF_Shipping::instance()->quoteForCarrier($partition['printful'], $destination);
        if (is_wp_error($supplier) || !is_array($supplier) || !$supplier) {
            // Only investigate a rejected live quote, never change successful rates.
            $status = is_wp_error($supplier) ? (int)($supplier->get_error_data()['status'] ?? 0) : 0;
            if ($status === 400 || (is_array($supplier) && !$supplier)) self::$shippingNotice = self::explainFailure($partition['printful'], $country, $supplier);
            if (count(self::$quotes) >= 20) { self::$quotes = []; self::$notices = []; }
            self::$notices[$key] = self::$shippingNotice;
            return self::$quotes[$key] = [];
        }
        $printful = [];
        foreach ($supplier as $rate) {
            if (!is_array($rate) || !isset($rate['id'], $rate['rate'], $rate['name'])) continue;
            if (strtoupper((string)($rate['currency'] ?? '')) !== $currency) continue;
            $amount = (string)$rate['rate'];
            if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) continue;
            [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
            if (strlen($whole) > 12) continue;
            $cents = ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
            $printful[] = ['id'=>(string)$rate['id'], 'title'=>(string)$rate['name'], 'service_name'=>(string)($rate['service_name'] ?? $rate['name']), 'description'=>(string)($rate['description'] ?? ''), 'cost'=>$cents, 'currency'=>$currency];
        }
        $merchant = [];
        if ($partition['merchant']) {
            $merchantArgs = $args;
            $merchantArgs['items'] = $partition['merchant'];
            // Invoke providers directly: never recurse into FluentCart's aggregate rate collector.
            $providers = FCPF_Shipping_Bridge_V3::providers();
            $merchant = FCPF_Shipping_Provider_Collector::quote($merchantArgs, $providers);
            if (!$merchant && FCPF_Shipping_Provider_Collector::merchantShippingUnconfigured($providers)) {
                // Explicit zero component keeps checkout validation and order metadata consistent.
                $merchant = [['id'=>'unconfigured', 'carrier'=>'unconfigured', 'title'=>'', 'cost'=>0, 'currency'=>$currency]];
            }
        }
        $combined = FCPF_Shipping_Orchestrator::combine(
            $printful, $merchant, true, (bool)$partition['merchant'], $currency, $fingerprint
        );
        if (count(self::$quotes) >= 20) { self::$quotes = []; self::$notices = []; }
        self::$quotes[$key] = $combined;
        return $combined;
    }
}

/** Suppress FluentCart's manual fallback while mixed-cart rates are composed. */
final class FCPF_Bridge_Manual_Suppressor extends \FluentCart\App\Modules\Shipping\Carriers\Core\AbstractShippingCarrier {
    public function __construct() { parent::__construct(new FCPF_Orchestrated_Carrier_Settings()); }
    public function meta(): array { return ['slug'=>'manual','name'=>'Manual shipping (orchestrated)','supports'=>['rates']]; }
    public function fields(): array { return []; }
    public function getRates(array $args): array { return []; }
}

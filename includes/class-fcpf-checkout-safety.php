<?php
if (!defined('ABSPATH')) exit;

/** Protect existing connector orders and carts even when fulfillment cannot boot. */
final class FCPF_Checkout_Safety {
    private static bool $ready = false;
    public static function boot(): void {
        add_filter('fluent_cart/checkout/validate_before_process', [__CLASS__, 'validate'], -10, 2);
    }
    public static function ready(): void { self::$ready = true; }
    public static function legacy_design(array $data): bool {
        foreach (['fcpf_manual_personalization', 'fcpf_studio_109', 'fcpf_studio_checkout_test'] as $key) {
            if (!empty($data[$key])) return true;
        }
        return false;
    }
    public static function validate($validation, $data) {
        if (is_wp_error($validation) || !class_exists('FluentCart\\App\\Helpers\\CartHelper')) return $validation;
        $cart = \FluentCart\App\Helpers\CartHelper::getCart();
        if (!$cart) return $validation;
        if (($cart->cart_group ?? '') === 'fcpf_personalized_test') {
            return new WP_Error('fcpf_cart_review', 'A customized item is no longer available. Remove it and try again.');
        }
        return self::validate_items($validation, (array)$cart->cart_data);
    }
    public static function validate_items($validation, array $items) {
        if (is_wp_error($validation)) return $validation;
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            if (self::legacy_design((array)($item['other_info'] ?? []))) {
                return new WP_Error('fcpf_cart_review', 'A customized item is no longer available. Remove it and try again.');
            }
            if (strtolower((string)($item['fulfillment_type'] ?? '')) !== 'physical') continue;
            $vid = (int)($item['object_id'] ?? $item['variation_id'] ?? 0);
            $pid = (int)($item['post_id'] ?? $item['product_id'] ?? 0);
            $map = $vid ? FCPF_Mapping::get($vid) : null;
            $owned = $map || ($pid && (int)get_post_meta($pid, '_fcpf_printful_product_id', true) > 0);
            if (!$owned) continue;
            if (!self::$ready || !FCPF_OAuth::is_connected() || !$map ||
                (int)($map['catalog_variant_id']??0)<=0 || (int)($map['sync_variant_id']??0)<=0 ||
                ($pid && !empty($map['fc_product_id']) && (int)$map['fc_product_id'] !== $pid)) {
                return new WP_Error('fcpf_checkout_unavailable', 'Shipping is temporarily unavailable for an item in your cart. Please contact the store.');
            }
        }
        return $validation;
    }
}

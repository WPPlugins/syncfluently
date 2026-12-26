<?php
if (!defined('ABSPATH')) { exit; }
/**
 * Read-only merchant-parcel carrier quotation for the future checkout adapter.
 * Never invokes FluentCart's aggregate rate collector (which could recurse).
 * The caller MUST pass merchant-only physical cart items, not the whole cart.
 * No DB shipping records, options, or provider configuration are mutated.
 */
final class FCPF_Shipping_Provider_Collector {
    private static bool $quoting = false;

    /** Only allow a zero merchant component when no merchant shipping is configured.
     * Unknown configuration or provider failures must never waive shipping charges.
     */
    public static function merchantShippingUnconfigured(array $providers): bool {
        try {
            foreach ($providers as $slug => $provider) {
                if (in_array(strtolower((string)$slug), ['manual', 'printfluently'], true)) continue;
                if (!is_object($provider) || !method_exists($provider, 'isEnabled') || $provider->isEnabled()) return false;
            }
            $zoneClass = 'FluentCart\\App\\Models\\ShippingZone';
            $methodClass = 'FluentCart\\App\\Models\\ShippingMethod';
            $classClass = 'FluentCart\\App\\Models\\ShippingClass';
            if (!class_exists($zoneClass) || !class_exists($methodClass) || !class_exists($classClass)) return false;
            // Empty zones and zero-cost classes do not supply a merchant rate.
            // Any real configured method (even disabled or outside the destination)
            // prevents the fallback; do not override deliberate merchant restrictions.
            foreach ($classClass::query()->get() as $class) {
                if ((float)$class->cost != 0.0) return false;
            }
            $zones = [];
            foreach ($zoneClass::query()->get() as $zone) $zones[(int)$zone->id] = $zone;
            foreach ($methodClass::query()->get() as $method) {
                $zone = $zones[(int)$method->zone_id] ?? null;
                if (!self::isLegacyBridgeMethod($method->settings, $zone)) return false;
            }
            // An empty zone is not a rate or an explicit exclusion by itself.
            // No merchant methods exist at this point.
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function isLegacyBridgeMethod($settings, $zone): bool {
        return !empty(((array)$settings)['fcpf_rc9']) && is_object($zone)
            && (string)$zone->name === 'FCPF RC9 Shipping Bridge';
    }

    /**
     * @param array $args CarrierContract-compatible destination, items, currency.
     * @param array $providers slug => CarrierContract-like object; supplied by adapter.
     * @return array Normalized rates in integer minor units, with provider slug.
     */
    public static function quote(array $args, array $providers): array {
        if (self::$quoting) return []; // fail closed on nested provider calls
        $currency = strtoupper(trim((string)($args['currency'] ?? '')));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) return [];
        if (empty($args['items']) || !is_array($args['items'])) return [];
        $physical = array_values(array_filter($args['items'], static function ($item) {
            return is_array($item) && strtolower((string)($item['fulfillment_type'] ?? '')) === 'physical';
        }));
        if (!$physical || count($physical) !== count($args['items'])) return [];
        $args['items'] = $physical;
        // Direct merchant-only quotations cannot use FluentCart's deferred-source
        // fetch cycle: request immediate rates or fail closed (never free shipping).
        $args['defer_sources'] = false;
        $args['reuse_quote'] = false;
        $results = [];
        $seen = [];
        $maxRates = 100;
        self::$quoting = true;
        try {
            foreach ($providers as $slug => $provider) {
                $slug = strtolower((string)$slug);
                if ($slug === 'printfluently' || !preg_match('/^[a-z0-9_-]+$/', $slug)) continue;
                if (!is_object($provider) || !method_exists($provider, 'getRates') || !method_exists($provider, 'isEnabled')) continue;
                try {
                    if (!$provider->isEnabled()) continue;
                    $quoted = $provider->getRates($args);
                } catch (\Throwable $e) {
                    // One failed provider cannot turn a missing rate into free shipping.
                    continue;
                }
                if (!is_array($quoted)) continue;
                foreach ($quoted as $rate) {
                    if (!is_array($rate)) continue;
                    // Never treat a connector-owned legacy quote as a merchant charge.
                    if ($slug === 'manual' && !empty(((array)($rate['settings'] ?? []))['fcpf_rc9'])) continue;
                    $id = $rate['id'] ?? null;
                    $cost = $rate['cost'] ?? null;
                    $title = $rate['title'] ?? null;
                    $rateCurrency = strtoupper(trim((string)($rate['currency'] ?? '')));
                    if (!is_scalar($id) || (string)$id === '' || !is_int($cost) || $cost < 0 || !is_string($title) || $rateCurrency !== $currency) continue;
                    // Reject foreign-carrier claims and IDs reused by another provider.
                    if (isset($rate['carrier']) && (string)$rate['carrier'] !== $slug) continue;
                    // Respect carrier-provided state restrictions, as FluentCart does when displaying rates.
                    $states = $rate['states'] ?? [];
                    if (!is_array($states)) continue;
                    $destinationState = strtoupper(trim((string)($args['state'] ?? '')));
                    $restricted = array_values(array_filter(array_map(static function ($state) {
                        return is_scalar($state) ? strtoupper(trim((string)$state)) : '';
                    }, $states)));
                    if ($restricted && !in_array($destinationState, $restricted, true)) continue;
                    // Keep the provider's original ID for downstream carrier validation.
                    // Some providers already namespace IDs (e.g. shippo:rate123).
                    $key = $slug . ':' . (string)$id;
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;
                    if (count($results) >= $maxRates) return []; // fail closed, never quote an incomplete provider list
                    $results[] = [
                        'id' => $key,
                        'provider_rate_id' => (string)($rate['provider_rate_id'] ?? $id),
                        'source_rate_id' => (string)$id,
                        'carrier' => $slug,
                        'title' => $title,
                        'cost' => $cost,
                        'currency' => $currency,
                    ];
                }
            }
        } finally {
            self::$quoting = false;
        }
        return $results;
    }
}

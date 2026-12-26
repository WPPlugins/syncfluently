<?php
if (!defined('ABSPATH')) { exit; }
/**
 * Per-request, side-effect-free shipping quote composition.
 * This deliberately does not call FluentCart's aggregate rate collector: doing
 * so from a carrier would recurse. The carrier adapter must supply rates quoted
 * directly against the merchant-only parcel by the respective providers.
 * No WordPress options, shipping zones, or ShippingMethod rows are modified.
 */
final class FCPF_Shipping_Orchestrator {
    /** Split physical items by verified Printful mapping. Virtual items never ship. */
    public static function partition(array $items, callable $isMapped): array {
        $result = ['printful' => [], 'merchant' => []];
        foreach ($items as $item) {
            if (!is_array($item) || strtolower((string)($item['fulfillment_type'] ?? '')) !== 'physical') continue;
            $id = (int)($item['object_id'] ?? $item['variation_id'] ?? 0);
            $result[$id > 0 && $isMapped($id) ? 'printful' : 'merchant'][] = $item;
        }
        return $result;
    }
    /**
     * Build all valid combinations in the same currency, without mutating sources.
     * An empty provider result for a required parcel fails closed.
     * The returned ID is a nonnumeric carrier ID and scoped to the quote fingerprint.
     */
    public static function combine(array $printful, array $merchant, bool $needsPrintful, bool $needsMerchant, string $currency, string $fingerprint): array {
        $currency = strtoupper(trim($currency));
        if (!preg_match('/^[A-Z]{3}$/', $currency) || $fingerprint === '') return [];
        if (($needsPrintful && !$printful) || ($needsMerchant && !$merchant)) return [];
        if (!$needsPrintful && !$needsMerchant) return [];
        $left = $needsPrintful ? $printful : [['id'=>'none','title'=>'','cost'=>0,'currency'=>$currency]];
        $right = $needsMerchant ? $merchant : [['id'=>'none','title'=>'','cost'=>0,'currency'=>$currency]];
        // Bound cartesian expansion: third-party carriers can return hundreds of services.
        // Never silently truncate choices: a quote too large fails closed.
        if (count($left) > 100 || count($right) > 100 || count($left) * count($right) > 400) return [];
        $result = [];
        $seen = [];
        foreach ($left as $p) foreach ($right as $m) {
            if (!is_array($p) || !is_array($m) || !self::valid($p,$currency) || !self::valid($m,$currency)) continue;
            $pCost=(int)$p['cost']; $mCost=(int)$m['cost'];
            if ($pCost > PHP_INT_MAX - $mCost) continue;
            $id='printfluently:'.substr(hash('sha256', $fingerprint.'|'.(string)$p['id'].'|'.(string)($m['carrier']??'').'|'.(string)$m['id']),0,32);
            if (isset($seen[$id])) continue;
            $seen[$id] = true;
            $pTitle = trim((string)$p['title']);
            $mTitle = trim((string)$m['title']);
            $pEstimate = trim((string)($p['description'] ?? ''));
            $mEstimate = trim((string)($m['description'] ?? ''));
            // An explicitly enabled unconditional free rate waives the entire mixed-cart shipping charge.
            // Both shipment components must still have valid rates before offering it.
            $wholeCartFree = $needsPrintful && $needsMerchant && $pCost === 0 && (string)$p['id'] === 'FCPF_FREE';
            $title = $needsPrintful ? $pTitle : $mTitle;
            if ($wholeCartFree) {
                $mCost = 0;
                if (isset($freeAdded)) continue;
                $freeAdded = true;
            }
            $result[] = [
                'id'=>$id, 'carrier'=>'printfluently',
                'title'=>$title,
                'description'=>'',
                'cost'=>$pCost+$mCost, 'currency'=>$currency, 'states'=>[],
                'provider_rate_id'=>$id,
                'components'=>[
                    'printful'=>$needsPrintful ? ['id'=>(string)$p['id'],'cost'=>$pCost,'service_name'=>(string)($p['service_name']??$p['title']),'description'=>$pEstimate] : null,
                    'merchant'=>$needsMerchant ? ['id'=>(string)($m['source_rate_id']??$m['id']),'cost'=>$mCost,'carrier'=>(string)($m['carrier']??'manual'),'provider_rate_id'=>(string)($m['provider_rate_id']??$m['id'])] : null,
                ],
            ];
        }
        usort($result, static function($a,$b){return ($a['cost'] <=> $b['cost']) ?: strcmp($a['id'], $b['id']);});
        return $result;
    }
    private static function valid(array $rate,string $currency): bool {
        return isset($rate['id'],$rate['title'],$rate['cost'],$rate['currency'])
            && is_scalar($rate['id']) && (string)$rate['id'] !== ''
            && is_string($rate['title'])
            && is_int($rate['cost']) && $rate['cost'] >= 0
            && strtoupper((string)$rate['currency']) === $currency;
    }
}

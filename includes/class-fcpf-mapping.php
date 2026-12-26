<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_Mapping {
    public const OPTION='fcpf_fresh_variant_map';
    public static function all():array { return (array)get_option(self::OPTION,[]); }
    public static function get(int $variationId):?array { $all=self::all(); return isset($all[$variationId])&&is_array($all[$variationId])?$all[$variationId]:null; }
    public static function diagnose(array $item):array {
        $object=(int)($item['object_id']??0); $variation=(int)($item['variation_id']??0); $product=(int)($item['post_id']??$item['product_id']??0); $all=self::all();
        return ['object_id'=>$object,'product_id'=>$product,'variation_id'=>$variation,'mapping_key_exists'=>array_key_exists($object,$all)?'yes':'no','map'=>$object&&isset($all[$object])?(array)$all[$object]:[]];
    }
}

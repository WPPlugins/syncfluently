<?php
if (!defined('ABSPATH')) { exit; }

class FCPF_Products {
    private static $instance;
    const MAP_OPTION = 'fcpf_fresh_variant_map';

    public static function instance(): self { return self::$instance ?: (self::$instance = new self()); }
    private function __construct() {
        add_action('fluent_cart/product/after_product_content', [__CLASS__, 'render_size_guide'], 20, 1);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_size_guide_assets']);
        add_action('rest_api_init', [__CLASS__, 'register_size_guide_route']);
        add_filter('do_shortcode_tag', [__CLASS__, 'embedded_size_guide'], 10, 3);
        add_filter('render_block', [__CLASS__, 'product_block_assets'], 10, 2);
    }

    private static function public_product(int $id): ?WP_Post {
        $product = $id > 0 ? get_post($id) : null;
        return $product && $product->post_type === 'fluent-products' && $product->post_status === 'publish' && !post_password_required($product) ? $product : null;
    }

    // Extend the native embedded shortcode, including copies made before this release.
    public static function embedded_size_guide($output, $tag, $atts) {
        if (is_string($tag) && strpos($tag,'fluent_cart_')===0 && is_string($output) && (strpos($tag,'product')!==false || strpos($tag,'shop')!==false)) self::load_size_guide_assets();
        if ($tag !== 'fluent_cart_single_product' || !is_array($atts) || !is_string($output)) { return $output; }
        $id = absint($atts['productid'] ?? $atts['productId'] ?? $atts['product_id'] ?? $atts['id'] ?? 0);
        if (!self::public_product($id) || strpos($output, 'data-fluent-cart-product-pricing-section') === false) { return $output; }
        ob_start();
        self::render_size_guide($id);
        $guide = (string)ob_get_clean();
        if ($guide === '') { return $output; }
        return '<div data-fcpf-embedded-product="'.esc_attr((string)$id).'">'.$output.$guide.'</div>';
    }

    public static function maps(): array { return (array)get_option(self::MAP_OPTION, []); }


    /**
     * Fetch and store Printful's canonical v1 catalog size guide for an imported product.
     * No synthetic/fallback measurements are created: if Printful has no valid guide,
     * the storefront remains unchanged.
     */
    private static function sync_size_guide(int $fcProductId, int $catalogProductId): void {
        if ($fcProductId <= 0 || $catalogProductId <= 0) { return; }
        $response = FCPF_API::get('products/' . $catalogProductId . '/sizes', ['unit' => 'inches,cm'], [
            'log_context' => ['subsystem'=>'products','action'=>'size_guide','catalog_product_id'=>$catalogProductId],
            'optional_not_found' => true,
        ]);
        if (is_wp_error($response)) { return; }
        if ((int)($response['code'] ?? 200) === 404) {
            delete_post_meta($fcProductId, '_fcpf_size_guide');
            delete_post_meta($fcProductId, '_fcpf_size_guide_product_id');
            return;
        }
        $result = is_array($response['result'] ?? null) ? $response['result'] : [];
        $tables = array_values(array_filter((array)($result['size_tables'] ?? []), 'is_array'));
        if (!$tables) {
            delete_post_meta($fcProductId, '_fcpf_size_guide');
            delete_post_meta($fcProductId, '_fcpf_size_guide_product_id');
            return;
        }
        $allowedTypes = ['measure_yourself','product_measure','international'];
        $cleanTables = [];
        foreach ($tables as $table) {
            $type = sanitize_key((string)($table['type'] ?? ''));
            if (!in_array($type, $allowedTypes, true)) { continue; }
            $measurements = [];
            foreach ((array)($table['measurements'] ?? []) as $measurement) {
                if (!is_array($measurement)) { continue; }
                $values = [];
                foreach ((array)($measurement['values'] ?? []) as $value) {
                    if (!is_array($value)) { continue; }
                    $row = ['size'=>sanitize_text_field((string)($value['size'] ?? ''))];
                    foreach (['value','min_value','max_value'] as $key) {
                        if (isset($value[$key]) && $value[$key] !== '') { $row[$key] = sanitize_text_field((string)$value[$key]); }
                    }
                    if ($row['size'] !== '') { $values[] = $row; }
                }
                if ($values) { $measurements[] = ['type_label'=>sanitize_text_field((string)($measurement['type_label'] ?? 'Measurement')), 'values'=>$values]; }
            }
            if (!$measurements) { continue; }
            $image = esc_url_raw((string)($table['image_url'] ?? ''));
            if ($image && !self::is_printful_asset_url($image)) { $image = ''; }
            $cleanTables[] = [
                'type'=>$type,
                'unit'=>sanitize_key((string)($table['unit'] ?? '')),
                'description'=>wp_kses_post((string)($table['description'] ?? '')),
                'image_url'=>$image,
                'image_description'=>wp_kses_post((string)($table['image_description'] ?? '')),
                'measurements'=>$measurements,
            ];
        }
        if (!$cleanTables) {
            delete_post_meta($fcProductId, '_fcpf_size_guide');
            delete_post_meta($fcProductId, '_fcpf_size_guide_product_id');
            return;
        }
        update_post_meta($fcProductId, '_fcpf_size_guide', [
            'product_id'=>$catalogProductId,
            'available_sizes'=>array_values(array_filter(array_map('sanitize_text_field',(array)($result['available_sizes'] ?? [])))),
            'size_tables'=>$cleanTables,
            'updated_at'=>time(),
        ]);
        update_post_meta($fcProductId, '_fcpf_size_guide_product_id', $catalogProductId);
    }

    private static function is_printful_asset_url(string $url): bool {
        if (strtolower((string)wp_parse_url($url, PHP_URL_SCHEME))!=='https' || !wp_http_validate_url($url)) { return false; }
        $host = strtolower((string)wp_parse_url($url, PHP_URL_HOST));
        return $host === 'printful.com' || str_ends_with($host, '.printful.com');
    }

    public static function enqueue_size_guide_assets(): void {
        if (is_admin()) return;
        $post=get_queried_object();
        $content=$post instanceof WP_Post ? $post->post_content : '';
        $shop=class_exists('FluentCart\\App\\Helpers\\Helper')?(int)\FluentCart\App\Helpers\Helper::shopConfig('shop_page_id'):0;
        if (is_singular('fluent-products') || is_post_type_archive('fluent-products') || ($shop && is_page($shop))
            || preg_match('/\[fluent_cart_[^\]]*(?:product|shop)|<!-- wp:fluent-cart\//i',$content)) self::load_size_guide_assets();
    }
    public static function product_block_assets($content,array $block) {
        $name=(string)($block['blockName']??'');
        if (strpos($name,'fluent-cart/')===0 && (strpos($name,'product')!==false || strpos($name,'shop')!==false)) self::load_size_guide_assets();
        return $content;
    }
    private static function load_size_guide_assets():void {
        if(is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) return;
        if(wp_script_is('fcpf-size-guide','enqueued')) return;
        wp_enqueue_style('fcpf-size-guide', plugins_url('../assets/size-guide.css', __FILE__), [], FCPF_VERSION);
        wp_enqueue_script('fcpf-size-guide', plugins_url('../assets/size-guide.js', __FILE__), [], FCPF_VERSION, true);
        wp_localize_script('fcpf-size-guide', 'FCPFSizeGuide', [
            'restBase' => esc_url_raw(rest_url('printfluently/v1/size-guide/')),
        ]);
    }

    /**
     * Public, read-only endpoint used by FluentCart's dynamically rendered Quick View modal.
     * It returns only the same sanitized guide markup that can appear on a published product page.
     */
    public static function register_size_guide_route(): void {
        register_rest_route('printfluently/v1', '/size-guide/(?P<id>\\d+)', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'rest_size_guide'],
            'permission_callback' => '__return_true',
            'args' => [
                'id' => [
                    'validate_callback' => static fn($value): bool => (int)$value > 0,
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);
    }

    public static function rest_size_guide(WP_REST_Request $request): WP_REST_Response {
        $productId = absint($request->get_param('id'));
        $post = $productId ? get_post($productId) : null;
        if (!$post || $post->post_type !== 'fluent-products' || $post->post_status !== 'publish' || post_password_required($post)) {
            return new WP_REST_Response(['html' => ''], 404);
        }
        if (!get_post_meta($productId, '_fcpf_printful_product_id', true)) {
            return new WP_REST_Response(['html' => ''], 404);
        }
        $guide = get_post_meta($productId, '_fcpf_size_guide', true);
        if (!is_array($guide) || empty($guide['size_tables'])) {
            return new WP_REST_Response(['html' => ''], 404);
        }
        ob_start();
        self::render_size_guide($productId);
        $html = (string)ob_get_clean();
        return new WP_REST_Response(['html' => $html], 200);
    }

    public static function render_size_guide($productId): void {
        $productId = (int)$productId;
        if (!self::public_product($productId) || !get_post_meta($productId, '_fcpf_printful_product_id', true)) { return; }
        $guide = get_post_meta($productId, '_fcpf_size_guide', true);
        if (!is_array($guide) || empty($guide['size_tables'])) { return; }
        $labels = [
            'measure_yourself'=>'Measure yourself',
            'product_measure'=>'Product measurements',
            'international'=>'International size conversion',
        ];
        self::load_size_guide_assets();
        $dialogId = 'fcpf-size-guide-' . $productId . '-' . wp_generate_uuid4();
        echo '<div class="fcpf-size-guide-entry"><button type="button" class="fcpf-size-guide-button" data-fcpf-size-guide-open="'.esc_attr($dialogId).'">Size Guide</button></div>';
        echo '<dialog class="fcpf-size-guide-dialog" id="'.esc_attr($dialogId).'" aria-labelledby="'.esc_attr($dialogId.'-title').'">';
        echo '<div class="fcpf-size-guide-shell"><div class="fcpf-size-guide-head"><h2 id="'.esc_attr($dialogId.'-title').'">Size Guide</h2><button type="button" class="fcpf-size-guide-close" data-fcpf-size-guide-close aria-label="Close size guide">&times;</button></div>';
        echo '<div class="fcpf-size-guide-body">';
        foreach ((array)$guide['size_tables'] as $table) {
            if (!is_array($table) || empty($table['measurements'])) { continue; }
            $type = (string)($table['type'] ?? '');
            $unit = (string)($table['unit'] ?? '');
            echo '<section class="fcpf-size-guide-section"><h3>'.esc_html($labels[$type] ?? 'Size information');
            if ($unit && $unit !== 'none') { echo ' <span class="fcpf-size-guide-unit">('.esc_html($unit === 'inches' ? 'in' : $unit).')</span>'; }
            echo '</h3>';
            if (!empty($table['description'])) { echo '<div class="fcpf-size-guide-description">'.wp_kses_post($table['description']).'</div>'; }
            if (!empty($table['image_url'])) { echo '<img class="fcpf-size-guide-image" src="'.esc_url($table['image_url']).'" alt="Size measurement guide" loading="lazy">'; }
            if (!empty($table['image_description'])) { echo '<div class="fcpf-size-guide-image-description">'.wp_kses_post($table['image_description']).'</div>'; }
            self::render_size_table((array)$table['measurements']);
            echo '</section>';
        }
        echo '<p class="fcpf-size-guide-source">Measurements supplied by Printful and its product suppliers.</p></div></div></dialog>';
    }

    private static function render_size_table(array $measurements): void {
        $sizes=[];
        foreach ($measurements as $m) { foreach ((array)($m['values'] ?? []) as $v) { $size=(string)($v['size']??''); if($size!==''&&!in_array($size,$sizes,true))$sizes[]=$size; } }
        if (!$sizes) { return; }
        echo '<div class="fcpf-size-guide-table-wrap"><table class="fcpf-size-guide-table"><thead><tr><th>Measurement</th>';
        foreach($sizes as $size){echo '<th>'.esc_html($size).'</th>';} echo '</tr></thead><tbody>';
        foreach($measurements as $m){ echo '<tr><th>'.esc_html((string)($m['type_label']??'Measurement')).'</th>'; $by=[]; foreach((array)($m['values']??[]) as $v){if(is_array($v)&&isset($v['size']))$by[(string)$v['size']]=$v;} foreach($sizes as $size){$v=$by[$size]??[];$display='—';if(isset($v['value']))$display=(string)$v['value'];elseif(isset($v['min_value'])||isset($v['max_value'])){$min=(string)($v['min_value']??'');$max=(string)($v['max_value']??'');$display=$min!==''&&$max!==''?$min.'–'.$max:($min?:$max);}echo '<td>'.esc_html($display).'</td>';} echo '</tr>'; }
        echo '</tbody></table></div>';
    }



    public static function get_variant_map(int $fcVariantId): ?array {
        $maps = self::maps();
        return isset($maps[$fcVariantId]) && is_array($maps[$fcVariantId]) ? $maps[$fcVariantId] : null;
    }

    public static function resolve_variant_map_candidates(array $candidateIds): array {
        $maps = self::maps();
        $attempted = [];
        foreach ($candidateIds as $id) {
            $id = (int)$id;
            if (!$id || in_array($id, $attempted, true)) { continue; }
            $attempted[] = $id;
            if (isset($maps[$id]) && is_array($maps[$id])) {
                return ['map' => $maps[$id], 'matched_id' => $id, 'attempted_ids' => $attempted];
            }
        }
        return ['map' => null, 'matched_id' => 0, 'attempted_ids' => $attempted];
    }

    public static function mapping_health(): array {
        $maps = self::maps();
        $mappedPrintful = [];
        $invalid = [];
        $modelAvailable = class_exists('FluentCart\\App\\Models\\ProductVariation');
        // Resolve mapped variations in bounded batches instead of issuing one SQL query
        // per variation on every Dashboard / Tools page visit.
        $existingVariations = [];
        if ($modelAvailable) {
            $ids = array_values(array_unique(array_filter(array_map('intval', array_keys($maps)))));
            foreach (array_chunk($ids, 250) as $batch) {
                $found = \FluentCart\App\Models\ProductVariation::query()->whereIn('id', $batch)->pluck('id');
                foreach ($found as $foundId) { $existingVariations[(int)$foundId] = true; }
            }
        }
        foreach ($maps as $fcId => $map) {
            $fcId = (int)$fcId;
            $reasons = [];
            if (!$fcId) { $reasons[] = 'Invalid FluentCart variation key'; }
            if (!is_array($map)) { $reasons[] = 'Mapping record is not an array'; $map = []; }
            $syncId = (int)($map['sync_variant_id'] ?? 0);
            $catalogId = (int)($map['catalog_variant_id'] ?? 0);
            if (!$syncId) { $reasons[] = 'Missing Printful sync variant ID'; }
            if (!$catalogId) { $reasons[] = 'Missing Printful catalog variant ID'; }
            if ($syncId) { $mappedPrintful[$syncId] = true; }
            if ($modelAvailable && $fcId && !isset($existingVariations[$fcId])) {
                $reasons[] = 'FluentCart variation no longer exists';
            }
            if ($reasons) {
                $invalid[] = [
                    'fc_variation_id' => $fcId,
                    'printful_sync_variant_id' => $syncId,
                    'printful_catalog_variant_id' => $catalogId,
                    'reason' => implode('; ', $reasons),
                ];
            }
        }
        return [
            'mapped_fc_variations' => count($maps),
            'mapped_printful_variants' => count($mappedPrintful),
            'invalid_count' => count($invalid),
            'invalid' => array_slice($invalid, 0, 25),
            'checked_at' => time(),
        ];
    }

    /** Short-lived catalogue snapshot for admin navigation only; never used for shipping or fulfillment. */
    public static function clear_admin_catalog_cache(): void {
        delete_transient('fcpf_admin_catalog_snapshot_v1');
    }

    public static function list_printful_products(bool $forceRefresh = false) {
        if (!$forceRefresh) {
            $cached = get_transient('fcpf_admin_catalog_snapshot_v1');
            if (is_array($cached)) { return $cached; }
        }
        $all = [];
        $offset = 0;
        do {
            $r = FCPF_API::get('store/products', ['limit' => 100, 'offset' => $offset], ['health_context'=>'products']);
            if (is_wp_error($r)) { return $r; }
            $chunk = $r['result'] ?? [];
            if (!is_array($chunk)) { return new WP_Error('fcpf_catalog_invalid',__('Invalid catalog response. Please retry.','syncfluently')); }
            $all = array_merge($all, $chunk);
            $paging = $r['paging'] ?? [];
            $offset += count($chunk);
            $total = (int)($paging['total'] ?? count($all));
        } while ($offset < $total && $chunk);
        // Keep the last complete catalog in a non-autoloaded option, including large catalogs.
        update_option('fcpf_catalog_last_snapshot', $all, false);
        // Bound both lifetime and size: large catalogues must not overload object caches.
        if (strlen(serialize($all)) <= 750000) {
            set_transient('fcpf_admin_catalog_snapshot_v1', $all, 5 * MINUTE_IN_SECONDS);
            set_transient('fcpf_admin_catalog_fallback_v1', $all, DAY_IN_SECONDS);
        }
        return $all;
    }

    /**
     * Lightweight merchandising classification used by the Products admin view
     * and FluentCart category mapping. It intentionally stays simpler than
     * Printful's full catalog hierarchy: product type first, audience second.
     */
    public static function product_organization(array $product): array {
        // Prefer the canonical Printful Catalog product behind the merchant's Sync Product.
        // The merchant's custom store title is deliberately NOT allowed to override a known
        // catalog type/category. It is only a last-resort fallback for older/unresolved items.
        $catalogTitle = trim((string)($product['catalog_title'] ?? ''));
        $catalogType  = trim((string)($product['catalog_type_name'] ?? ($product['catalog_type'] ?? '')));
        $categoryPath = trim((string)($product['catalog_category_path'] ?? ''));
        $storeName    = trim((string)($product['name'] ?? ''));
        $authoritative = strtolower(trim($categoryPath . ' ' . $catalogType . ' ' . $catalogTitle));
        $fallback = strtolower($storeName);
        $source = $authoritative !== '' ? $authoritative : $fallback;

        $type = 'Other'; $typeKey = 'other';
        // Order matters: specific garment families must win before broad shirt/tee terms.
        $rules = [
            'Hoodies' => ['hoodie','hooded','pullover hoodie','zip hoodie','zip-up hoodie'],
            'Sweatshirts' => ['sweatshirt','crewneck','crew neck','fleece crew'],
            'Jackets & Outerwear' => ['jacket','windbreaker','bomber','vest','outerwear','parka'],
            'Polo Shirts' => ['polo shirt','polo'],
            'Tank Tops' => ['tank top','tank','muscle shirt'],
            'T-Shirts' => ['t-shirts','t-shirt','t shirt','tee','all shirts'],
            'Bottoms' => ['legging','pants','jogger','shorts','skirt','bottoms'],
            'Hats' => ['hat','cap','beanie','visor','bucket hat','headwear'],
            'Bags' => ['bag','tote','backpack','duffle','fanny pack'],
            'Accessories' => ['phone case','case','sock','keychain','accessor','jewelry'],
            'Drinkware' => ['mug','bottle','tumbler','drinkware'],
            'Home & Living' => ['poster','canvas','pillow','blanket','towel','wall art','home & living','home and living'],
            'Kids & Youth' => ['kids','kid\'s','youth','toddler','baby','infant'],
        ];
        foreach ($rules as $label => $terms) {
            foreach ($terms as $term) {
                if ($term !== '' && strpos($source, $term) !== false) {
                    $type = $label; $typeKey = sanitize_title(str_replace('&','and',$label)); break 2;
                }
            }
        }
        // Never hide a real Printful product family just because Printfluently has not
        // seen it before. If no normalized family matched, expose Printful's own
        // catalog type (or deepest catalog category) as a dynamic product tab.
        if ($type === 'Other' && $authoritative !== '') {
            $candidate = trim($catalogType);
            if ($candidate === '' && $categoryPath !== '') {
                $paths = preg_split('/\s*\|\s*/', $categoryPath);
                $lastPath = trim((string)end($paths));
                $parts = preg_split('/\s*>\s*/', $lastPath);
                $candidate = trim((string)end($parts));
            }
            if ($candidate !== '') {
                $type = $candidate;
                $typeKey = sanitize_title(str_replace('&','and',$candidate));
            }
        }

        $audienceSource = strtolower(trim($categoryPath . ' ' . $catalogTitle . ' ' . $catalogType));
        if ($audienceSource === '') { $audienceSource = $fallback; }
        $audience = 'Unisex'; $audienceKey = 'unisex';
        if (preg_match("/\\b(women|women's|womens|female|ladies|lady)\\b/i", $audienceSource)) { $audience='Women\'s'; $audienceKey='womens'; }
        elseif (preg_match("/\\b(men|men's|mens|male)\\b/i", $audienceSource)) { $audience='Men\'s'; $audienceKey='mens'; }
        elseif (preg_match("/\\b(kids|kid's|youth|toddler|baby|infant)\\b/i", $audienceSource)) { $audience='Kids'; $audienceKey='kids'; }
        elseif (preg_match('/\\bunisex\\b/i', $audienceSource)) { $audience='Unisex'; $audienceKey='unisex'; }
        return ['type'=>$type,'type_key'=>$typeKey,'audience'=>$audience,'audience_key'=>$audienceKey];
    }

    /**
     * Resolve the blank Printful Catalog product behind a Sync Product.
     * Uses the stable v1 Catalog endpoint already used by the variation importer.
     */
    private static function catalog_categories(): array {
        $cached = get_transient('fcpf_catalog_categories_v1');
        if (is_array($cached) && $cached) { return $cached; }
        $r = FCPF_API::get('categories', [], ['health_context'=>'products']);
        if (is_wp_error($r)) { return []; }
        $categories = array_values(array_filter((array)($r['result'] ?? []), 'is_array'));
        if ($categories) { set_transient('fcpf_catalog_categories_v1', $categories, DAY_IN_SECONDS); }
        return $categories;
    }

    private static function catalog_metadata(array $syncVariants): array {
        $first = null;
        foreach ($syncVariants as $variant) {
            if (!is_array($variant)) { continue; }
            $catalogVariantId = (int)($variant['variant_id'] ?? ($variant['product']['variant_id'] ?? 0));
            if ($catalogVariantId > 0) { $first = $catalogVariantId; break; }
        }
        if (!$first) { return []; }
        $cacheKey = 'fcpf_catalog_info_' . $first;
        $cached = get_transient($cacheKey);
        if (is_array($cached) && $cached) { return $cached; }
        $r = FCPF_API::get('products/variant/' . $first, [], ['health_context'=>'products']);
        if (is_wp_error($r)) { return []; }
        $product = (array)($r['result']['product'] ?? []);
        if (!$product) { return []; }
        $categoryIds = array_values(array_unique(array_filter(array_map('intval', (array)($product['category_ids'] ?? [])))));
        $categoryPath = '';
        if ($categoryIds) {
            $categories = self::catalog_categories();
            $byId = []; foreach ($categories as $cat) { if (is_array($cat) && !empty($cat['id'])) { $byId[(int)$cat['id']] = $cat; } }
            $paths = [];
            foreach ($categoryIds as $cid) {
                $parts=[]; $seen=[]; $current=$cid;
                while ($current && isset($byId[$current]) && empty($seen[$current])) {
                    $seen[$current]=1; array_unshift($parts, trim((string)($byId[$current]['title'] ?? ''))); $current=(int)($byId[$current]['parent_id'] ?? 0);
                }
                $parts=array_values(array_filter($parts)); if ($parts) { $paths[] = implode(' > ', $parts); }
            }
            $categoryPath = implode(' | ', array_values(array_unique($paths)));
        }
        $techniques = array_values(array_filter((array)($product['techniques'] ?? []), 'is_array'));
        $chosen = null;
        foreach ($techniques as $technique) { if (!empty($technique['is_default'])) { $chosen = $technique; break; } }
        if (!$chosen && $techniques) { $chosen = $techniques[0]; }
        $meta = [
            'catalog_product_id' => (int)($product['id'] ?? 0),
            'catalog_title' => sanitize_text_field((string)($product['title'] ?? '')),
            'catalog_description' => wp_kses_post((string)($product['description'] ?? '')),
            'catalog_type' => sanitize_text_field((string)($product['type'] ?? '')),
            'catalog_type_name' => sanitize_text_field((string)($product['type_name'] ?? '')),
            'catalog_brand' => sanitize_text_field((string)($product['brand'] ?? '')),
            'catalog_model' => sanitize_text_field((string)($product['model'] ?? '')),
            'catalog_category_path' => sanitize_text_field($categoryPath),
            'technique_key' => sanitize_text_field((string)($chosen['key'] ?? '')),
            'technique_display' => sanitize_text_field((string)($chosen['display_name'] ?? '')),
        ];
        set_transient($cacheKey, $meta, 7 * DAY_IN_SECONDS);
        return $meta;
    }

    private static function save_catalog_metadata(int $productId, array $syncProduct, array $syncVariants): array {
        $meta = self::catalog_metadata($syncVariants);
        if (!$meta) { return $syncProduct; }
        foreach ($meta as $key => $value) {
            if ($value !== '' && $value !== 0) { update_post_meta($productId, '_fcpf_' . $key, $value); }
        }
        return array_merge($syncProduct, $meta);
    }

    public static function stored_catalog_metadata(int $productId): array {
        if ($productId <= 0) { return []; }
        $keys=['catalog_product_id','catalog_title','catalog_description','catalog_type','catalog_type_name','catalog_brand','catalog_model','catalog_category_path','technique_key','technique_display'];
        $out=[]; foreach($keys as $key){$value=get_post_meta($productId,'_fcpf_'.$key,true);if($value!==''&&$value!==null){$out[$key]=$value;}}
        return $out;
    }

    private static function sync_product_description(int $productId, array $catalogMeta, bool $creating): void {
        if ($productId <= 0) { return; }
        $description = wp_kses_post((string)($catalogMeta['catalog_description'] ?? ''));
        if ($description === '') { return; }
        wp_update_post(['ID' => $productId, 'post_content' => $description]);
    }

    /** Create/reuse native hierarchical FluentCart product categories. */
    private static function sync_fluentcart_categories(int $productId, array $product): void {
        if ($productId <= 0 || !taxonomy_exists('product-categories')) { return; }
        $org = self::product_organization($product);
        $parentName = sanitize_text_field((string)$org['type']);
        if ($parentName === '' || $parentName === 'Other') { return; }
        $parent = term_exists($parentName, 'product-categories');
        if (!$parent) { $parent = wp_insert_term($parentName, 'product-categories'); }
        if (is_wp_error($parent)) { FCPF_Logger::write('error','Could not create FluentCart product category',['subsystem'=>'products','product_id'=>$productId,'category'=>$parentName,'error'=>$parent->get_error_message()]); return; }
        $parentId = (int)(is_array($parent) ? $parent['term_id'] : $parent);
        $termIds = [$parentId];
        $audience = sanitize_text_field((string)$org['audience']);
        if ($audience !== '') {
            $existing = get_terms(['taxonomy'=>'product-categories','hide_empty'=>false,'name'=>$audience,'parent'=>$parentId,'number'=>1]);
            $childId = (!is_wp_error($existing) && $existing) ? (int)$existing[0]->term_id : 0;
            if (!$childId) {
                $child = wp_insert_term($audience, 'product-categories', ['parent'=>$parentId]);
                if (!is_wp_error($child)) { $childId=(int)$child['term_id']; }
            }
            if ($childId) { $termIds[]=$childId; }
        }
        // Preserve merchant-created categories. Replace only categories previously managed by Printfluently.
        $previousIds=array_values(array_filter(array_map('intval',(array)get_post_meta($productId,'_fcpf_managed_category_ids',true))));
        if($previousIds){wp_remove_object_terms($productId,$previousIds,'product-categories');}
        $result = wp_set_post_terms($productId, $termIds, 'product-categories', true);
        if (is_wp_error($result)) { FCPF_Logger::write('error','Could not map Printful product to FluentCart categories',['subsystem'=>'products','product_id'=>$productId,'error'=>$result->get_error_message()]); }
        else { update_post_meta($productId,'_fcpf_managed_category_ids',array_values(array_unique(array_map('intval',$termIds)))); }
        update_post_meta($productId, '_fcpf_product_type', (string)$org['type']);
        update_post_meta($productId, '_fcpf_product_audience', (string)$org['audience']);
    }

    public static function get_printful_product($id) {
        $r = FCPF_API::get('store/products/' . rawurlencode((string)$id), [], ['health_context'=>'products']);
        if (is_wp_error($r) && $r->get_error_code()!=='fcpf_printful_429') {
            $r = FCPF_API::get('sync/products/' . rawurlencode((string)$id), [], ['health_context'=>'products']);
        }
        return is_wp_error($r) ? $r : ($r['result'] ?? null);
    }

    public static function find_fc_product_by_printful($pfProductId): int {
        $q = new WP_Query([
            'post_type' => 'fluent-products',
            'post_status' => 'any',
            'posts_per_page' => 1,
            'no_found_rows' => true,
            'fields' => 'ids',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Ownership lookup uses the existing WordPress product metadata; bounded to one ID.
            'meta_key' => '_fcpf_printful_product_id',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact supplier product ID is required to recover the existing product without duplicating it.
            'meta_value' => (string)$pfProductId,
        ]);
        return $q->posts ? (int)$q->posts[0] : 0;
    }

    /**
     * Build a Printful product ID => FluentCart product ID lookup in one query.
     * Used by admin list rendering to avoid one WP_Query per Printful product.
     */
    public static function imported_product_index(): array {
        // Page through imported products instead of materializing every ID in one WP_Query.
        // The result is still an index for callers that need all mappings, but each
        // individual query and its post-meta cache have bounded working size.
        $index = [];
        $page = 1;
        $batch = 250;
        do {
            $q = new WP_Query([
                'post_type' => 'fluent-products',
                'post_status' => 'any',
                'posts_per_page' => $batch,
                'paged' => $page,
                'fields' => 'ids',
                'no_found_rows' => true,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Existing ownership metadata is the authoritative index; query is paginated and skips row counting.
                'meta_query' => [[
                    'key' => '_fcpf_printful_product_id',
                    'compare' => 'EXISTS',
                ]],
            ]);
            $posts = (array)$q->posts;
            if ($posts) { update_meta_cache('post', array_map('intval', $posts)); }
            foreach ($posts as $postId) {
                $pfId = (int)get_post_meta((int)$postId, '_fcpf_printful_product_id', true);
                if ($pfId > 0 && !isset($index[$pfId])) { $index[$pfId] = (int)$postId; }
            }
            $page++;
        } while (count($posts) === $batch);
        return $index;
    }

    /**
     * Import a Printful Manual/API-store product into FluentCart.
     *
     * Important design rule: the connector only translates data. It does not
     * render or restyle the storefront. FluentCart owns the product grid,
     * shortcode output, selector controls and purchase buttons.
     */
    /** Recover only from supplier variant identity, never from SKU alone. */
    private static function recover_existing_identity(array $sp, array $resolved) {
        $pid=(int)$sp['id']; $existing=self::find_fc_product_by_printful($pid); $candidate=$existing; $verified=[]; $maps=self::maps();
        foreach($resolved as $row){
            $sku=sanitize_text_field((string)($row['raw']['sku']??('PF-'.$row['sync_variant_id'])));
            if($sku==='')continue;
            $v=\FluentCart\App\Models\ProductVariation::query()->where('sku',$sku)->first();
            if(!$v)continue;
            $vid=(int)$v->id;$parent=(int)$v->post_id;$info=(array)$v->other_info;$map=$maps[$vid]??[];
            $post=get_post($parent);$owner=(int)get_post_meta($parent,'_fcpf_printful_product_id',true);
            if(!$post||$post->post_type!=='fluent-products'||($owner&&$owner!==$pid)||($candidate&&$candidate!==$parent))continue;
            if((int)($info['fcpf_printful_sync_variant_id']??0)!==(int)$row['sync_variant_id'] || (int)($info['fcpf_catalog_variant_id']??0)!==(int)$row['catalog_variant_id'])continue;
            if($map&&((int)($map['printful_product_id']??0)!==$pid||(int)($map['sync_variant_id']??0)!==(int)$row['sync_variant_id']))continue;
            $candidate=$parent;$verified[$vid]=['fc_product_id'=>$parent,'printful_product_id'=>$pid,'sync_variant_id'=>(int)$row['sync_variant_id'],'catalog_variant_id'=>(int)$row['catalog_variant_id'],'printful_external_id'=>(string)($row['raw']['external_id']??''),'availability_status'=>self::normalize_availability_status((string)($row['raw']['availability_status']??'active')),'variant_label'=>sanitize_text_field((string)$v->variation_title),'updated_at'=>time()];
        }
        if(!$candidate||count($verified)!==count($resolved))return false;
        // A recovery is mapping-only: preserve all product and variation IDs and prices.
        if(!$existing || array_diff_key($verified,$maps)){
            foreach($verified as $vid=>$map)$maps[$vid]=$map;
            update_option(self::MAP_OPTION,$maps,false);
            update_post_meta($candidate,'_fcpf_printful_product_id',(string)$pid);
            return true;
        }
        return false;
    }
    /** Return an order reference or fail closed when the schema cannot be checked. */
    private static function referenced_order(int $productId){
        global $wpdb;$table=$wpdb->prefix.'fct_order_items';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live FluentCart schema inspection is required for fail-closed order reference protection across versions.
        $columns=$wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i',$table),0);
        if(!$columns||$wpdb->last_error||!in_array('order_id',$columns,true))return new WP_Error('fcpf_order_check','Unable to verify order references.');
        $ids=[];foreach(\FluentCart\App\Models\ProductVariation::query()->where('post_id',$productId)->get() as $v)$ids[]=(int)$v->id;
        $parts=[];$args=[];foreach(['post_id','product_id'] as $c)if(in_array($c,$columns,true)){$parts[]="%i=%d";array_push($args,$c,$productId);}
        foreach(['object_id','variation_id'] as $c)if($ids&&in_array($c,$columns,true)){$parts[]="%i IN (".implode(',',array_fill(0,count($ids),'%d')).")";$args=array_merge($args,[$c],$ids);}
        if(!$parts)return new WP_Error('fcpf_order_check','Unable to verify product references.');
        
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL fragments contain only fixed operators and generated placeholders; identifiers and values are prepared. Fresh order reference check protects existing orders before structural changes.
        $id=$wpdb->get_var($wpdb->prepare("SELECT order_id FROM %i WHERE (".implode(' OR ',$parts).") LIMIT 1",array_merge([$table],$args)));
        return $wpdb->last_error?new WP_Error('fcpf_order_check','Unable to verify order references.'):(int)$id;
    }
    private static function sku_conflict_error(string $sku, int $currentVariantId = 0): ?WP_Error {
        $sku = sanitize_text_field(trim($sku));
        if ($sku === '' || !class_exists('FluentCart\\App\\Models\\ProductVariation')) { return null; }
        try {
            $existing = \FluentCart\App\Models\ProductVariation::query()->where('sku', $sku)->first();
        } catch (\Throwable $e) {
            return new WP_Error('fcpf_sku_check_failed', 'Could not verify FluentCart SKU uniqueness before sync. No product changes were saved for this variation.');
        }
        if ($existing && (int)$existing->id !== $currentVariantId) {
            $message = 'SKU conflict: “' . $sku . '” is already assigned to FluentCart variation #' . (int)$existing->id . '. SyncFluently stopped this sync instead of overwriting an existing variation. Review FluentCart product #' . (int)$existing->post_id . ' and its associated orders. Do not delete an active order to resolve this conflict.';
            update_option('fcpf_last_product_sync_error', ['time'=>time(),'message'=>$message,'sku'=>$sku,'variation_id'=>(int)$existing->id], false);
            FCPF_Logger::write('error', 'Product sync stopped because a FluentCart SKU already exists', ['subsystem'=>'products','sku'=>$sku,'existing_variation_id'=>(int)$existing->id]);
            return new WP_Error('fcpf_duplicate_sku', $message);
        }
        return null;
    }

    private static function preflight_new_product_skus(array $resolved, int $pfProductId): ?WP_Error {
        if (!class_exists('FluentCart\\App\\Models\\ProductVariation')) { return null; }
        foreach ($resolved as $row) {
            $raw = is_array($row['raw'] ?? null) ? $row['raw'] : [];
            $sku = sanitize_text_field(trim((string)($raw['sku'] ?? '')));
            if ($sku === '') { continue; }
            $conflict = self::sku_conflict_error($sku, 0);
            if (is_wp_error($conflict)) {
                FCPF_Logger::write('error', 'Import stopped before creating a duplicate FluentCart product because an existing SKU was found.', [
                    'subsystem'=>'products','action'=>'import_preflight','printful_product_id'=>$pfProductId,'sku'=>$sku,'result'=>$conflict->get_error_message()
                ]);
                return $conflict;
            }
        }
        return null;
    }

    private static function variation_save_error(\Throwable $e, string $sku = ''): WP_Error {
        $raw = $e->getMessage();
        $duplicate = stripos($raw, 'Duplicate entry') !== false || stripos($raw, 'sku_unique') !== false;
        $message = $duplicate ? 'SKU conflict prevented this product sync' . ($sku !== '' ? ': “' . sanitize_text_field($sku) . '” is already in use in FluentCart.' : '.') . ' No existing SKU was overwritten.' : 'FluentCart could not save a product variation during Printful sync. The error was caught safely; review Technical Logs for details.';
        update_option('fcpf_last_product_sync_error', ['time'=>time(),'message'=>$message,'sku'=>sanitize_text_field($sku)], false);
        FCPF_Logger::write('error', $message, ['subsystem'=>'products','sku'=>sanitize_text_field($sku),'exception'=>sanitize_text_field($raw)]);
        return new WP_Error($duplicate ? 'fcpf_duplicate_sku' : 'fcpf_variation_save', $message);
    }

    public static function import_product($pfProductId) {
        $required = [
            'FluentCart\\App\\Models\\ProductDetail',
            'FluentCart\\App\\Models\\ProductVariation',
            'FluentCart\\App\\Models\\AttributeGroup',
            'FluentCart\\App\\Models\\AttributeTerm',
            'FluentCart\\App\\Services\\AdvancedVariationService',
        ];
        foreach ($required as $class) {
            if (!class_exists($class)) {
                return new WP_Error('fcpf_fc_models', 'FluentCart product/variation services are unavailable.');
            }
        }

        $info = self::get_printful_product($pfProductId);
        if (is_wp_error($info)) { return $info; }
        if (!$info || empty($info['sync_product'])) { return new WP_Error('fcpf_product', 'Printful product data is incomplete.'); }

        $sp = (array)$info['sync_product'];

        $currencyCheck=FCPF_API::currency_compatibility(false);
        if (!empty($currencyCheck['known']) && empty($currencyCheck['match'])) {
            return new WP_Error('fcpf_currency_mismatch','Currency mismatch: Printful is '.sanitize_text_field((string)$currencyCheck['printful']).' while FluentCart is '.sanitize_text_field((string)$currencyCheck['fluentcart']).'. Update FluentCart Store Currency to match Printful before importing or syncing Printful prices.');
        }
        $syncVariants = array_values(array_filter((array)($info['sync_variants'] ?? []), 'is_array'));
        if (!$syncVariants) { return new WP_Error('fcpf_no_variants', 'No Printful variants were found for this product.'); }

        // Resolve the dimensions Printful actually selected for this store product.
        $resolved = [];
        $combinationSeen = [];
        $duplicateCombination = false;
        foreach ($syncVariants as $variant) {
            $syncId = (int)($variant['id'] ?? 0);
            $catalogVariantId = (int)($variant['variant_id'] ?? ($variant['product']['variant_id'] ?? 0));
            if (!$syncId || !$catalogVariantId) { continue; }

            $dims = self::resolve_dimensions($variant, $catalogVariantId);
            if(FCPF_API::catalog_wait())return new WP_Error('fcpf_printful_429',__('Catalog paused; retrying product after cooldown.','syncfluently'));
            $color = trim((string)($dims['color'] ?? ''));
            $size = trim((string)($dims['size'] ?? ''));
            $key = self::dimension_key($color, $size);
            if (isset($combinationSeen[$key])) {
                $duplicateCombination = true;
            }
            $combinationSeen[$key] = true;

            $resolved[] = [
                'raw' => $variant,
                'sync_variant_id' => $syncId,
                'catalog_variant_id' => $catalogVariantId,
                'color' => $color,
                'size' => $size,
                'color_code' => trim((string)($dims['color_code'] ?? '')),
                'key' => $key,
            ];
        }
        if (FCPF_API::catalog_wait()) return new WP_Error('fcpf_printful_429',__('Catalog synchronization paused before product changes.','syncfluently'),['status'=>429]);
        if (!$resolved) { return new WP_Error('fcpf_no_variants', 'No usable Printful variants were found for this product.'); }

        try {
            if(self::recover_existing_identity($sp,$resolved))return ['recovered'=>true,'fluentcart_product_id'=>self::find_fc_product_by_printful((int)$sp['id'])];
            $existingId=self::find_fc_product_by_printful((int)$sp['id']);
            if($existingId){$reference=self::referenced_order($existingId);if(is_wp_error($reference))return $reference;
                if($reference)return new WP_Error('fcpf_order_protected_sync','Product is linked to FluentCart order #'.$reference.'. Structural synchronization was blocked to preserve existing variation IDs. Existing products and orders remain intact.');}
        } catch(\Throwable $e){return new WP_Error('fcpf_recovery_check','Unable to verify existing product identity safely. No structural sync was attempted.');}

        // Before creating any new FluentCart product, verify all Printful SKUs are free.
        // This prevents a partial duplicate product when mappings were removed or an SKU already exists.
        if (!self::find_fc_product_by_printful((int)$sp['id'])) {
            $preflight = self::preflight_new_product_skus($resolved, (int)$sp['id']);
            if (is_wp_error($preflight)) { return $preflight; }
        }

        $hasColor = (bool)array_filter(array_column($resolved, 'color'), fn($v) => $v !== '');
        $hasSize  = (bool)array_filter(array_column($resolved, 'size'), fn($v) => $v !== '');

        // Advanced Variations is the correct FluentCart-native model for Color + Size.
        // If Printful exposes a product whose variants cannot be uniquely represented by
        // those dimensions, keep a conservative native Simple Variations fallback rather
        // than generating incorrect combinations.
        if ((!$hasColor && !$hasSize) || $duplicateCombination) {
            return self::import_simple_fallback($sp, $resolved);
        }

        $fcProductId = self::find_fc_product_by_printful((int)$sp['id']);
        $creating = !$fcProductId;
        if ($creating) {
            $fcProductId = wp_insert_post([
                'post_type' => 'fluent-products',
                'post_status' => 'publish',
                'post_title' => sanitize_text_field($sp['name'] ?? 'Printful Product'),
                'post_content' => '',
            ], true);
            if (is_wp_error($fcProductId)) { return $fcProductId; }
            update_post_meta($fcProductId, '_fcpf_created_by_plugin', '1');
            update_post_meta($fcProductId, '_fcpf_printful_product_id', (string)$sp['id']);
            update_post_meta($fcProductId, '_fcpf_printful_external_id', (string)($sp['external_id'] ?? ''));
        } else {
            wp_update_post([
                'ID' => $fcProductId,
                'post_title' => sanitize_text_field($sp['name'] ?? get_the_title($fcProductId)),
            ]);
        }

        $detail = \FluentCart\App\Models\ProductDetail::query()->where('post_id', $fcProductId)->first();
        if (!$detail) {
            $detail = \FluentCart\App\Models\ProductDetail::query()->create([
                'post_id' => $fcProductId,
                'fulfillment_type' => 'physical',
                'variation_type' => 'advanced_variations',
                'manage_stock' => 0,
                'manage_downloadable' => 0,
                'stock_availability' => 'in-stock',
                'other_info' => ['fcpf_managed' => true],
            ]);
        }
        if (!$detail) { return new WP_Error('fcpf_detail', 'Could not create FluentCart product details.'); }

        $options = [];
        $termMeta = []; // term_id => ['dimension' => color|size, 'value' => title]
        if ($hasColor) {
            $colorGroup = self::get_or_create_group('fcpf-color', 'Color', ['type' => 'color', 'styling' => 'dropdown']);
            if (!$colorGroup) { return new WP_Error('fcpf_attribute', 'Could not create the FluentCart Color attribute.'); }
            $colorTerms = [];
            foreach ($resolved as $row) {
                if ($row['color'] === '') { continue; }
                $normalized = mb_strtolower($row['color']);
                if (isset($colorTerms[$normalized])) { continue; }
                $term = self::get_or_create_term($colorGroup, $row['color'], ['color' => self::safe_color($row['color_code'])]);
                if ($term) {
                    $colorTerms[$normalized] = (int)$term->id;
                    $termMeta[(int)$term->id] = ['dimension' => 'color', 'value' => $row['color']];
                }
            }
            if ($colorTerms) {
                $options[] = ['group_id' => (int)$colorGroup->id, 'variants' => array_values($colorTerms)];
            }
        }

        if ($hasSize) {
            $sizeGroup = self::get_or_create_group('fcpf-size', 'Size', ['type' => 'options', 'styling' => 'dropdown']);
            if (!$sizeGroup) { return new WP_Error('fcpf_attribute', 'Could not create the FluentCart Size attribute.'); }
            $sizeTerms = [];
            foreach ($resolved as $row) {
                if ($row['size'] === '') { continue; }
                $normalized = mb_strtolower($row['size']);
                if (isset($sizeTerms[$normalized])) { continue; }
                $term = self::get_or_create_term($sizeGroup, $row['size']);
                if ($term) {
                    $sizeTerms[$normalized] = (int)$term->id;
                    $termMeta[(int)$term->id] = ['dimension' => 'size', 'value' => $row['size']];
                }
            }
            if ($sizeTerms) {
                $options[] = ['group_id' => (int)$sizeGroup->id, 'variants' => array_values($sizeTerms)];
            }
        }

        if (!$options) {
            return self::import_simple_fallback($sp, $resolved);
        }

        $sync = \FluentCart\App\Services\AdvancedVariationService::syncVariantOption((int)$fcProductId, [
            'variation_type' => 'advanced_variations',
            'options' => $options,
        ]);
        $generated = $sync['data'] ?? null;
        if (!$generated || !is_object($generated) || $generated->isEmpty()) {
            return new WP_Error('fcpf_advanced_sync', sanitize_text_field((string)($sync['message'] ?? 'FluentCart could not generate Advanced Variations.')));
        }

        $printfulByKey = [];
        foreach ($resolved as $row) { $printfulByKey[$row['key']] = $row; }

        $maps = self::maps();
        // Remove old mappings for this Printful product. IDs may have been deleted by
        // FluentCart during the Simple -> Advanced migration.
        foreach ($maps as $fcVid => $map) {
            if ((int)($map['printful_product_id'] ?? 0) === (int)$sp['id']) {
                unset($maps[$fcVid]);
            }
        }

        $prices = [];
        $firstActiveVariantId = 0;
        $mappedCount = 0;
        foreach ($generated as $fcVariant) {
            $color = '';
            $size = '';
            foreach (array_filter(array_map('intval', explode('_', (string)$fcVariant->variation_identifier))) as $termId) {
                $meta = $termMeta[$termId] ?? null;
                if (!$meta) { continue; }
                if ($meta['dimension'] === 'color') { $color = $meta['value']; }
                if ($meta['dimension'] === 'size') { $size = $meta['value']; }
            }
            $row = $printfulByKey[self::dimension_key($color, $size)] ?? null;
            if (!$row) {
                // FluentCart generated a cartesian combination Printful did not select.
                // Keep it in the native matrix but make it impossible to purchase.
                $fcVariant->fill([
                    'item_status' => 'inactive',
                    'stock_status' => 'out-of-stock',
                    'manage_stock' => 0,
                    'available' => 0,
                    'total_stock' => 0,
                ]);
                $fcVariant->save();
                continue;
            }

            $pf = $row['raw'];
            $priceCents = (int)round(((float)($pf['retail_price'] ?? 0)) * 100);
            $comparePriceCents = 0;
            $prices[] = $priceCents;
            $availability = (string)($pf['availability_status'] ?? 'active');
            $isSynced = array_key_exists('synced', $pf) ? !empty($pf['synced']) : true;
            $active = $isSynced && !in_array($availability, ['discontinued', 'out_of_stock', 'temporary_out_of_stock'], true);
            $titleParts = array_values(array_filter([$row['color'], $row['size']], fn($v) => $v !== ''));
            $variantTitle = $titleParts ? implode(' / ', $titleParts) : sanitize_text_field((string)($pf['name'] ?? 'Variant'));
            $otherInfo = is_array($fcVariant->other_info) ? $fcVariant->other_info : [];
            $otherInfo = array_merge([
                'description' => '',
                'payment_type' => 'onetime',
                'tax_class' => 'standard',
                'tax_exempt' => 'no',
                'tax_inclusion' => '',
                'times' => '',
                'repeat_interval' => 'yearly',
                'manage_setup_fee' => 'no',
                'signup_fee_name' => '',
                'signup_fee' => '',
                'setup_fee_per_item' => 'no',
                'package_slug' => '',
                'weight' => null,
            ], $otherInfo, [
                'fcpf_printful_sync_variant_id' => (int)$row['sync_variant_id'],
                'fcpf_catalog_variant_id' => (int)$row['catalog_variant_id'],
            ]);

            $targetSku = sanitize_text_field((string)($pf['sku'] ?? ('PF-' . $row['sync_variant_id'])));
            $skuConflict = self::sku_conflict_error($targetSku, (int)$fcVariant->id);
            if (is_wp_error($skuConflict)) { return $skuConflict; }
            $fcVariant->fill([
                'variation_title' => $variantTitle,
                'sku' => $targetSku,
                'manage_stock' => 0,
                'stock_status' => $active ? 'in-stock' : 'out-of-stock',
                'payment_type' => 'onetime',
                'fulfillment_type' => 'physical',
                'item_status' => $active ? 'active' : 'inactive',
                'item_price' => $priceCents,
                'compare_price' => $comparePriceCents,
                'manage_cost' => 'no',
                'item_cost' => 0,
                'other_info' => $otherInfo,
            ]);
            try { $fcVariant->save(); } catch (\Throwable $e) { return self::variation_save_error($e, $targetSku); }

            if ($active && !$firstActiveVariantId) { $firstActiveVariantId = (int)$fcVariant->id; }
            $maps[(int)$fcVariant->id] = [
                'fc_product_id' => (int)$fcProductId,
                'printful_product_id' => (int)$sp['id'],
                'sync_variant_id' => (int)$row['sync_variant_id'],
                'catalog_variant_id' => (int)$row['catalog_variant_id'],
                'printful_external_id' => (string)($pf['external_id'] ?? ''),
                'availability_status' => self::normalize_availability_status((string)($pf['availability_status'] ?? 'active')),
                'variant_label' => sanitize_text_field($variantTitle),
                'updated_at' => time(),
            ];
            $mappedCount++;
        }
        update_option(self::MAP_OPTION, $maps, false);

        // Product-level gallery only. Do not attach every blank catalog variant image,
        // because FluentCart will then turn the product page into a wall of shirts.
        $thumb = esc_url_raw((string)($sp['thumbnail_url'] ?? ''));
        if ($thumb && class_exists('FluentCart\\App\\Services\\Async\\ImageAttachService')) {
            \FluentCart\App\Services\Async\ImageAttachService::attachImageToProduct([
                'ID' => (int)$fcProductId,
                'post_title' => get_the_title($fcProductId),
            ], [$thumb], true);
        }

        $detail = \FluentCart\App\Models\ProductDetail::query()->where('post_id', $fcProductId)->first();
        if ($detail) {
            $other = is_array($detail->other_info) ? $detail->other_info : [];
            $other['fcpf_managed'] = true;
            $detail->fulfillment_type = 'physical';
            $detail->variation_type = 'advanced_variations';
            $detail->min_price = $prices ? min($prices) : 0;
            $detail->max_price = $prices ? max($prices) : 0;
            if ($firstActiveVariantId) { $detail->default_variation_id = $firstActiveVariantId; }
            $detail->other_info = $other;
            $detail->save();
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native FluentCart event; renaming would break integration listeners.
        do_action('fluent_cart/product/variants_updated', [
            'post_id' => (int)$fcProductId,
            'variants' => $generated->toArray(),
        ]);

        $spWithCatalog = self::save_catalog_metadata((int)$fcProductId, $sp, $syncVariants);
        self::sync_product_description((int)$fcProductId, $spWithCatalog, $creating);
        self::sync_size_guide((int)$fcProductId, (int)($spWithCatalog['catalog_product_id'] ?? 0));
        self::sync_fluentcart_categories((int)$fcProductId, $spWithCatalog);
        update_post_meta($fcProductId, '_fcpf_last_sync', time());
        delete_option('fcpf_last_product_sync_error');
        return [
            'product_id' => (int)$fcProductId,
            'created' => $creating,
            'variants' => $mappedCount,
            'variation_type' => 'advanced_variations',
        ];
    }

    public static function normalize_availability_status(string $status): string {
        $status = sanitize_key($status);
        return in_array($status, ['active','temporary_out_of_stock','out_of_stock','discontinued'], true) ? $status : 'unknown';
    }

    /** Read-only Printful availability summary from the latest product import/sync. */
    public static function availability_summary(int $printfulProductId): array {
        $rows = [];
        foreach (self::maps() as $fcVariationId => $map) {
            if (!is_array($map) || (int)($map['printful_product_id'] ?? 0) !== $printfulProductId) { continue; }
            $status = self::normalize_availability_status((string)($map['availability_status'] ?? 'unknown'));
            $label = sanitize_text_field((string)($map['variant_label'] ?? ''));
            if ($label === '') { $label = 'Variant #' . (int)($map['sync_variant_id'] ?? 0); }
            $rows[] = [
                'fc_variation_id' => (int)$fcVariationId,
                'sync_variant_id' => (int)($map['sync_variant_id'] ?? 0),
                'catalog_variant_id' => (int)($map['catalog_variant_id'] ?? 0),
                'label' => $label,
                'status' => $status,
                'updated_at' => (int)($map['updated_at'] ?? 0),
            ];
        }
        $counts = ['active'=>0,'temporary_out_of_stock'=>0,'out_of_stock'=>0,'discontinued'=>0,'unknown'=>0];
        foreach ($rows as $row) { $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1; }
        return ['rows'=>$rows,'counts'=>$counts,'checked'=>count($rows) > 0 && $counts['unknown'] === 0];
    }

    private static function resolve_dimensions(array $variant, int $catalogVariantId): array {
        $color = trim((string)($variant['color'] ?? ''));
        $size = trim((string)($variant['size'] ?? ''));
        $colorCode = trim((string)($variant['color_code'] ?? ''));

        // Printful sync-variant payloads are not consistent across product/store
        // shapes. Some expose Color/Size as an options array rather than top-level
        // fields. Read that first so apparel does not silently collapse to a
        // one-dimensional/simple FluentCart product.
        foreach ((array)($variant['options'] ?? []) as $option) {
            if (!is_array($option)) { continue; }
            $id = strtolower(trim((string)($option['id'] ?? $option['name'] ?? '')));
            $value = trim((string)($option['value'] ?? ''));
            if ($value === '') { continue; }
            if ($color === '' && strpos($id, 'color') !== false) { $color = $value; }
            if ($size === '' && strpos($id, 'size') !== false) { $size = $value; }
        }

        // Resolve the canonical catalog variant when Printful omitted one of the
        // dimensions or its color code (GET /products/variant/{id}).
        if ($color === '' || $size === '' || $colorCode === '') {
            $cacheKey = 'fcpf_catalog_variant_' . $catalogVariantId;
            $catalog = get_transient($cacheKey);
            if (!is_array($catalog)) {
                $r = FCPF_API::get('products/variant/' . $catalogVariantId, [], ['health_context'=>'products']);
                if (!is_wp_error($r) && is_array($r['result']['variant'] ?? null)) {
                    $catalog = $r['result']['variant'];
                    set_transient($cacheKey, $catalog, 7 * DAY_IN_SECONDS);
                } else {
                    $catalog = [];
                }
            }
            if ($color === '') { $color = trim((string)($catalog['color'] ?? '')); }
            if ($size === '') { $size = trim((string)($catalog['size'] ?? '')); }
            if ($colorCode === '') { $colorCode = trim((string)($catalog['color_code'] ?? '')); }
        }

        // Proven fallback from the earlier connector: normal Printful apparel sync
        // names are commonly "Product / Color / Size". Parse the LAST two
        // slash-delimited segments, never the product-name prefix. This is only
        // a fallback when structured fields/options/catalog data did not resolve.
        $name = trim((string)($variant['name'] ?? $variant['product']['name'] ?? ''));
        if (($color === '' || $size === '') && strpos($name, ' / ') !== false) {
            $parts = array_values(array_filter(array_map('trim', explode(' / ', $name)), static fn($x) => $x !== ''));
            if (count($parts) >= 3) {
                if ($size === '') { $size = (string)array_pop($parts); }
                if ($color === '') { $color = (string)array_pop($parts); }
            } elseif (count($parts) === 2 && $color === '' && $size === '') {
                // A one-dimensional product still gets a useful native option.
                $size = (string)$parts[1];
            }
        }

        // Some catalog names use a parenthesized suffix instead. Keep that as the
        // final fallback, after the slash-separated sync name above.
        if ($color === '' && $size === '' && preg_match('/\(([^()]+)\)\s*$/u', $name, $m)) {
            $parts = array_map('trim', explode('/', $m[1]));
            if (count($parts) >= 2) {
                $size = (string)array_pop($parts);
                $color = implode(' / ', $parts);
            } elseif (count($parts) === 1) {
                $size = (string)$parts[0];
            }
        }

        return ['color' => $color, 'size' => $size, 'color_code' => $colorCode];
    }

    private static function get_or_create_group(string $slug, string $title, array $settings) {
        $group = \FluentCart\App\Models\AttributeGroup::query()->where('slug', $slug)->first();
        if (!$group) {
            $serial = (int)\FluentCart\App\Models\AttributeGroup::query()->max('serial') + 1;
            $group = \FluentCart\App\Models\AttributeGroup::query()->create([
                'slug' => $slug,
                'title' => $title,
                'serial' => $serial,
                'settings' => $settings,
            ]);
        } else {
            $existing = is_array($group->settings) ? $group->settings : [];
            $merged = array_merge($existing, $settings);
            if ($merged !== $existing) {
                $group->settings = $merged;
                $group->save();
            }
        }
        return $group;
    }

    private static function get_or_create_term($group, string $title, array $settings = []) {
        $slug = sanitize_title($title);
        if ($slug === '') { $slug = 'value-' . substr(md5($title), 0, 8); }
        $term = \FluentCart\App\Models\AttributeTerm::query()
            ->where('group_id', (int)$group->id)
            ->where('slug', $slug)
            ->first();
        if (!$term) {
            $serial = (int)\FluentCart\App\Models\AttributeTerm::query()->where('group_id', (int)$group->id)->max('serial') + 1;
            $term = \FluentCart\App\Models\AttributeTerm::query()->create([
                'group_id' => (int)$group->id,
                'slug' => $slug,
                'title' => sanitize_text_field($title),
                'serial' => $serial,
                'settings' => array_filter($settings, fn($v) => $v !== '' && $v !== null),
            ]);
        } elseif ($settings) {
            $existing = is_array($term->settings) ? $term->settings : [];
            $merged = array_merge($existing, array_filter($settings, fn($v) => $v !== '' && $v !== null));
            if ($merged !== $existing) {
                $term->settings = $merged;
                $term->save();
            }
        }
        return $term;
    }

    private static function safe_color(string $value): string {
        $value = trim($value);
        return preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value) ? $value : '';
    }

    private static function dimension_key(string $color, string $size): string {
        return mb_strtolower(trim($color)) . "\x1f" . mb_strtolower(trim($size));
    }

    /** Native FluentCart fallback for a Printful product that is not representable as Color/Size. */
    private static function import_simple_fallback(array $sp, array $resolved) {
        $fcProductId = self::find_fc_product_by_printful((int)$sp['id']);
        $creating = !$fcProductId;
        if ($creating) {
            $fcProductId = wp_insert_post([
                'post_type' => 'fluent-products',
                'post_status' => 'publish',
                'post_title' => sanitize_text_field($sp['name'] ?? 'Printful Product'),
                'post_content' => '',
            ], true);
            if (is_wp_error($fcProductId)) { return $fcProductId; }
            update_post_meta($fcProductId, '_fcpf_created_by_plugin', '1');
            update_post_meta($fcProductId, '_fcpf_printful_product_id', (string)$sp['id']);
            update_post_meta($fcProductId, '_fcpf_printful_external_id', (string)($sp['external_id'] ?? ''));
        } else {
            wp_update_post([
                'ID' => $fcProductId,
                'post_title' => sanitize_text_field($sp['name'] ?? get_the_title($fcProductId)),
            ]);
        }

        $detail = \FluentCart\App\Models\ProductDetail::query()->where('post_id', $fcProductId)->first();
        if (!$detail) {
            $detail = \FluentCart\App\Models\ProductDetail::query()->create([
                'post_id' => $fcProductId,
                'fulfillment_type' => 'physical',
                'variation_type' => 'simple_variations',
                'manage_stock' => 0,
                'manage_downloadable' => 0,
                'stock_availability' => 'in-stock',
                'other_info' => ['fcpf_managed' => true],
            ]);
        }

        // Delete old connector-managed variants for a deterministic rebuild. This fallback
        // is only used where Advanced Variations cannot safely model the Printful data.
        $maps = self::maps();
        foreach ($maps as $fcVid => $map) {
            if ((int)($map['printful_product_id'] ?? 0) !== (int)$sp['id']) { continue; }
            $old = \FluentCart\App\Models\ProductVariation::query()->find((int)$fcVid);
            if ($old) { $old->delete(); }
            unset($maps[$fcVid]);
        }

        $prices = [];
        $first = 0;
        $serial = 1;
        foreach ($resolved as $row) {
            $pf = $row['raw'];
            $price = (int)round(((float)($pf['retail_price'] ?? 0)) * 100);
            $comparePrice = 0;
            $prices[] = $price;
            $parts = array_values(array_filter([$row['color'], $row['size']], fn($v) => $v !== ''));
            $title = $parts ? implode(' / ', $parts) : sanitize_text_field((string)($pf['name'] ?? ('Variant ' . $row['sync_variant_id'])));
            $targetSku = sanitize_text_field((string)($pf['sku'] ?? ('PF-' . $row['sync_variant_id'])));
            $skuConflict = self::sku_conflict_error($targetSku);
            if (is_wp_error($skuConflict)) { return $skuConflict; }
            try { $model = \FluentCart\App\Models\ProductVariation::query()->create([
                'post_id' => $fcProductId,
                'serial_index' => $serial++,
                'variation_title' => $title,
                'variation_identifier' => 'pf_' . (int)$row['sync_variant_id'],
                'sku' => $targetSku,
                'manage_stock' => 0,
                'stock_status' => (array_key_exists('synced', $pf) ? !empty($pf['synced']) : true) ? 'in-stock' : 'out-of-stock',
                'total_stock' => 0,
                'available' => 0,
                'committed' => 0,
                'on_hold' => 0,
                'payment_type' => 'onetime',
                'fulfillment_type' => 'physical',
                'item_status' => 'active',
                'item_price' => $price,
                'compare_price' => $comparePrice,
                'manage_cost' => 'no',
                'item_cost' => 0,
                'other_info' => [
                    'description' => '',
                    'payment_type' => 'onetime',
                    'tax_class' => 'standard',
                    'tax_exempt' => 'no',
                    'fcpf_printful_sync_variant_id' => (int)$row['sync_variant_id'],
                    'fcpf_catalog_variant_id' => (int)$row['catalog_variant_id'],
                ],
            ]); } catch (\Throwable $e) { return self::variation_save_error($e, $targetSku); }
            if (!$model) { continue; }
            if (!$first) { $first = (int)$model->id; }
            $maps[(int)$model->id] = [
                'fc_product_id' => (int)$fcProductId,
                'printful_product_id' => (int)$sp['id'],
                'sync_variant_id' => (int)$row['sync_variant_id'],
                'catalog_variant_id' => (int)$row['catalog_variant_id'],
                'printful_external_id' => (string)($pf['external_id'] ?? ''),
                'availability_status' => self::normalize_availability_status((string)($pf['availability_status'] ?? 'active')),
                'variant_label' => sanitize_text_field($title),
                'updated_at' => time(),
            ];
        }
        update_option(self::MAP_OPTION, $maps, false);

        $thumb = esc_url_raw((string)($sp['thumbnail_url'] ?? ''));
        if ($thumb && class_exists('FluentCart\\App\\Services\\Async\\ImageAttachService')) {
            \FluentCart\App\Services\Async\ImageAttachService::attachImageToProduct([
                'ID' => (int)$fcProductId,
                'post_title' => get_the_title($fcProductId),
            ], [$thumb], true);
        }

        if ($detail) {
            $other = is_array($detail->other_info) ? $detail->other_info : [];
            $other['fcpf_managed'] = true;
            $detail->variation_type = 'simple_variations';
            $detail->fulfillment_type = 'physical';
            $detail->min_price = $prices ? min($prices) : 0;
            $detail->max_price = $prices ? max($prices) : 0;
            $detail->default_variation_id = $first;
            $detail->other_info = $other;
            $detail->save();
        }

        $fallbackSyncVariants = array_values(array_filter(array_map(static fn($row) => is_array($row['raw'] ?? null) ? $row['raw'] : null, $resolved)));
        $spWithCatalog = self::save_catalog_metadata((int)$fcProductId, $sp, $fallbackSyncVariants);
        self::sync_product_description((int)$fcProductId, $spWithCatalog, $creating);
        self::sync_size_guide((int)$fcProductId, (int)($spWithCatalog['catalog_product_id'] ?? 0));
        self::sync_fluentcart_categories((int)$fcProductId, $spWithCatalog);
        update_post_meta($fcProductId, '_fcpf_last_sync', time());
        delete_option('fcpf_last_product_sync_error');
        return [
            'product_id' => (int)$fcProductId,
            'created' => $creating,
            'variants' => count($resolved),
            'variation_type' => 'simple_variations',
        ];
    }

    /** Remove one connector-imported FluentCart product using FluentCart's own deletion lifecycle. */
    public static function remove_from_fluentcart(int $pfProductId) {
        $fcProductId = self::find_fc_product_by_printful($pfProductId);
        if (!$fcProductId) { return new WP_Error('fcpf_not_imported', 'This Printful product is not currently imported into FluentCart.'); }
        if (!class_exists('FluentCart\\Api\\Resource\\ProductResource')) {
            return new WP_Error('fcpf_fc_delete', 'FluentCart product deletion service is unavailable.');
        }
        $variantIds = [];
        if (class_exists('FluentCart\\App\\Models\\ProductVariation')) {
            $rows = \FluentCart\App\Models\ProductVariation::query()->where('post_id', $fcProductId)->get();
            foreach ($rows as $row) { $variantIds[] = (int)$row->id; }
        }
        // Fail closed: native deletion may affect historical order items, so protect all referenced products.
        global $wpdb;
        $table=$wpdb->prefix.'fct_order_items';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live FluentCart schema inspection is required for fail-closed order reference protection across versions.
        $columns=$wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i',$table),0);
        if (!$columns || $wpdb->last_error || !in_array('order_id',$columns,true)) return new WP_Error('fcpf_order_check','Unable to verify order history. Product removal was blocked.');
        $parts=[];$args=[];
        foreach (['post_id','product_id'] as $column) if(in_array($column,$columns,true)){$parts[]="%i=%d";array_push($args,$column,$fcProductId);}
        foreach(self::maps() as $key=>$map) if(is_array($map)&&(int)($map['printful_product_id']??0)===$pfProductId) $variantIds[]=(int)$key;
        $variantIds=array_values(array_unique(array_filter($variantIds)));
        foreach (['object_id','variation_id'] as $column) if(in_array($column,$columns,true)&&$variantIds){$parts[]="%i IN (".implode(',',array_fill(0,count($variantIds),'%d')).")";$args=array_merge($args,[$column],$variantIds);}
        if(!$parts) return new WP_Error('fcpf_order_check','Unable to verify product references. Product removal was blocked.');
        
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL fragments contain only fixed operators and generated placeholders; identifiers and values are prepared. Fresh order reference check protects historical orders before deletion.
        $reference=$wpdb->get_var($wpdb->prepare("SELECT order_id FROM %i WHERE (".implode(' OR ',$parts).") LIMIT 1",array_merge([$table],$args)));
        if($wpdb->last_error) return new WP_Error('fcpf_order_check','Unable to verify order history. Product removal was blocked.');
        if($reference!==null) return new WP_Error('fcpf_product_in_use','This product is associated with an order. Removal is restricted to protect fulfillment and order history.');
        $result = \FluentCart\Api\Resource\ProductResource::delete($fcProductId);
        if (is_wp_error($result)) { return $result; }
        if (get_post($fcProductId)) { return new WP_Error('fcpf_fc_delete', 'FluentCart did not delete the selected product.'); }
        $maps = self::maps();
        foreach ($variantIds as $variantId) { unset($maps[$variantId], $maps[(string)$variantId]); }
        // Also remove only records explicitly associated with this Printful product.
        foreach ($maps as $key => $map) {
            if (is_array($map) && (int)($map['printful_product_id'] ?? 0) === $pfProductId) { unset($maps[$key]); }
        }
        update_option(self::MAP_OPTION, $maps, false);
        
        return ['fluentcart_product_id'=>$fcProductId,'removed_variations'=>count($variantIds)];
    }

}

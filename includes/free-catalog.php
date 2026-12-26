<?php
if (!defined("ABSPATH")) exit;
final class FCPF_Free_Catalog {
    private function badge(string $t,string $c=''):string{return '<span class="fcpf-badge '.esc_attr($c).'">'.esc_html($t).'</span>';}
    private function form(string $action,array $fields,string $label,string $class='button',string $confirm=''):string{ob_start();echo '<form method="post">';wp_nonce_field('fcpf_admin');echo '<input type="hidden" name="fcpf_action" value="'.esc_attr($action).'">';foreach($fields as $k=>$v)echo '<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr((string)$v).'">';echo '<button class="'.esc_attr($class).'"'.($confirm?' data-confirm="'.esc_attr($confirm).'"':'').'>'.esc_html($label).'</button></form>';return ob_get_clean();}
    public function products():void{
        

        if(!FCPF_OAuth::is_connected()){echo '<div class="fcpf-card"><p>Connect Printful and import your first product.</p></div>';return;}
        $products=FCPF_Products::list_printful_products();
        if(is_wp_error($products)){
            echo '<div class="notice notice-warning"><p>'.esc_html($products->get_error_message()).' '.esc_html__('Showing the last available catalog snapshot.','syncfluently').'</p></div>';
            $products=get_option('fcpf_catalog_last_snapshot',get_transient('fcpf_admin_catalog_fallback_v1'));
            if(!is_array($products))$products=[];
        }
        $removedProductIds=array_map('intval',(array)get_option('fcpf_removed_product_ids',[]));if($removedProductIds){$products=array_values(array_filter((array)$products,static fn($product)=>!in_array((int)($product['id']??0),$removedProductIds,true)));}
        $q=strtolower(sanitize_text_field((string)wp_unslash($_GET['s']??''))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only catalogue filters and pagination; preference writes require a separate nonce.
        $filter=sanitize_key((string)wp_unslash($_GET['status']??'all')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only catalogue filters and pagination; preference writes require a separate nonce.
        $typeFilter=sanitize_key((string)wp_unslash($_GET['type']??'all')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only catalogue filters and pagination; preference writes require a separate nonce.
        $audienceFilter=sanitize_key((string)wp_unslash($_GET['audience']??'all')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only catalogue filters and pagination; preference writes require a separate nonce.
        $savedProductsPerPage=(string)get_user_meta(get_current_user_id(),'fcpf_products_per_page',true);
        $perPageRaw=sanitize_text_field((string)wp_unslash($_GET['per_page']??($savedProductsPerPage?:'50'))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only catalogue filters and pagination; preference writes require a separate nonce.
        if(isset($_GET['per_page'],$_GET['fcpf_page_size_nonce']) && current_user_can('manage_options') && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['fcpf_page_size_nonce'])),'fcpf_page_size') && in_array($perPageRaw,['25','50','100','all'],true))update_user_meta(get_current_user_id(),'fcpf_products_per_page',$perPageRaw);
        $importedIndex=FCPF_Products::imported_product_index();
        $orgByProduct=[];$catalogByProduct=[];$typeCounts=['all'=>count((array)$products)];$typeLabels=[];
        foreach((array)$products as $orgProduct){$orgId=(int)($orgProduct['id']??0);$fcOrg=(int)($importedIndex[$orgId]??0);$catalog=$fcOrg?FCPF_Products::stored_catalog_metadata($fcOrg):[];$catalogByProduct[$orgId]=$catalog;$org=FCPF_Products::product_organization(array_merge((array)$orgProduct,$catalog));$orgByProduct[$orgId]=$org;$tk=(string)$org['type_key'];$typeLabels[$tk]=(string)$org['type'];$typeCounts[$tk]=($typeCounts[$tk]??0)+1;}
        if($typeFilter!=='all'&&!isset($typeLabels[$typeFilter]))$typeFilter='all';
        // In the default All view, surface products that still need importing first.
        // Imported products remain grouped by Printful product family and alphabetized
        // within each family. Focused product-type tabs keep their existing behavior.
        if($typeFilter==='all'){
            usort($products,static function($a,$b)use($orgByProduct,$importedIndex){
                $aId=(int)($a['id']??0);$bId=(int)($b['id']??0);
                $aImported=!empty($importedIndex[$aId]);$bImported=!empty($importedIndex[$bId]);
                if($aImported!==$bImported)return $aImported?1:-1;
                $aType=(string)($orgByProduct[$aId]['type']??'Other');$bType=(string)($orgByProduct[$bId]['type']??'Other');
                $byType=strnatcasecmp($aType,$bType);if($byType!==0)return $byType;
                return strnatcasecmp((string)($a['name']??''),(string)($b['name']??''));
            });
        }
        $allowedAudiences=['all','mens','womens','unisex','kids'];if(!in_array($audienceFilter,$allowedAudiences,true))$audienceFilter='all';
        $audienceCounts=['all'=>0];foreach($orgByProduct as $org){if($typeFilter!=='all'&&$typeFilter!==(string)$org['type_key'])continue;$ak=(string)$org['audience_key'];$audienceCounts['all']++;$audienceCounts[$ak]=($audienceCounts[$ak]??0)+1;}
        $mapsByProduct=[];
        foreach(FCPF_Products::maps() as $map){if(!is_array($map))continue;$mapPf=(int)($map['printful_product_id']??0);if($mapPf)$mapsByProduct[$mapPf][]=$map;}
        $availabilityByProduct=[];$availabilityIssueCount=0;
        foreach((array)$products as $availabilityProduct){
            $availabilityPf=(int)($availabilityProduct['id']??0);$availabilityFc=(int)($importedIndex[$availabilityPf]??0);
            if(!$availabilityFc)continue;
            $availabilityOrg=$orgByProduct[$availabilityPf]??[];
            if($typeFilter!=='all'&&$typeFilter!==(string)($availabilityOrg['type_key']??''))continue;
            if($audienceFilter!=='all'&&$audienceFilter!==(string)($availabilityOrg['audience_key']??''))continue;
            $availabilitySummary=FCPF_Products::availability_summary($availabilityPf);$availabilityByProduct[$availabilityPf]=$availabilitySummary;
            $hasAvailabilityIssue=(bool)array_filter((array)($availabilitySummary['rows']??[]),static fn($row)=>in_array((string)($row['status']??''),['temporary_out_of_stock','out_of_stock','discontinued'],true));
            if($hasAvailabilityIssue)$availabilityIssueCount++;
        }
        $allowedFilters=['all','imported','not_imported','issues','availability_issues'];
        if(!in_array($filter,$allowedFilters,true))$filter='all';

        $matchingProducts=[];
        $catalogStatusCounts=['all'=>0,'imported'=>0,'not_imported'=>0];
        foreach((array)$products as $candidate){
            $candidatePf=(int)($candidate['id']??0);
            $candidateFc=(int)($importedIndex[$candidatePf]??0);
            $candidateOrg=$orgByProduct[$candidatePf]??[];
            if($typeFilter!=='all'&&$typeFilter!==(string)($candidateOrg['type_key']??''))continue;
            if($audienceFilter!=='all'&&$audienceFilter!==(string)($candidateOrg['audience_key']??''))continue;
            if($q!==''){
                $candidateCatalog=$catalogByProduct[$candidatePf]??[];
                $haystacks=[strtolower((string)($candidate['name']??'')),strtolower((string)($candidateCatalog['catalog_title']??'')),(string)$candidatePf,$candidateFc?(string)$candidateFc:''];
                $matchesSearch=false;
                foreach($haystacks as $haystack){if($haystack!==''&&strpos($haystack,$q)!==false){$matchesSearch=true;break;}}
                if(!$matchesSearch)continue;
            }
            $catalogStatusCounts['all']++;
            $catalogStatusCounts[$candidateFc?'imported':'not_imported']++;
            $candidateMaps=$mapsByProduct[$candidatePf]??[];
            $candidateProblem=$candidateFc&&!$candidateMaps;
            $candidateAvailability=$availabilityByProduct[$candidatePf]??($candidateFc?FCPF_Products::availability_summary($candidatePf):[]);
            $candidateAvailabilityIssue=(bool)array_filter((array)($candidateAvailability['rows']??[]),static fn($row)=>in_array((string)($row['status']??''),['temporary_out_of_stock','out_of_stock','discontinued'],true));
            if(($filter==='imported'&&!$candidateFc)||($filter==='not_imported'&&$candidateFc)||($filter==='issues'&&!$candidateProblem)||($filter==='availability_issues'&&!$candidateAvailabilityIssue))continue;
            $matchingProducts[]=$candidate;
        }

        echo '<div class="fcpf-product-type-tabs" role="navigation" aria-label="Product types">';
        // Build tabs from the products actually returned by Printful. This prevents
        // valid catalog families (Polo Shirts, Tank Tops, future Printful types, etc.)
        // from disappearing simply because a static UI list was incomplete.
        $preferredTypeOrder=['t-shirts','polo-shirts','tank-tops','sweatshirts','hoodies','jackets-and-outerwear','bottoms','hats','bags','accessories','drinkware','home-and-living','kids-and-youth','other'];
        $orderedTypeLabels=[];
        foreach($preferredTypeOrder as $key){if(isset($typeLabels[$key])){$orderedTypeLabels[$key]=$typeLabels[$key];}}
        foreach($typeLabels as $key=>$label){if(!isset($orderedTypeLabels[$key])){$orderedTypeLabels[$key]=$label;}}
        $tabs=['all'=>'All']+$orderedTypeLabels;
        foreach($tabs as $key=>$label){$count=(int)($typeCounts[$key]??0);if($key!=='all'&&$count===0)continue;$url=add_query_arg(array_filter(['page'=>'fcpf-free-products','type'=>$key==='all'?null:$key,'status'=>$filter!=='all'?$filter:null,'s'=>$q!==''?$q:null,'per_page'=>$perPageRaw??'50'],static fn($v)=>$v!==null&&$v!==''),admin_url('admin.php'));echo '<a class="fcpf-product-type-tab '.($typeFilter===$key?'is-active':'').'" href="'.esc_url($url).'">'.esc_html($label).' <span>'.(int)$count.'</span></a>';}echo '</div>';
        echo '<div class="fcpf-product-audience-tabs" role="navigation" aria-label="Audience filters">';
        foreach(['all'=>'All','mens'=>"Men's",'womens'=>"Women's",'unisex'=>'Unisex','kids'=>'Kids'] as $key=>$label){$count=(int)($audienceCounts[$key]??0);if($key!=='all'&&$count===0)continue;$url=add_query_arg(array_filter(['page'=>'fcpf-free-products','type'=>$typeFilter!=='all'?$typeFilter:null,'audience'=>$key==='all'?null:$key,'status'=>$filter!=='all'?$filter:null,'s'=>$q!==''?$q:null,'per_page'=>$perPageRaw??'50'],static fn($v)=>$v!==null&&$v!==''),admin_url('admin.php'));echo '<a class="button fcpf-audience-filter '.($audienceFilter===$key?'is-active':'').'" href="'.esc_url($url).'">'.esc_html($label).' <span>'.(int)$count.'</span></a>';}echo '</div>';
        echo '<div class="fcpf-products-controls">';
        echo '<div class="fcpf-product-filter-buttons" role="navigation" aria-label="Product filters">';
        foreach(['all'=>'All','imported'=>'Imported','not_imported'=>'Not Imported','issues'=>'Mapping Issues','availability_issues'=>'Availability Issues'] as $value=>$label){
            $url=add_query_arg(array_filter(['page'=>'fcpf-free-products','status'=>$value,'type'=>$typeFilter!=='all'?$typeFilter:null,'audience'=>$audienceFilter!=='all'?$audienceFilter:null,'s'=>$q!==''?$q:null,'per_page'=>$perPageRaw??'50'],static fn($v)=>$v!==null&&$v!==''),admin_url('admin.php'));
            $countHtml=isset($catalogStatusCounts[$value])?' <span class="fcpf-product-filter-count">'.(int)$catalogStatusCounts[$value].'</span>':($value==='availability_issues'?' <span class="fcpf-product-filter-count">'.(int)$availabilityIssueCount.'</span>':'');
            echo '<a class="button fcpf-product-filter '.($filter===$value?'is-active':'').'" href="'.esc_url($url).'">'.esc_html($label).wp_kses_post($countHtml).'</a>';
        }
        echo '</div>';
        echo '<form class="fcpf-toolbar fcpf-products-toolbar" method="get"><input type="hidden" name="page" value="fcpf-free-products"><input type="hidden" name="status" value="'.esc_attr($filter).'"><input type="hidden" name="type" value="'.esc_attr($typeFilter).'"><input type="hidden" name="audience" value="'.esc_attr($audienceFilter).'"><input type="search" name="s" value="'.esc_attr($q).'" placeholder="Search products by name or ID..." aria-label="Search products by name or ID"><button class="button fcpf-action-blue">Search</button></form>';
        echo '</div>';

        // Paginate after applying every catalogue filter, so counts and pages remain accurate.
        $savedProductsPerPage=(string)get_user_meta(get_current_user_id(),'fcpf_products_per_page',true);
        $perPageRaw=sanitize_text_field((string)wp_unslash($_GET['per_page']??($savedProductsPerPage?:'50'))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only catalogue filters and pagination; preference writes require a separate nonce.
        
        $perPage=in_array($perPageRaw,['25','50','100','all'],true)?$perPageRaw:'50';
        $matchCount=count($matchingProducts);
        $pageSize=$perPage==='all'?max(1,$matchCount):(int)$perPage;
        $pageCount=max(1,(int)ceil($matchCount/$pageSize));
        $currentPage=max(1,min($pageCount,absint($_GET['paged']??1))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only catalogue filters and pagination; preference writes require a separate nonce.
        $pageProducts=array_slice($matchingProducts,($currentPage-1)*$pageSize,$pageSize);
        $pageUrl=static function(int $page)use($filter,$typeFilter,$audienceFilter,$q,$perPage){
            return add_query_arg(['page'=>'fcpf-free-products','status'=>$filter,'type'=>$typeFilter,'audience'=>$audienceFilter,'s'=>$q,'per_page'=>$perPage,'paged'=>$page],admin_url('admin.php'));
        };
        $renderPager=static function(string $position)use($matchCount,$pageSize,$currentPage,$pageCount,$perPage,$pageUrl){
            echo '<div class="fcpf-catalog-pagination"><div class="fcpf-pagination-summary"><span class="fcpf-muted">'.esc_html($matchCount?'Showing '.(($currentPage-1)*$pageSize+1).'–'.min($matchCount,$currentPage*$pageSize).' of '.$matchCount:'0 products').'</span>';
            echo '<form method="get" class="fcpf-catalog-page-size"><input type="hidden" name="page" value="fcpf-free-products">';
            wp_nonce_field('fcpf_page_size','fcpf_page_size_nonce',false);
            foreach(['status','type','audience','s'] as $key){if(isset($_GET[$key])&&is_scalar($_GET[$key]))echo '<input type="hidden" name="'.esc_attr($key).'" value="'.esc_attr(sanitize_text_field(wp_unslash((string)$_GET[$key]))).'">';} // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only catalogue filters and pagination; preference writes require a separate nonce.
            echo '<label for="fcpf-products-per-page-'.esc_attr($position).'">Products per page</label><select id="fcpf-products-per-page-'.esc_attr($position).'" name="per_page" onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">';
            foreach(['25','50','100','all'] as $option)echo '<option value="'.esc_attr($option).'" '.selected($perPage,$option,false).'>'.esc_html($option==='all'?'All':$option).'</option>';
            echo '</select></form>';
            echo '</div>';if($perPage==='all'&&$matchCount>250)echo '<span class="fcpf-muted fcpf-pagination-advisory">Large catalogues may take longer to display.</span>';
            if($pageCount>1){echo '<nav class="fcpf-catalog-page-links" aria-label="Product pages">';
                if($currentPage>1)echo '<a class="button" href="'.esc_url($pageUrl($currentPage-1)).'">Previous</a>';
                $numbers=array_unique(array_merge([1,$pageCount],range(max(1,$currentPage-2),min($pageCount,$currentPage+2))));sort($numbers);$last=0;
                foreach($numbers as $number){if($number>$last+1)echo '<span aria-hidden="true">…</span>';echo $number===$currentPage?'<span class="button button-primary" aria-current="page">'.esc_html($number).'</span>':'<a class="button" href="'.esc_url($pageUrl($number)).'">'.esc_html($number).'</a>';$last=$number;}
                if($currentPage<$pageCount)echo '<a class="button" href="'.esc_url($pageUrl($currentPage+1)).'">Next</a>';
                echo '</nav>';
            }
            echo '</div>';
        };
        echo '<details class="fcpf-card fcpf-import-guide"><summary>'.esc_html__('Product Import & API Rate Limits','syncfluently').'</summary><p>'.esc_html__('Printful generally allows 120 API requests per minute per store; some endpoints have lower limits. Each product may require several requests. SyncFluently processes products in small steps and skips unchanged imports.','syncfluently').'</p><p>'.esc_html__('If a cooldown appears, leave this page open for automatic continuation. If interrupted, reopen Products and click Import / Sync Printful Products to resume saved work. Refresh Products retrieves the catalog; it does not resume imports. Review failed items and Technical Logs before retrying. Large catalogs may take considerable time; Printfluently imposes no fixed product-count limit.','syncfluently').'</p><p><a href="https://developers.printful.com/docs/">'.esc_html__('Printful API documentation','syncfluently').'</a></p></details>';
        echo '<div class="fcpf-products-action-row fcpf-products-action-row-top">';
        echo '<div class="fcpf-products-toolbar">'.wp_kses($this->form('refresh_products',[],'Refresh Products','button fcpf-action-blue fcpf-refresh-connect'), ['form'=>['method'=>true,'action'=>true,'style'=>true],'input'=>['type'=>true,'name'=>true,'value'=>true,'id'=>true,'class'=>true],'button'=>['type'=>true,'name'=>true,'value'=>true,'id'=>true,'class'=>true,'data-confirm'=>true]]).'<button type="button" id="fcpf-catalog-import-start" class="button fcpf-action-blue">Import / Sync Printful Products</button></div>';
        $renderPager('top');
        echo '</div><div id="fcpf-catalog-import-status" role="status" aria-live="polite">';
        $job=(array)get_option('fcpf_catalog_import_job',[]);
        if(in_array(($job['state']??''),['complete','running'],true)){
            echo esc_html(sprintf('Processed %d/%d • Imported/updated %d • Unchanged %d • Failed %d',(int)($job['cursor']??0),(int)($job['total']??0),(int)($job['done']??0),(int)($job['unchanged']??0),(int)($job['failed']??0)));
            if(($job['state']??'')==='running')echo ' — '.esc_html__('Saved import in progress. Click Import / Sync to resume if interrupted.','syncfluently');
            if(!empty($job['failed']))echo ' — '.esc_html(implode('; ',array_slice((array)($job['errors']??[]),-5))).' <a href="'.esc_url(admin_url('admin.php?page=fcpf-free-logs')).'">View Technical Logs</a>';
        }
        echo '</div>';
        echo '<form id="fcpf-bulk-form" method="post">';wp_nonce_field('fcpf_admin');echo '<input type="hidden" name="fcpf_action" value="bulk_products"></form>';

        echo '<div class="fcpf-products-table-shell"><table class="widefat striped fcpf-table fcpf-products-table"><thead><tr><td class="check-column"><input type="checkbox" aria-label="Select all products" onclick="document.querySelectorAll(\'.fcpf-product-check\').forEach(x=>x.checked=this.checked)"></td><th>Product</th><th>Variants</th><th>FluentCart</th><th>Mapping</th><th>Availability</th><th>Actions</th></tr></thead><tbody>';
        $shown=0;
        foreach($pageProducts as $p){
            $pf=(int)($p['id']??0);
            $name=(string)($p['name']??'');
            $fc=(int)($importedIndex[$pf]??0);
            $org=$orgByProduct[$pf]??FCPF_Products::product_organization((array)$p);
            if($typeFilter!=='all'&&$typeFilter!==(string)$org['type_key'])continue;
            if($audienceFilter!=='all'&&$audienceFilter!==(string)$org['audience_key'])continue;

            if($q!==''){
                $catalog=$catalogByProduct[$pf]??[];$catalogTitle=(string)($catalog['catalog_title']??'');$haystacks=[strtolower($name),strtolower($catalogTitle),(string)$pf,$fc?(string)$fc:''];
                $match=false;
                foreach($haystacks as $haystack){if($haystack!==''&&strpos(strtolower($haystack),$q)!==false){$match=true;break;}}
                if(!$match)continue;
            }

            $maps=$mapsByProduct[$pf]??[];
            $problem=$fc&&!$maps;
            $rowAvailability=$availabilityByProduct[$pf]??($fc?FCPF_Products::availability_summary($pf):[]);
            $rowHasAvailabilityIssue=(bool)array_filter((array)($rowAvailability['rows']??[]),static fn($row)=>in_array((string)($row['status']??''),['temporary_out_of_stock','out_of_stock','discontinued'],true));


            $shown++;
            $thumb=(string)($p['thumbnail_url']??'');
            $variantRaw=$p['synced']??$p['variants']??'—';
            $variantLabel=is_numeric($variantRaw)?((int)$variantRaw).' variants':(string)$variantRaw;

            echo '<tr class="fcpf-product-row'.(!$fc?' fcpf-product-row-not-imported':'').'">';
            echo '<th class="check-column"><input class="fcpf-product-check" type="checkbox" form="fcpf-bulk-form" name="product_ids[]" value="'.esc_html($pf).'" aria-label="'.esc_attr('Select '.$name).'"></th>';
            $catalog=$catalogByProduct[$pf]??[];$catalogTitle=trim((string)($catalog['catalog_title']??''));$techniqueKey=strtoupper(trim((string)($catalog['technique_key']??'')));$techniqueDisplay=trim((string)($catalog['technique_display']??''));$techniqueLabel=$techniqueKey!==''?$techniqueKey:($techniqueDisplay!==''?$techniqueDisplay:'');
            echo '<td><div class="fcpf-product-cell">'.($thumb?'<img class="fcpf-thumb" src="'.esc_url($thumb).'" alt="">':'').'<div class="fcpf-product-copy"><strong>'.esc_html($name).'</strong>'.($catalogTitle!==''&&strcasecmp($catalogTitle,$name)!==0?'<span class="fcpf-product-catalog-title">'.esc_html($catalogTitle).'</span>':'').'<span class="fcpf-product-id">Printful #'.esc_html($pf).($fc?'<br>FluentCart #'.(int)$fc:'').'</span><span class="fcpf-product-org-badges"><span class="fcpf-product-org-badge">'.esc_html((string)$org['type']).'</span><span class="fcpf-product-org-badge fcpf-product-audience-badge">'.esc_html((string)$org['audience']).'</span>'.($techniqueLabel!==''?'<span class="fcpf-product-org-badge fcpf-product-technique-badge" title="'.esc_attr($techniqueDisplay).'">'.esc_html($techniqueLabel).'</span>':'').'</span></div></div></td>';
            echo '<td><span class="fcpf-info-badge">'.esc_html($variantLabel).'</span></td>';
            echo '<td>'.($fc?wp_kses_post($this->badge('#'.$fc,'fcpf-ok')):wp_kses_post($this->badge('Not Imported','fcpf-muted-badge'))).'</td>';
            echo '<td>'.($problem?'<a class="fcpf-mapping-problem-link" href="'.esc_url(admin_url('admin.php?page=fcpf-free-logs&s='.rawurlencode((string)$pf))).'" title="View related product logs">'.wp_kses_post($this->badge('Mapping Problem','fcpf-bad')).'</a>':($maps?wp_kses_post($this->badge('OK','fcpf-ok')):wp_kses_post($this->badge('—','fcpf-muted-badge')))).'</td>';

            $availability=$rowAvailability;
            $ac=(array)($availability['counts']??[]);$problemRows=array_values(array_filter((array)($availability['rows']??[]),static fn($row)=>in_array((string)($row['status']??''),['temporary_out_of_stock','out_of_stock','discontinued'],true)));
            if(!$fc){$availabilityHtml=wp_kses_post($this->badge('Not checked','fcpf-muted-badge'));}
            elseif(!$availability['checked']){$availabilityHtml=wp_kses_post($this->badge('Sync to check','fcpf-warn'));}
            elseif($problemRows){
                $parts=[];if((int)($ac['temporary_out_of_stock']??0)>0)$parts[]=(int)$ac['temporary_out_of_stock'].' temporary';if((int)($ac['out_of_stock']??0)>0)$parts[]=(int)$ac['out_of_stock'].' out';if((int)($ac['discontinued']??0)>0)$parts[]=(int)$ac['discontinued'].' discontinued';
                $details=[];foreach(array_slice($problemRows,0,4) as $row){$status=str_replace('_',' ',(string)$row['status']);$details[]=esc_html((string)$row['label']).' — '.esc_html(ucwords($status));}if(count($problemRows)>4)$details[]='+'.(count($problemRows)-4).' more affected variant(s)';
                $availabilityHtml='<div class="fcpf-availability-warning">'.wp_kses_post($this->badge(implode(' · ',$parts),'fcpf-warn')).'<div class="fcpf-availability-details">'.implode('<br>',$details).'</div></div>';
            }else{$availabilityHtml=wp_kses_post($this->badge('All active','fcpf-ok'));}
            echo '<td>'.wp_kses_post($availabilityHtml).'</td>';
            echo '<td><div class="fcpf-product-actions"><div class="fcpf-product-action-grid">';
            echo wp_kses($this->form('import_product',['product_id'=>$pf],$fc?'Sync / Update':'Import',$fc?'button fcpf-action-blue fcpf-product-action-button':'button fcpf-import-attention fcpf-product-action-button'), ['form'=>['method'=>true,'action'=>true,'style'=>true],'input'=>['type'=>true,'name'=>true,'value'=>true,'id'=>true,'class'=>true],'button'=>['type'=>true,'name'=>true,'value'=>true,'id'=>true,'class'=>true,'data-confirm'=>true]]);
            if(!$fc)echo wp_kses($this->form('remove_product',['product_id'=>$pf],'Remove','button fcpf-product-action-button','Hide this unimported product from SyncFluently? The product remains in Printful and is not deleted there.'), ['form'=>['method'=>true,'action'=>true,'style'=>true],'input'=>['type'=>true,'name'=>true,'value'=>true,'id'=>true,'class'=>true],'button'=>['type'=>true,'name'=>true,'value'=>true,'id'=>true,'class'=>true,'data-confirm'=>true]]);
            if($fc){
                echo '<details class="fcpf-product-more"><summary class="button fcpf-product-action-button">More <span aria-hidden="true">&#9662;</span></summary><div class="fcpf-product-more-menu">';
                if ((int)$pf > 0) echo '<a class="fcpf-product-more-item" href="'.esc_url('https://www.printful.com/dashboard/sync/update?id='.(int)$pf).'" target="_blank" rel="noopener noreferrer">View in Printful</a>';
                echo '<a class="fcpf-product-more-item" href="'.esc_url(admin_url('admin.php?page=fluent-cart#/products/'.(int)$fc)).'">View in FluentCart</a>';
                echo '<div class="fcpf-product-more-divider"></div>';echo wp_kses($this->form('remove_product',['product_id'=>$pf],'Remove from FluentCart','fcpf-product-more-item fcpf-product-more-danger','Remove this product from FluentCart? This will delete the FluentCart product and its Printfluently mapping. The original product in Printful will not be deleted. Click OK to continue.'), ['form'=>['method'=>true,'action'=>true,'style'=>true],'input'=>['type'=>true,'name'=>true,'value'=>true,'id'=>true,'class'=>true],'button'=>['type'=>true,'name'=>true,'value'=>true,'id'=>true,'class'=>true,'data-confirm'=>true]]);
                echo '</div></details>';
            }
            echo '</div></div></td></tr>';
        }

        if(!$shown)echo '<tr><td colspan="7">No products match this view.</td></tr>';
        echo '</tbody></table></div>';
        echo '<div class="fcpf-products-action-row fcpf-products-action-row-bottom">';
        echo '<div class="fcpf-products-bulk"><button type="submit" form="fcpf-bulk-form" formnovalidate class="button fcpf-bulk-remove" onclick="if(!document.querySelector(\'.fcpf-product-check:checked\')){alert(\'Select at least one product.\');return false;}if(!confirm(\'Remove selected products? Imported products will be deleted from FluentCart. Unimported products will be hidden from this list. Printful products will remain unchanged.\'))return false;document.querySelector(\'#fcpf-bulk-form input[name=fcpf_action]\').value=\'bulk_remove_products\';return true;">Remove Selected</button></div>';
        $renderPager('bottom');
        echo '</div>';
        
    }

}

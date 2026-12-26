<?php
if (!defined('ABSPATH')) exit;
function fcpf_free_sections(){return ['fcpf'=>'Dashboard','fcpf-free-products'=>'Products','fcpf-free-orders'=>'Orders','fcpf-free-settings'=>'Settings','fcpf-connection'=>'Connection','fcpf-free-tools'=>'Tools / Health','fcpf-free-logs'=>'Logs','fcpf-free-guide'=>'Setup Guide','fcpf-free-upgrade'=>'Printfluently Pro'];}
add_action('admin_menu',static function(){
 $GLOBALS['fcpf_free_screen_hooks']=[];
 $GLOBALS['fcpf_free_screen_hooks'][]=add_menu_page('SyncFluently','SyncFluently','manage_options','fcpf','fcpf_free_page','dashicons-admin-links',58);
 foreach(fcpf_free_sections() as $slug=>$label) $GLOBALS['fcpf_free_screen_hooks'][]=add_submenu_page('fcpf',$label,$label,'manage_options',$slug,'fcpf_free_page');
});
add_action('admin_enqueue_scripts',static function($hook){
 if(!in_array($hook,$GLOBALS['fcpf_free_screen_hooks']??[],true))return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filtering or escaped notice display; mutations use separate nonce-protected handlers.
 wp_enqueue_style('fcpf-catalog-style',plugins_url('assets/catalog.css',FCPF_FILE),[],FCPF_VERSION);
 wp_enqueue_script('fcpf-free-actions',plugins_url('assets/free-actions.js',FCPF_FILE),[],FCPF_VERSION,true); wp_localize_script('fcpf-free-actions','fcpfFreeCatalog',['url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('fcpf_catalog_import')]);
 if (sanitize_key(wp_unslash($_GET['page']??''))==='fcpf-free-settings') wp_enqueue_script('fcpf-customer-picker',plugins_url('assets/customer-picker.js',FCPF_FILE),[],FCPF_VERSION,true); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filtering or escaped notice display; mutations use separate nonce-protected handlers.
 wp_enqueue_style('fcpf-free-admin',plugins_url('assets/free-admin.css',FCPF_FILE),[],FCPF_VERSION);

});
add_action('admin_post_fcpf_free_action',static function(){
 if(!current_user_can('manage_options')) wp_die('Permission denied.');
 check_admin_referer('fcpf_free_action');
 $action=sanitize_key(wp_unslash($_POST['operation']??'')); $page='fcpf-connection'; $result=true; $type='success';
 switch($action){
 case 'clear_logs': $page='fcpf-free-logs'; $result=FCPF_Logger::clear(); if(!is_wp_error($result))$result=$result.' log record(s) cleared.'; break;
 case 'save_retention':
     $page='fcpf-free-tools';
     $log_days=isset($_POST['log_days']) && is_string($_POST['log_days']) ? sanitize_text_field(wp_unslash($_POST['log_days'])) : '';
     $audit_days=isset($_POST['audit_days']) && is_string($_POST['audit_days']) ? sanitize_text_field(wp_unslash($_POST['audit_days'])) : '';
     $order_days=isset($_POST['order_days']) && is_string($_POST['order_days']) ? sanitize_text_field(wp_unslash($_POST['order_days'])) : '0';
     $allowed=array_map('strval', FCPF_Free_Maintenance::PERIODS);
     $result=in_array($log_days,$allowed,true) && in_array($audit_days,$allowed,true) && in_array($order_days,array_map('strval',FCPF_Free_Maintenance::ORDER_PERIODS),true)
         ? FCPF_Free_Maintenance::save((int)$log_days,(int)$audit_days,(int)$order_days)
         : new WP_Error('invalid_retention','Choose a valid retention period for each record type.');
     break;
 case 'run_retention': $page='fcpf-free-tools'; $result=FCPF_Free_Maintenance::run(); break;
 case 'clean_orders': $page='fcpf-free-tools'; $result=FCPF_Order_Store::manual_cleanup(); if(!is_wp_error($result)){update_option('fcpf_free_last_maintenance',time(),false);$result=$result.' eligible obsolete order record(s) removed.';} break;
 case 'disconnect': FCPF_OAuth::disconnect(); break;
 case 'webhooks': $result=FCPF_Webhooks::ensure_registered();break;
 case 'refresh_catalog': $page='fcpf-free-products'; $result=FCPF_Products::list_printful_products(true);break;
 case 'import': $page='fcpf-free-products'; $result=FCPF_Products::import_product(absint($_POST['product_id']??0));break;
 case 'retry':
 case 'release_existing':
 case 'manual_fulfillment':
     $page='fcpf-free-orders'; $id=absint($_POST['order_id']??0);
     $result=$action==='manual_fulfillment'?FCPF_Orders::instance()->manual_fulfillment($id):FCPF_Orders::instance()->recover($id);
     FCPF_Audit::record_user_action($id,$action,$result,$action==='manual_fulfillment'?'Merchant chose manual fulfillment. No supplier write.':'Merchant authorized fulfillment recovery.');
     break;
 case 'cancel_connection': FCPF_OAuth::cancel_pending(); break;
 case 'save_shipping':
 $page='fcpf-free-settings';
 $raw=FCPF_API::shipping_settings_from_input(wp_unslash($_POST),(array)get_option('fcpf_settings',[]));
 if($raw['shipping_disabled']&&!FCPF_Shipping::instance()->prepare_native_shipping()){
     $result=new WP_Error('shipping_busy','Unable to safely deactivate old connector shipping methods. Wait for active checkouts to finish and try again. No changes were saved.');break;
 }
 update_option('fcpf_settings',$raw,false);
 $result=$raw['shipping_disabled']?'Connector customer shipping disabled. FluentCart now manages checkout shipping.':'Connector customer shipping settings saved.';
 break;
 case 'save': $page='fcpf-free-settings'; update_option('fcpf_free_tracking_custom_colors',!empty($_POST['custom_colors'])?1:0,false);$colors=FCPF_Free_Tracking::appearance_colors();foreach($colors as $key=>$value){$candidate=sanitize_hex_color(wp_unslash($_POST['customer_appearance'][$key]??''));if($candidate && strlen($candidate)===7)$colors[$key]=$candidate;}update_option('fcpf_customer_appearance',$colors,false);break;
 default: wp_die('Unknown action.');
 }
 set_transient('fcpf_free_notice_'.get_current_user_id(),is_wp_error($result)?$result->get_error_message():(is_string($result)?$result:'Action completed.'),60); set_transient('fcpf_free_notice_type_'.get_current_user_id(),is_wp_error($result)?'error':'success',60);
  $args=['page'=>$page]; foreach(['s','status','type','audience','per_page','paged'] as $key) if(isset($_POST['view_'.$key])) $args[$key]=sanitize_text_field(wp_unslash($_POST['view_'.$key])); wp_safe_redirect(add_query_arg($args,admin_url('admin.php')));exit;
});
function fcpf_free_form($action,$label,$fields=[]){
 $messages=['clear_logs'=>'Permanently remove eligible records? This cannot be undone.','clean_orders'=>'Permanently remove eligible records? This cannot be undone.','run_retention'=>'Permanently remove eligible records? This cannot be undone.','retry'=>'Submit or reconcile this paid order? A supplier charge may result.','release_existing'=>'Release this existing hold? A supplier charge may result.','manual_fulfillment'=>'Stop connector submission for this order? Review and fulfill or cancel it yourself. No payment or supplier order will be changed.'];
 echo '<form';
 if(isset($messages[$action]))echo ' onsubmit="return confirm('.esc_attr(wp_json_encode($messages[$action])).')"';
 echo ' style="display:inline-block;margin:4px" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
 wp_nonce_field('fcpf_free_action');echo '<input type="hidden" name="action" value="fcpf_free_action"><input type="hidden" name="operation" value="'.esc_attr($action).'">';
 foreach(['s','status','type','audience','per_page','paged'] as $key) if(isset($_GET[$key])) $fields['view_'.$key]=sanitize_text_field(wp_unslash($_GET[$key])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
 foreach($fields as $k=>$v)echo '<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr($v).'">';
 submit_button($label,'secondary','submit',false);echo '</form>';
}

function fcpf_free_page(){
 if(!current_user_can('manage_options'))return;
 $page=sanitize_key(wp_unslash($_GET['page']??'fcpf')); $connected=FCPF_OAuth::is_connected(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filtering or escaped notice display; mutations use separate nonce-protected handlers.
 $sections=fcpf_free_sections();if(!isset($sections[$page]))return;
 echo '<div class="wrap fcpf-wrap fcpf-page-'.esc_attr(str_replace('fcpf-free-','fcpf-',$page)).'"><header class="fcpf-app-header"><div class="fcpf-brandbar"><div class="fcpf-brandcopy"><strong class="fcpf-brand-name">SyncFluently</strong><div class="fcpf-brandtag">Connect. Sync. Fulfill.</div></div><div class="fcpf-header-actions"><div class="fcpf-header-status '.($connected?'is-connected':'is-disconnected').'">'.($connected?'✓ Connected to Printful':'! Printful not connected').'</div></div></div><nav class="fcpf-internal-nav" aria-label="SyncFluently sections">';
 foreach($sections as $slug=>$label){
 $classes=[];if($page===$slug)$classes[]='is-active';if($slug==='fcpf-free-guide')$classes[]='fcpf-nav-guide';if($slug==='fcpf-free-upgrade')$classes[]='fcpf-nav-upgrade';
 echo '<a class="'.esc_attr(implode(' ',$classes)).'" '.($page===$slug?'aria-current="page"':'').' href="'.esc_url(admin_url('admin.php?page='.$slug)).'">'.esc_html($label).'</a>';
 }
 echo '</nav></header><div class="fcpf-page-heading"><h1>'.esc_html($sections[$page]).'</h1>';
 if($page!=='fcpf-free-upgrade')echo '<p>Manage your Printful integration for FluentCart.</p>';
 echo '</div>';
 $notice=get_transient('fcpf_free_notice_'.get_current_user_id());delete_transient('fcpf_free_notice_'.get_current_user_id());if(!$notice && isset($_GET['fcpf_notice']))$notice=rawurldecode(sanitize_text_field(wp_unslash($_GET['fcpf_notice'])));if($notice)echo '<div class="notice notice-'.esc_attr((get_transient('fcpf_free_notice_type_'.get_current_user_id())==='error'||sanitize_key(wp_unslash($_GET['fcpf_notice_type']??''))==='error')?'error':(sanitize_key(wp_unslash($_GET['fcpf_notice_type']??''))==='warning'?'warning':'success')).'"><p>'.esc_html($notice).'</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filtering or escaped notice display; mutations use separate nonce-protected handlers.
 if($page==='fcpf'){
 $mh=FCPF_Products::mapping_health();$sched=FCPF_Scheduler::health();$wh=get_option('fcpf_webhook_registered_at');$settings=FCPF_API::settings();
 echo '<div class="fcpf-grid">';foreach([['Printful API',$connected?'Connected':'Not connected','fcpf-connection'],['FluentCart','Active','fcpf-free-tools'],['Products Mapped',(int)($mh['mapped_fc_variations']??0).' variations','fcpf-free-products'],['Shipping',ucwords(str_replace('_',' ',(string)$settings['shipping_mode'])),'fcpf-free-settings'],['Webhooks',$wh?'Configured':'Not configured','fcpf-connection'],['Scheduler',!empty($sched['overdue'])?(int)$sched['overdue'].' overdue':'No overdue orders','fcpf-free-tools']] as $card)echo '<a class="fcpf-card fcpf-card-link" href="'.esc_url(admin_url('admin.php?page='.$card[2])).'"><h2>'.esc_html($card[0]).'</h2><strong>'.esc_html($card[1]).'</strong></a>';echo '</div>';
 $counts=FCPF_Order_Store::counts();echo '<section class="fcpf-card"><div class="fcpf-section-kicker">Fulfillment overview</div><h2>Order Status</h2><div class="fcpf-grid fcpf-summary">';foreach(['sent'=>'Submitted','error'=>'Failed','scheduled'=>'Scheduled','awaiting_approval'=>'Held for review','manual_fulfillment'=>'Manual fulfillment','cancelled'=>'Cancelled'] as $key=>$label)echo '<div><span>'.esc_html($label).'</span><strong>'.(int)($counts[$key]??0).'</strong></div>';echo '</div><a class="button" href="'.esc_url(admin_url('admin.php?page=fcpf-free-orders')).'">View Orders</a></section><section class="fcpf-card"><h2>Setup Checklist</h2>';foreach([[$connected,'Printful connected'],[$wh,'Webhooks configured'],[!empty($mh['mapped_fc_variations']),'Products imported'],[true,'Automatic order submission enabled']] as $check)echo '<p>'.($check[0]?'✓':'○').' '.esc_html($check[1]).'</p>';echo '</section>';
 }elseif($page==='fcpf-connection'){require_once FCPF_DIR.'includes/free-connection.php';(new FCPF_Free_Connection())->connection();
 }elseif($page==='fcpf-free-settings'){fcpf_free_shipping_settings();echo '<section class="fcpf-card fcpf-account-appearance-card"><h2>Customer Account &amp; Appearance <button type="button" class="fcpf-info-button" aria-label="About Customer Account and Appearance" data-info="Order Tracking is automatically available in FluentCart My Account. Enable custom colours to personalize the customer-facing tracking page. Click a colour swatch to open the picker, or enter a six-digit HEX colour. Apply your selection and save account settings. Reset Defaults restores the preset palette; save to apply it. Turn customization off and save to use standard styling. These settings do not change the administration theme.">i</button></h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('fcpf_free_action');echo '<input type="hidden" name="action" value="fcpf_free_action"><input type="hidden" name="operation" value="save"><label class="fcpf-free-switch"><input role="switch" type="checkbox" name="custom_colors" value="1" '.checked(FCPF_Free_Tracking::custom_colors(),true,false).'><span class="fcpf-free-slider"></span> Customize Order Tracking colours</label>';FCPF_Free_Tracking::appearance_panel();submit_button('Save account settings');echo '</form></section>';
 }elseif($page==='fcpf-free-products'){require_once FCPF_DIR.'includes/free-catalog.php';(new FCPF_Free_Catalog())->products();
 }elseif($page==='fcpf-free-orders'){
 fcpf_free_order_visibility();

 }elseif($page==='fcpf-free-tools'){
 $mh=FCPF_Products::mapping_health();$sc=FCPF_Scheduler::health();$last=(int)get_option('fcpf_webhook_last_received_at');
 echo '<div class="fcpf-grid">';foreach(['Mapped variations'=>$mh['mapped_fc_variations'],'Mapping issues'=>$mh['invalid_count'],'Scheduled submissions'=>$sc['scheduled'],'Overdue submissions'=>$sc['overdue'],'WP-Cron'=>$sc['wp_cron_disabled']?'Disabled (external cron may be configured)':'Enabled','Last webhook'=>$last?wp_date('Y-m-d H:i',$last):'Not received yet'] as $label=>$value)echo '<section class="fcpf-card"><h2>'.esc_html($label).'</h2><strong>'.esc_html((string)$value).'</strong></section>';echo '</div><section class="fcpf-card"><h2>Mapping health</h2>';if(!$mh['invalid_count'])echo '<p>No mapping issues detected.</p>';else foreach($mh['invalid'] as $issue)echo '<p>'.esc_html('Variation #'.$issue['fc_variation_id'].': '.$issue['reason']).'</p>';echo '</section>';
 fcpf_free_maintenance();
 }elseif($page==='fcpf-free-guide'){require_once FCPF_DIR.'includes/free-guide.php';fcpf_free_guide();
 }elseif($page==='fcpf-free-upgrade'){require_once FCPF_DIR.'includes/free-guide.php';fcpf_free_upgrade();
 }elseif($page==='fcpf-free-logs'){
 $search=sanitize_text_field(wp_unslash($_GET['s']??''));$n=max(1,absint($_GET['paged']??1));$q=FCPF_Logger::query('','error',$search,$n,50);echo '<section class="fcpf-card"><h2>Recent errors</h2><p>Manage automatic retention in Tools / Health, or clear error logs manually.</p>';fcpf_free_form('clear_logs','Clear Error Logs');fcpf_free_filter($page,$search,'',[]);echo '<div class="fcpf-table-scroll"><table class="widefat striped"><thead><tr><th>Time</th><th>Subsystem</th><th>Order</th><th>Summary</th><th>Details</th></tr></thead><tbody>';foreach($q['rows'] as $r){echo '<tr><td>'.esc_html(wp_date('Y-m-d H:i',(int)$r['time'])).'</td><td>'.esc_html($r['subsystem']).'</td><td>'.esc_html((string)$r['order_id']).'</td><td>'.esc_html($r['message']).'</td><td><details><summary>View details</summary><pre>'.esc_html(wp_json_encode($r['context'],JSON_PRETTY_PRINT)).'</pre></details>';fcpf_free_support($r);echo '</td></tr>';}if(!$q['rows'])echo '<tr><td colspan="5">No matching errors.</td></tr>';echo '</tbody></table></div>';if($n>1)echo '<a class="button" href="'.esc_url(add_query_arg('paged',$n-1)).'">Previous</a> ';if($n*50<$q['total'])echo '<a class="button" href="'.esc_url(add_query_arg('paged',$n+1)).'">Next</a>';echo '</section>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filtering or escaped notice display; mutations use separate nonce-protected handlers.

 }
 echo '<dialog id="fcpf-info-dialog" class="fcpf-dialog fcpf-info-dialog" aria-labelledby="fcpf-info-title"><div class="fcpf-dialog-head"><div><div class="fcpf-section-kicker">Information</div><h2 id="fcpf-info-title">Details</h2></div><button type="button" class="button" data-dialog-close>Close</button></div><div class="fcpf-info-dialog-body" data-info-dialog-body></div></dialog>';echo '</div>';
}

function fcpf_free_filter($page,$search,$filter,$options){echo '<div class="fcpf-toolbar"><form method="get"><input type="hidden" name="page" value="'.esc_attr($page).'"><input type="search" name="s" aria-label="Search" placeholder="Search references" value="'.esc_attr($search).'">';if($options){echo '<select name="status" aria-label="Status">';foreach($options as $k=>$v)echo '<option value="'.esc_attr($k).'" '.selected($filter,$k,false).'>'.esc_html($v).'</option>';echo '</select>';}echo '<button class="button">Filter</button></form></div>';}

add_action('admin_init',static function(){
 if(sanitize_key(wp_unslash($_GET['page']??''))!=='fcpf-free-products'||!isset($_POST['fcpf_action']))return;
 if(!current_user_can('manage_options'))wp_die('Permission denied.');check_admin_referer('fcpf_admin');
 $op=sanitize_key(wp_unslash($_POST['fcpf_action']));$ids=array_unique(array_filter(array_map('absint',(array)($_POST['product_ids']??[$_POST['product_id']??0]))));$errors=[];$done=0;
 if($op==='refresh_products'){$r=FCPF_Products::list_printful_products(true);if(is_wp_error($r))$errors[]=$r->get_error_message();else{delete_option('fcpf_removed_product_ids');delete_transient('fcpf_catalog_categories_v1');}}
 elseif(in_array($op,['import_product','bulk_products','remove_product','bulk_remove_products'],true)){
 if(!$ids)$errors[]='Select at least one product.';
 foreach($ids as $id){$removed=array_map('intval',(array)get_option('fcpf_removed_product_ids',[]));
 if(in_array($op,['remove_product','bulk_remove_products'],true)){$r=FCPF_Products::find_fc_product_by_printful($id)?FCPF_Products::remove_from_fluentcart($id):true;if(!is_wp_error($r)){ $removed[]=$id;update_option('fcpf_removed_product_ids',array_values(array_unique($removed)),false);}}
 else{$r=FCPF_Products::import_product($id);if(!is_wp_error($r))update_option('fcpf_removed_product_ids',array_values(array_diff($removed,[$id])),false);}
 if(is_wp_error($r))$errors[]='#'.$id.': '.$r->get_error_message();else $done++;
 }}else wp_die('Unknown action.');
 FCPF_Products::clear_admin_catalog_cache();set_transient('fcpf_free_notice_'.get_current_user_id(),$errors?implode('; ',$errors):($done?$done.' product(s) processed.':'Catalog refreshed.'),60);set_transient('fcpf_free_notice_type_'.get_current_user_id(),$errors?'error':'success',60);
 $args=['page'=>'fcpf-free-products'];foreach(['s','status','type','audience','per_page','paged'] as $k)if(isset($_GET[$k])&&is_scalar($_GET[$k]))$args[$k]=sanitize_text_field(wp_unslash($_GET[$k]));wp_safe_redirect(add_query_arg($args,admin_url('admin.php')));exit;
});

require_once __DIR__.'/free-catalog-job.php';

function fcpf_free_maintenance(){global $wpdb;
 echo '<section class="fcpf-card"><h2>Data Maintenance</h2><p>Choose how long to retain error logs, eligible detached audit records and obsolete cancelled order index records. All are kept indefinitely unless you select a retention period.</p>';
 $retention=FCPF_Free_Maintenance::settings();
 echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
 wp_nonce_field('fcpf_free_action');
 echo '<input type="hidden" name="action" value="fcpf_free_action"><input type="hidden" name="operation" value="save_retention"><div class="fcpf-grid">';
 foreach (['logs'=>['Error log retention','log_days'],'audit'=>['Detached audit retention','audit_days'],'orders'=>['Obsolete order index retention','order_days']] as $key=>$field) {
     echo '<div><label for="fcpf-retention-'.esc_attr($key).'"><strong>'.esc_html($field[0]).'</strong></label><p><select id="fcpf-retention-'.esc_attr($key).'" name="'.esc_attr($field[1]).'">';
     foreach (($key==='orders'?FCPF_Free_Maintenance::ORDER_PERIODS:FCPF_Free_Maintenance::PERIODS) as $days) {
         $label=$days ? sprintf('%d days',$days) : 'Keep indefinitely';
         echo '<option value="'.esc_attr((string)$days).'" '.selected($retention[$key],$days,false).'>'.esc_html($label).'</option>';
     }
     echo '</select></p></div>';
 }
 echo '</div><p>Cleanup runs daily through WP-Cron when a retention period is selected. Audit records associated with existing orders or active/submitted fulfillment remain protected. Deletion is permanent; export or back up records first. Large queues are processed in bounded batches.</p>';
 submit_button('Save retention settings','primary','submit',false);
 echo '</form>';
 $next=wp_next_scheduled(FCPF_Free_Maintenance::HOOK);
 $retention_last=(array)get_option('fcpf_free_retention_last',[]);
 echo '<p>Next scheduled maintenance check: '.esc_html($next?wp_date('Y-m-d H:i',$next):'Not scheduled; check WP-Cron').'</p>';
 if(!empty($retention_last['at']))echo '<p>Last retention run: '.esc_html(wp_date('Y-m-d H:i',(int)$retention_last['at'])).' — '.esc_html((string)($retention_last['message']??'')).'</p>';
 fcpf_free_form('run_retention','Run saved retention now');
 echo '<hr><h3>Immediate manual maintenance</h3>';
 // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Manual maintenance displays current counts from connector-owned custom tables.
 foreach(['Error logs'=>FCPF_Logger::table(),'Order records'=>FCPF_Order_Store::table(),'Order audit records'=>FCPF_Audit::table()] as $label=>$table){$count=$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i',$table));echo '<p>'.esc_html($label).': <strong>'.esc_html($count===null?'Unavailable':(string)$count).'</strong></p>';}
 $last=(int)get_option('fcpf_free_last_maintenance',0);echo '<p>Last successful order maintenance: '.esc_html($last?wp_date('Y-m-d H:i',$last):'Not yet run').'</p><p>Only cancelled, unsubmitted orphan records older than 90 days with no audit history are eligible. Existing orders, tracking, mappings and audit history are retained. Up to 500 records per run.</p>';
 fcpf_free_form('clean_orders','Clean Eligible Order Data');fcpf_free_form('clear_logs','Clear Error Logs');echo '</section>';
}
function fcpf_free_support(array $r){
 // Do not export arbitrary supplier text or context: it can contain personal information.
 $sub=sanitize_key((string)($r['subsystem']??'general'));$id=(int)($r['id']??0);
 $body="SyncFluently ".FCPF_VERSION."\nLog reference: ".$id."\nSubsystem: ".$sub."\nTime (UTC): ".gmdate('Y-m-d H:i:s',(int)$r['time'])."\n\nDescribe the issue and add any relevant non-sensitive error codes here:\n";
 echo '<details><summary>Support report</summary><p>Review the report before sending. Do not include credentials or customer information. Add the relevant error code manually if needed.</p><textarea readonly rows="7" style="width:100%">'.esc_textarea($body).'</textarea><p><a class="button" href="'.esc_attr('mailto:support@printfluently.com?subject='.rawurlencode('SyncFluently error #'.$id).'&body='.rawurlencode($body)).'">Send to Support</a> <button type="button" class="button fcpf-print-report" data-report="'.esc_attr($body).'">Print / Save PDF</button></p></details>';
}

function fcpf_free_shipping_settings(): void {
 $settings=FCPF_API::settings();
 echo '<section class="fcpf-card fcpf-shipping-guide"><details><summary><span><strong>Must Read: Printful Shipping Information</strong><small>Shipping availability, timing, restrictions and live-rate behavior</small></span><span class="fcpf-guide-action">Read Guide</span></summary><div class="fcpf-shipping-guide-body"><p><strong>Fulfillment comes first.</strong> Production time precedes dispatch and may not be included in delivery estimates.</p><p><strong>Standard Shipping.</strong> The connector requests Printful STANDARD for the actual cart and address. Printful may label this live service “Flat Rate.”</p><p><strong>Express and Standard DDP.</strong> Offered only when Printful returns eligible services for the cart and destination. A recipient telephone number may be required.</p><p><strong>International orders.</strong> Customs, duties and destination restrictions can apply. Availability depends on the products and destination.</p><p><strong>Live rates.</strong> Complete recipient information improves quotes. US, Canada and Australia require a state or province for rate estimates.</p><p><strong>Choose your shipping options.</strong> Enable one or more services and save. For free-only shipping, enable Free Shipping and turn off all three paid services. Free Shipping requires an eligible Standard quote even when the paid Standard switch is off. You pay the supplier shipping cost. If free and paid services are enabled together, customers can choose among eligible options. Turn all four switches off and save to let FluentCart manage customer shipping instead. Configure native shipping rates first. Paid-order fulfillment and tracking continue; supplier shipping charges still apply.</p><p><strong>Mixed carts.</strong> Independent FluentCart physical products retain their own shipping rules. Digital products do not require physical shipping.</p></div></details></section>';
 echo '<section class="fcpf-card fcpf-shipping-settings"><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
 wp_nonce_field('fcpf_free_action');echo '<input type="hidden" name="action" value="fcpf_free_action"><input type="hidden" name="operation" value="save_shipping"><div class="fcpf-shipping-heading"><div><div class="fcpf-section-kicker">Checkout</div><h2>Customer Shipping <button type="button" class="fcpf-info-button" aria-label="About Customer Shipping" data-info="These options apply to connector-managed products. Independent FluentCart products retain their own shipping rules. Enable services and save, or turn them all off to use FluentCart shipping. Free Shipping can be offered alone or alongside eligible paid services. Live paid-order submission and customer tracking remain automatic. Test-mode orders are not sent to production.">i</button></h2></div><button type="submit" class="button button-primary">Save Settings</button></div><div class="fcpf-shipping-tiles">';
 $options=['standard_shipping_enabled'=>['Printful Standard Shipping','Requests live STANDARD rates for mapped items and the delivery address.'],'free_shipping_enabled'=>['Free Shipping','Offers zero-cost Standard shipping when a live Standard quote is available, even if the paid Standard switch is off. Enable only this option for free-only shipping, or combine it with paid options. You still pay Printful shipping; independent FluentCart products may incur separate charges.'],'express_shipping_enabled'=>['Printful Express Shipping','Offers live expedited rates when available. A recipient phone number may be required.'],'ddp_shipping_enabled'=>['Printful Standard DDP','Offers Delivered Duty Paid rates when available for the cart and destination. A recipient phone number may be required.']];
 foreach($options as $key=>$option){echo '<div class="fcpf-shipping-tile"><span aria-hidden="true">↗</span><label for="'.esc_attr($key).'" class="fcpf-shipping-name">'.esc_html($option[0]).'</label><button type="button" class="fcpf-info-button" aria-label="About '.esc_attr($option[0]).'" data-info="'.esc_attr($option[1]).'">i</button><label class="fcpf-free-switch"><input id="'.esc_attr($key).'" aria-label="'.esc_attr($option[0]).'" role="switch" type="checkbox" name="'.esc_attr($key).'" value="1" '.checked(!empty($settings[$key]),true,false).'><span class="fcpf-free-slider"></span></label></div>';}
 echo '</div><p><strong>Current mode:</strong> '.($settings['shipping_disabled']?'FluentCart customer shipping':'Connector customer shipping').'. Turn all four switches off and save to use FluentCart shipping. Configure native rates and test checkout before accepting new orders. Supplier shipping charges and automatic live-order fulfillment still apply.</p></form></section>';
}

/** Read-only discovery of connector orders, including those never indexed for fulfillment. */
function fcpf_free_order_visibility(){
 global $wpdb;
 $items=$wpdb->prefix.'fct_order_items';$orders=$wpdb->prefix.'fct_orders';$idx=FCPF_Order_Store::table();
 // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect current FluentCart schema before discovering unindexed orders.
 $columns=$wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i',$items),0);
 echo '<section class="fcpf-card"><h2>Fulfillment orders</h2><p>Includes existing FluentCart orders associated with verified Printful products. Viewing this list never submits an order.</p>';
 if(!$columns||$wpdb->last_error||!in_array('order_id',$columns,true)){echo '<p>Unable to verify order item schema. Review FluentCart orders directly.</p></section>';return;}
 $parts=[];$args=[];$maps=FCPF_Mapping::all();$vids=array_values(array_filter(array_map('intval',array_keys($maps))));
 foreach(['post_id','product_id'] as $c)if(in_array($c,$columns,true)){$parts[]="EXISTS (SELECT 1 FROM %i pm WHERE pm.post_id=oi.%i AND pm.meta_key='_fcpf_printful_product_id' AND CAST(pm.meta_value AS UNSIGNED)>0)";array_push($args,$wpdb->postmeta,$c);}
 foreach(['object_id','variation_id'] as $c)if(in_array($c,$columns,true)&&$vids){$parts[]="oi.%i IN (".implode(',',array_fill(0,count($vids),'%d')).")";$args=array_merge($args,[$c],$vids);}
 $where=['(ix.order_id IS NOT NULL'.($parts?" OR EXISTS (SELECT 1 FROM %i oi WHERE oi.order_id=fc.id AND (".implode(' OR ',$parts)."))":'').')'];
 if($parts)$args=array_merge([$items],$args);
 $filter=sanitize_key(wp_unslash($_GET['status']??''));$search=sanitize_text_field(wp_unslash($_GET['s']??''));$n=max(1,absint($_GET['paged']??1)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filtering or escaped notice display; mutations use separate nonce-protected handlers.
 $filters=[''=>'All orders','not_submitted'=>'Not submitted','sent'=>'Submitted','error'=>'Failed','scheduled'=>'Scheduled','awaiting_approval'=>'Held for review','manual_fulfillment'=>'Manual fulfillment','cancelled'=>'Cancelled'];
 if(!isset($filters[$filter]))$filter='';
 fcpf_free_filter('fcpf-free-orders',$search,$filter,$filters);
 if($filter==='cancelled'){$where[]="(fc.status IN (%s,%s) OR ix.state=%s)";array_push($args,'canceled','cancelled','cancelled');}elseif($filter!==''){$where[]="COALESCE(ix.state,'not_submitted')=%s";$args[]=$filter;}
 if($search!==''){$like='%'.$wpdb->esc_like($search).'%';$where[]='(CAST(fc.id AS CHAR) LIKE %s OR fc.invoice_no LIKE %s OR CAST(ix.printful_order_id AS CHAR) LIKE %s)';array_push($args,$like,$like,$like);}
 $base=" FROM %i fc LEFT JOIN %i ix ON ix.order_id=fc.id WHERE ".implode(' AND ',$where);
 $args=array_merge([$orders,$idx],$args);
 
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed schema-checked clauses and generated placeholders; all identifiers and values are prepared. Live order discovery joins FluentCart and connector tables.
        $total=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*)'.$base,$args));
 
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed schema-checked clauses and generated placeholders; all identifiers and values are prepared. Live order discovery includes unindexed orders.
        $rows=$wpdb->get_results($wpdb->prepare('SELECT fc.id,fc.invoice_no,fc.status,fc.payment_status,ix.state,ix.printful_order_id,ix.printful_status'.$base.' ORDER BY fc.id DESC LIMIT %d OFFSET %d',array_merge($args,[50,($n-1)*50])),ARRAY_A);
 if($wpdb->last_error){echo '<p>Unable to load order visibility. Review FluentCart orders directly.</p></section>';return;}
 $order_models=[];if($rows){foreach(\FluentCart\App\Models\Order::query()->with(['order_items'])->whereIn('id',array_map('intval',array_column($rows,'id')))->get() as $model)$order_models[(int)$model->id]=$model;}
 $latest=FCPF_Audit::latest_for_orders(array_map('intval',array_column((array)$rows,'id')));
 echo '<table class="widefat striped"><tr><th>Order</th><th>FluentCart status</th><th>Payment</th><th>Fulfillment</th><th>Printful order</th><th>Supplier status</th><th>Last activity</th><th>Action</th></tr>';
 foreach((array)$rows as $o){$id=(int)$o['id'];$model=$order_models[$id]??null;$state=$model?(string)$model->getMeta('fcpf_transmission_state','not_submitted'):(string)($o['state']??'not_submitted');echo '<tr><td>#'.esc_html($id).' '.esc_html($o['invoice_no']).'</td><td>'.esc_html($o['status']).'</td><td>'.esc_html($o['payment_status']).'</td><td>'.esc_html($state?:'Not submitted').'</td><td>'.esc_html($o['printful_order_id']??'—').'</td><td>'.esc_html($o['printful_status']??'—').'</td><td>';if(isset($latest[$id])){$entry=$latest[$id];echo esc_html(ucfirst(str_replace('_',' ',$entry['action'])).' — '.$entry['result']).'<br><small>'.esc_html(wp_date('Y-m-d H:i',(int)$entry['created_at'])).'</small>';}else echo '—';echo '</td><td>';if($model && !(int)$model->getMeta('fcpf_printful_order_id',0) && in_array($state,['error','scheduled','awaiting_approval','not_submitted','sending',''],true)){
    $custom=FCPF_Orders::requires_manual_fulfillment($model);
    if($custom)echo '<p>Existing customization — review original artwork and supplier drafts manually.</p>';
    if(!$custom && !FCPF_Orders::payment_error($model))fcpf_free_form(in_array($state,['scheduled','awaiting_approval'],true)?'release_existing':'retry',in_array($state,['scheduled','awaiting_approval'],true)?'Release existing hold':'Submit / reconcile',['order_id'=>$id]);
    if($state!=='sending')fcpf_free_form('manual_fulfillment','Manage manually',['order_id'=>$id]);
 }else echo 'Review in FluentCart';echo '</td></tr>';}
 if(!$rows)echo '<tr><td colspan="8">No matching fulfillment orders found.</td></tr>';echo '</table>';if($n>1)echo '<a href="'.esc_url(add_query_arg('paged',$n-1)).'">Previous</a> ';if($n*50<$total)echo '<a href="'.esc_url(add_query_arg('paged',$n+1)).'">Next</a>';echo '</section>';
}

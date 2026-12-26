<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_Webhooks {
    private static ?self $instance=null;
    public static function instance():self{return self::$instance??=new self();}
    private function __construct(){add_action('rest_api_init',[$this,'routes']);}
    public function routes():void{register_rest_route('fcpf/v1','/webhook/(?P<secret>[A-Za-z0-9_-]+)',['methods'=>'POST','callback'=>[$this,'receive'],'permission_callback'=>[$this,'verify_request']]);}
    public function verify_request(WP_REST_Request $r) {
        $secret=(string)get_option('fcpf_webhook_secret','');
        return $secret!=='' && hash_equals($secret,(string)$r['secret']) && FCPF_OAuth::is_connected()
            ? true : new WP_Error('fcpf_webhook_denied','Invalid webhook authorization.',['status'=>403]);
    }
    public static function url():string{return rest_url('fcpf/v1/webhook/'.(string)get_option('fcpf_webhook_secret'));}
    public static function ensure_registered(){if(!FCPF_OAuth::is_connected())return new WP_Error('connection','Connect Printful first.');$r=FCPF_API::post('webhooks',['url'=>self::url(),'types'=>['order_created','order_failed','order_canceled','order_put_hold','order_put_hold_approval','order_remove_hold','package_shipped','package_returned']]);if(is_wp_error($r)){update_option('fcpf_webhook_last_error',$r->get_error_message(),false);return$r;}update_option('fcpf_webhook_registered_at',time(),false);delete_option('fcpf_webhook_last_error');return$r;}
    /**
     * Process each Printful delivery once. A database advisory lock serializes
     * identical deliveries; the completed marker is written only after success.
     */
    public function receive(WP_REST_Request $r): WP_REST_Response {
        $configured_secret=(string)get_option('fcpf_webhook_secret','');
        if ($configured_secret==='' || !hash_equals($configured_secret, (string) $r['secret']) || !FCPF_OAuth::is_connected()) {
            return new WP_REST_Response(['ok' => false], 403);
        }
        $payload = $r->get_json_params();
        if (!is_array($payload) || empty($payload['type'])) {
            return new WP_REST_Response(['ok' => false], 400);
        }
        // Match the event types registered with Printful. Unsupported events must
        // never reach the order update or webhook completion marker.
        $type = sanitize_key((string) $payload['type']);
        $supported_types = [
            'order_created', 'order_failed', 'order_canceled',
            'order_put_hold', 'order_put_hold_approval', 'order_remove_hold',
            'package_shipped', 'package_returned',
        ];
        if (!in_array($type, $supported_types, true)) {
            return new WP_REST_Response(['ok' => false, 'unsupported_event' => true], 400);
        }
        if (!isset($payload['data']) || !is_array($payload['data'])) {
            return new WP_REST_Response(['ok' => false], 400);
        }
        $data = $payload['data'];
        $hash = md5(wp_json_encode([$type, $payload['created'] ?? 0, $data]));
        $completed_key = 'fcpf_rc9_wh_' . $hash; // Keep existing completion markers compatible.
        $lock_name = 'fcpf_wh_' . $hash;
        global $wpdb;
        // A busy/failed lock must not acknowledge a delivery as processed.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory locks are connection-scoped atomic operations; cached results cannot acquire or release a lock.
        $acquired = (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock_name));
        if ($acquired !== 1) {
            return new WP_REST_Response(['ok' => false, 'retry' => true], 503);
        }
        try {
            if (get_transient($completed_key)) {
                return new WP_REST_Response(['ok' => true, 'duplicate' => true], 200);
            }
            $pf = (array) ($data['order'] ?? []);
            if ($pf) {
                if (!FCPF_Orders::webhook_order_matches($pf)) {
                    return new WP_REST_Response(['ok'=>false,'message'=>'Unknown fulfillment reference.'],400);
                }
                if (!FCPF_Orders::update_remote($pf)) {
                    throw new RuntimeException('Could not persist fulfillment order update.');
                }
            }
            if (!$pf && in_array($type, ['order_created','order_put_hold','order_put_hold_approval','order_remove_hold','order_failed','order_canceled','package_returned','package_shipped'],true)) {
                return new WP_REST_Response(['ok'=>false,'message'=>'Missing fulfillment order.'],400);
            }
            if (in_array($type, ['order_put_hold', 'order_put_hold_approval', 'order_remove_hold', 'order_failed', 'order_canceled', 'package_returned'], true)) {
                FCPF_Orders::webhook_attention($type, $data);
            }
            if ($type === 'package_shipped') {
                $external = (string) ($pf['external_id'] ?? '');
                if (preg_match('/^fc_(\d+)$/', $external, $matches)) {
                    FCPF_Orders::tracking((int) $matches[1], (array) ($data['shipment'] ?? []));
                }
            }
            // Only acknowledge completion after all handlers have returned.
            if (!set_transient($completed_key, 1, DAY_IN_SECONDS)) {
                throw new RuntimeException('Could not persist webhook completion marker.');
            }
            update_option('fcpf_webhook_last_received_at', time(), false);
            
            return new WP_REST_Response(['ok' => true], 200);
        } catch (Throwable $error) {
            FCPF_Logger::write('error', 'Printful webhook processing failed', [
                'subsystem' => 'webhooks', 'type' => $type,
                'message' => sanitize_text_field($error->getMessage()),
            ]);
            return new WP_REST_Response(['ok' => false, 'retry' => true], 500);
        } finally {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory locks are connection-scoped atomic operations; cached results cannot acquire or release a lock.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
        }
    }
}

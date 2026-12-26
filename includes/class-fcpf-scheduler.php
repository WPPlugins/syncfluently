<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_Scheduler {
    private static ?self $instance = null;
    public static function instance(): self { return self::$instance ??= new self(); }
    private function __construct() {}
    public static function cancel_order(int $orderId): void {
        wp_clear_scheduled_hook('fcpf_rc9_submit_order', [$orderId]);
    }
    public static function events(): array {
        $out = [];
        $cron = _get_cron_array();
        if (!is_array($cron)) return $out;
        foreach ($cron as $timestamp => $hooks) {
            if (empty($hooks['fcpf_rc9_submit_order']) || !is_array($hooks['fcpf_rc9_submit_order'])) continue;
            foreach ($hooks['fcpf_rc9_submit_order'] as $event) {
                $args = (array)($event['args'] ?? []);
                $out[] = ['timestamp'=>(int)$timestamp,'order_id'=>(int)($args[0]??0)];
            }
        }
        usort($out, static fn($a,$b)=>$a['timestamp']<=>$b['timestamp']);
        return $out;
    }
    public static function health(): array {
        $events = self::events(); $now=time(); $due=0; $overdue=0; $oldest=0;
        foreach ($events as $event) { if ($event['timestamp'] <= $now) { $due++; if ($event['timestamp'] < $now-15*MINUTE_IN_SECONDS) { $overdue++; if (!$oldest || $event['timestamp']<$oldest) $oldest=$event['timestamp']; } } }
        return ['wp_cron_disabled'=>defined('DISABLE_WP_CRON')&&DISABLE_WP_CRON,'next_submission'=>$events?$events[0]['timestamp']:0,'cron_available'=>function_exists('wp_schedule_single_event'),'scheduled'=>count($events),'due'=>$due,'overdue'=>$overdue,'oldest_overdue'=>$oldest];
    }
}

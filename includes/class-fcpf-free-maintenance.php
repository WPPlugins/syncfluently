<?php
if (!defined('ABSPATH')) exit;

/** Local, merchant-controlled retention. No license or external service. */
final class FCPF_Free_Maintenance {
    private const OPTION = 'fcpf_free_retention';
    public const HOOK = 'fcpf_daily_cleanup';
    public const PERIODS = [0, 7, 14, 30, 60, 90, 180, 365];
    public const ORDER_PERIODS = [0, 90, 180, 365];

    public static function settings(): array {
        $saved = (array)get_option(self::OPTION, []);
        $result = [];
        foreach (['logs','audit','orders'] as $key) {
            $days = (int)($saved[$key] ?? 0);
            $result[$key] = in_array($days, $key==='orders'?self::ORDER_PERIODS:self::PERIODS, true) ? $days : 0;
        }
        return $result;
    }

    public static function save(int $logs, int $audit, int $orders=0) {
        if (!in_array($logs, self::PERIODS, true) || !in_array($audit, self::PERIODS, true) || !in_array($orders,self::ORDER_PERIODS,true)) {
            return new WP_Error('invalid_retention', 'Choose a valid retention period for each record type.');
        }
        update_option(self::OPTION, ['logs'=>$logs, 'audit'=>$audit,'orders'=>$orders], false);
        if (self::settings() !== ['logs'=>$logs, 'audit'=>$audit,'orders'=>$orders]) {
            return new WP_Error('retention_save_failed', 'Retention settings could not be saved.');
        }
        return 'Retention settings saved. Automatic deletion follows the selected periods.';
    }

    public static function boot(): void {
        add_action(self::HOOK, [__CLASS__, 'scheduled']);
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::HOOK);
        }
    }

    public static function scheduled(): void {
        $settings = self::settings();
        if ($settings['logs'] || $settings['audit'] || $settings['orders']) self::run();
    }

    /** @return string|WP_Error */
    public static function run() {
        $settings = self::settings();
        if (!$settings['logs'] && !$settings['audit'] && !$settings['orders']) return 'No automatic retention periods are selected. No records were removed.';
        if (!FCPF_Order_Store::ensure() || !FCPF_Audit::ensure() || !FCPF_Logger::ensure()) {
            return new WP_Error('retention_schema_failed', 'Storage is not ready. No cleanup was attempted.');
        }
        $logs = $settings['logs'] ? FCPF_Logger::purge($settings['logs']) : 0;
        $audit = !is_wp_error($logs) && $settings['audit'] ? FCPF_Audit::purge($settings['audit']) : 0;
        $error = is_wp_error($logs) ? $logs : (is_wp_error($audit) ? $audit : null);
        $orders = !$error && $settings['orders'] ? FCPF_Order_Store::manual_cleanup($settings['orders']) : 0;
        if (is_wp_error($orders)) $error=$orders;
        $message = $error ? $error->get_error_message() : sprintf('%d old log record(s), %d eligible audit record(s) and %d obsolete order index record(s) removed.', $logs, $audit, $orders);
        update_option('fcpf_free_retention_last', ['at'=>time(), 'success'=>!$error, 'message'=>$message], false);
        return $error ?: $message;
    }
}

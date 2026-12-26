<?php
if (!defined('ABSPATH')) exit;

/**
 * Verify connector-owned table schemas against the actual database, not just
 * the saved version number. Cache the result only for the current request.
 */
final class FCPF_Schema {
    private static $ready = [];

    private static function matches(string $table, array $columns, array $indexes): bool {
        global $wpdb;
        // Schema metadata must be read from the database, not the object cache.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the actual connector table.
        $fields = $wpdb->get_results($wpdb->prepare('SHOW FULL COLUMNS FROM %i', $table), ARRAY_A);
        if ($wpdb->last_error || !is_array($fields) || array_diff(array_keys($columns), array_column($fields, 'Field'))) return false;
        $actual_fields = array_column($fields, null, 'Field');
        foreach ($columns as $name => $definition) {
            $field = $actual_fields[$name];
            // MySQL and MariaDB may include integer display widths.
            $type = preg_replace('/\b(tinyint|smallint|mediumint|int|bigint)\(\d+\)/i', '$1', strtolower((string)$field['Type']));
            if ($type !== $definition[0] || ((string)$field['Null'] === 'YES') !== $definition[1]) return false;
            if ($definition[2] !== null) {
                $default = $field['Default'];
                if ($default === null || ((string)$default !== $definition[2] && (string)$default !== "'".$definition[2]."'")) return false;
            }
            if ($definition[3] && stripos((string)$field['Extra'], 'auto_increment') === false) return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the actual connector indexes.
        $rows = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $table), ARRAY_A);
        if ($wpdb->last_error || !is_array($rows)) return false;
        $actual = [];
        foreach ($rows as $row) {
            $name = (string)$row['Key_name'];
            $actual[$name]['unique'] = (int)$row['Non_unique'] === 0;
            $actual[$name]['columns'][(int)$row['Seq_in_index']] = (string)$row['Column_name'];
        }
        foreach ($indexes as $name => $index) {
            if (!isset($actual[$name])) return false;
            ksort($actual[$name]['columns']);
            if (array_values($actual[$name]['columns']) !== $index[0] ||
                $actual[$name]['unique'] !== $index[1]) return false;
        }
        return true;
    }

    public static function ensure(string $table, string $sql, string $option, string $version, array $columns, array $indexes, bool $force = false): bool {
        global $wpdb;
        if (!$force && array_key_exists($table, self::$ready)) return self::$ready[$table];

        // Do not emit SQL errors in activation output or on customer pages.
        // Restore the caller's database settings even if database creation fails.
        $previous = $wpdb->suppress_errors(true);
        try {
            $valid = self::matches($table, $columns, $indexes);
            if ($force || !$valid || (string)get_option($option, '') !== $version) {
                require_once ABSPATH . 'wp-admin/includes/upgrade.php';
                dbDelta($sql);
                $valid = self::matches($table, $columns, $indexes);
            }
            if (!$valid) {
                // Clear a stale success marker and retry on the next request.
                delete_option($option);
                return self::$ready[$table] = false;
            }
            update_option($option, $version, false);
            return self::$ready[$table] = true;
        } catch (Throwable $error) {
            // A database adapter may throw rather than return a failed query.
            // Never mark a failed or incomplete installation as successful.
            delete_option($option);
            return self::$ready[$table] = false;
        } finally {
            $wpdb->suppress_errors($previous);
        }
    }
}

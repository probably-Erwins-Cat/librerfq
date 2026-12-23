<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class SpamProtection
{
    public static function install(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'librerfq_rate_limits';
        dbDelta("CREATE TABLE {$table} (
            fingerprint char(64) NOT NULL,
            bucket bigint(20) unsigned NOT NULL,
            hits int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (fingerprint,bucket),
            KEY bucket (bucket)
        ) ENGINE=InnoDB {$wpdb->get_charset_collate()};");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            throw new \RuntimeException('Spam protection schema failed');
        }
        if (!wp_next_scheduled('librerfq_rate_cleanup')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'librerfq_rate_cleanup');
        }
    }

    public static function permit(string $email, string $session, string $ip): bool
    {
        global $wpdb;
        $table = $wpdb->prefix . 'librerfq_rate_limits';
        $bucket = intdiv(time(), 3600);
        $keys = ['session' => [$session, 10], 'email' => [strtolower($email), 10], 'ip' => [$ip, 30]];
        foreach ($keys as $kind => [$value,$limit]) {
            if ($value === '') {
                continue;
            }
            $key = hash_hmac('sha256', $kind . ':' . $value, wp_salt('nonce'));
            $ok = $wpdb->query($wpdb->prepare("INSERT INTO {$table} (fingerprint,bucket,hits) VALUES (%s,%d,1)
                ON DUPLICATE KEY UPDATE hits=hits+1", $key, $bucket));
            if ($ok === false) {
                return false;
            }
            $hits = $wpdb->get_var($wpdb->prepare("SELECT hits FROM {$table} WHERE fingerprint=%s AND bucket=%d", $key, $bucket));
            if ($hits === null || (int) $hits > $limit) {
                return false;
            }
        }
        self::cleanup();
        return true;
    }

    public static function cleanup(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'librerfq_rate_limits';
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE bucket<%d", intdiv(time(), 3600) - 24));
    }
}

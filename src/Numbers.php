<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

use RuntimeException;

defined('ABSPATH') || exit;

final class Numbers
{
    public const OPTION = 'librerfq_numbers';
    public const VERSION = '18';

    public static function install(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'librerfq_series';
        dbDelta("CREATE TABLE {$table} (
            series varchar(96) NOT NULL,
            settings varchar(160) NOT NULL,
            used bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (series)
        ) ENGINE=InnoDB {$wpdb->get_charset_collate()};");
        $requests = $wpdb->prefix . 'librerfq_requests';
        $ok = $wpdb->query("UPDATE {$requests} SET reference=CONCAT('RFQ-',IF(id<1000000,LPAD(id,6,'0'),id)) WHERE reference IS NULL");
        if ($ok === false || !$wpdb->get_var("SHOW TABLES LIKE '{$table}'") ||
            !$wpdb->get_row("SHOW INDEX FROM {$requests} WHERE Column_name='reference' AND Non_unique=0")) {
            throw new RuntimeException('LibreRFQ schema upgrade failed.');
        }
        add_option(self::OPTION, [
            'prefix' => 'RFQ', 'year' => true, 'month' => true, 'day' => false, 'separator' => '-',
            'length' => 3, 'mode' => 'random', 'seed' => wp_generate_password(20, false),
        ], '', false);
        update_option('librerfq_schema', self::VERSION, false);
    }

    public static function clean(array $in): array
    {
        $prefix = strtoupper(trim((string) ($in['prefix'] ?? '')));
        $seed = trim((string) ($in['seed'] ?? ''));
        $mode = $in['mode'] ?? null;
        $separator = $in['separator'] ?? null;
        $length = (int) ($in['length'] ?? 0);
        if (!preg_match('/^[A-Z0-9]{1,24}$/D', $prefix) || $length < 3 || $length > 6 ||
            !in_array($mode, ['random', 'digits', 'serial'], true) ||
            !in_array($separator, ['-', '_', ''], true) ||
            $seed === '' || strlen($seed) > 512 || preg_match('/[[:cntrl:]]/', $seed)) {
            throw new RuntimeException('Invalid settings');
        }
        return compact('prefix', 'seed', 'mode', 'separator', 'length') + [
            'year' => !empty($in['year']), 'month' => !empty($in['month']), 'day' => !empty($in['day']),
        ];
    }

    public static function seedLocked(): bool
    {
        global $wpdb;
        $used = $wpdb->get_var("SELECT 1 FROM {$wpdb->prefix}librerfq_series WHERE used > 0 LIMIT 1");
        return $wpdb->last_error !== '' || $used !== null;
    }

    private static function series(array $options): array
    {
        if ($options['separator'] === '/') {
            $options['separator'] = '-';
        }
        $parts = [$options['prefix']];
        $now = current_datetime();
        foreach (['year' => 'Y', 'month' => 'm', 'day' => 'd'] as $field => $format) {
            if ($options[$field]) {
                $parts[] = $now->format($format);
            }
        }
        $stem = implode($options['separator'], $parts) . $options['separator'];
        $seed = $options['seed'];
        $numeric = ctype_digit($seed) && strlen($seed) <= 18 ? (int) $seed : crc32($seed);
        $format = ['length' => $options['length'], 'mode' => $options['mode'],
            'seed' => $options['mode'] === 'serial' ? 0 : $numeric];
        return [$stem, $stem . ':' . $options['length'], $format];
    }

    private static function number(array $format, int $index): string
    {
        $len = $format['length'];
        if ($format['mode'] === 'serial') {
            if ($index >= 10 ** $len - 1) {
                throw new RuntimeException('Series exhausted');
            }
            return str_pad((string) ($index + 1), $len, '0', STR_PAD_LEFT);
        }
        $sequence = new ReferenceSequence($format['seed'], $len, $format['mode'] === 'digits');
        if ($index >= $sequence->capacity) {
            throw new RuntimeException('Series exhausted');
        }
        return $sequence->at($index);
    }

    public static function preview(array $options): array
    {
        global $wpdb;
        [$stem,$key,$format] = self::series($options);
        $stored = $wpdb->get_var($wpdb->prepare("SELECT settings FROM {$wpdb->prefix}librerfq_series WHERE series=%s", $key));
        $samples = [];
        for ($i = 0; $i < 5; ++$i) {
            $samples[] = $stem . self::number($format, $i);
        }
        return ['samples' => $samples, 'locked' => $stored !== null && $stored !== wp_json_encode($format)];
    }

    public static function next(): string
    {
        global $wpdb;
        [$stem,$key,$format] = self::series(get_option(self::OPTION));
        $table = $wpdb->prefix . 'librerfq_series';
        // A single atomic upsert reserves a distinct position per connection.
        // On returning to a previous prefix the original settings always win.
        while (true) {
            $ok = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$table} (series,settings,used) VALUES (%s,%s,LAST_INSERT_ID(1))
                 ON DUPLICATE KEY UPDATE used=LAST_INSERT_ID(used+1)",
                $key,
                wp_json_encode($format)
            ));
            if ($ok === false) {
                throw new RuntimeException('Cannot allocate reference');
            }
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT LAST_INSERT_ID() AS position_id,settings FROM {$table} WHERE series=%s",
                $key
            ));
            if (!$row || !$row->position_id) {
                throw new RuntimeException('Missing reference position');
            }
            $value = $stem . self::number(json_decode($row->settings, true, 512, JSON_THROW_ON_ERROR), (int) $row->position_id - 1);
            // Older codes or different layouts may overlap. Never reuse them.
            $found = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}librerfq_requests WHERE reference=%s",
                $value
            ));
            if ($wpdb->last_error) {
                throw new RuntimeException('Reference lookup failed');
            }
            if (!$found) {
                return $value;
            }
        }
    }
}

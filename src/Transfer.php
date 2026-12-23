<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;
require_once __DIR__ . '/HistoryTransfer.php';

final class Transfer
{
    private static function rows(array $post): iterable
    {
        if (($post['scope'] ?? '') === 'filtered') {
            $page = 1;
            do {
                $list = Requests::search(
                    sanitize_text_field($post['query'] ?? ''),
                    sanitize_key($post['status'] ?? ''),
                    $page
                );
                yield from $list['rows'];
            } while (++$page <= $list['pages']);
            return;
        }
        foreach (array_unique(array_map('absint', (array) ($post['ids'] ?? []))) as $id) {
            $row = Requests::find($id);
            if ($row) {
                yield $row;
            }
        }
    }

    /** Use an allowlist for reduced exports, including future snapshot fields. */
    public static function document(iterable $rows, bool $redact, bool $includeQuotes = true): array
    {
        $records = [];
        foreach ($rows as $row) {
            $s = $row['snapshot'];
            $record = ['status' => $row['status'], 'quote_revisions' => []];
            if ($redact) {
                $record['row_group'] = count($records) + 1;
                $record['snapshot'] = ['currency' => $s['currency'], 'items' => []];
                foreach ($s['items'] as $item) {
                    $record['snapshot']['items'][] = array_intersect_key($item, array_flip([
                        'sku', 'quantity', 'requested_quantity', 'unit_price', 'subtotal', 'total', 'tax',
                    ]));
                }
            } else {
                $record += ['request_id' => $row['reference'], 'created_utc' => $row['created_utc'],
                    'internal_notes' => $row['internal_notes'] ?? '', 'snapshot' => $s];
                if ($includeQuotes) {
                    $record['quote_revisions'] = QuoteTransfer::export((int) $row['id']);
                    $record += HistoryTransfer::export((int) $row['id']);
                }
            }
            $records[] = $record;
        }
        if (!$records) {
            throw new InvalidArgumentException(__('No requests selected.', 'librerfq'));
        }
        return ['schema' => 'librerfq.requests', 'schema_version' => '1.3', 'redacted' => $redact, 'requests' => $records];
    }

    private static function csvLine($file, array $fields): void
    {
        $cells = array_map(static function ($value) {
            $value = (string) $value;
            if (preg_match('/^[\s\p{Z}\p{Cf}]*[=+@\-＝＋＠－]|^[\t\r\n]/u', $value)) {
                return "'" . $value;
            }
            return $value;
        }, $fields);
        fputcsv($file, $cells, ';', '"', '', "\r\n");
    }

    public static function csv($file, array $doc): void
    {
        fwrite($file, "\xEF\xBB\xBF");
        $safe = $doc['redacted'];
        $head = $safe ? ['row_group'] : ['request_id', 'created_utc', 'company', 'first_name', 'last_name',
            'email', 'phone', 'customer_reference', 'billing_street', 'billing_extra', 'billing_postcode',
            'billing_city', 'billing_state', 'billing_country', 'shipping_company', 'shipping_street',
            'shipping_extra', 'shipping_postcode', 'shipping_city', 'shipping_state', 'shipping_country',
            'message', 'internal_notes', 'item_name'];
        self::csvLine($file, array_merge($head, ['status', 'sku', 'requested_quantity', 'cart_quantity', 'unit_price', 'currency']));
        foreach ($doc['requests'] as $record) {
            $s = $record['snapshot'];
            if (!$safe) {
                $c = $s['contact'];
                $b = $s['billing'];
                $a = $s['shipping'] ?? $b;
            }
            foreach ($s['items'] as $item) {
                $fields = $safe ? [$record['row_group']] : [
                    $record['request_id'], $record['created_utc'], $b['company'], $c['first_name'], $c['last_name'],
                    $c['email'], $c['phone'], $c['reference'], $b['address_1'], $b['address_2'], $b['postcode'],
                    $b['city'], $b['state'], $b['country'], $a['company'], $a['address_1'], $a['address_2'],
                    $a['postcode'], $a['city'], $a['state'], $a['country'], $s['message'], $record['internal_notes'], $item['name'],
                ];
                self::csvLine($file, array_merge($fields, [$record['status'], $item['sku'],
                    $item['requested_quantity'] ?? $item['quantity'], $item['quantity'],
                    str_replace('.', ',', (string) $item['unit_price']), $s['currency']]));
            }
        }
    }

    private static function check(bool $valid): void
    {
        if (!$valid) {
            throw new InvalidArgumentException(__('Invalid or incomplete request.', 'librerfq'));
        }
    }

    private static function strings(mixed $data, string $keys): void
    {
        self::check(is_array($data));
        foreach (explode(' ', $keys) as $key) {
            self::check(is_string($data[$key] ?? null));
        }
    }

    private static function validate(mixed $r): void
    {
        self::strings($r, 'request_id created_utc status internal_notes');
        self::check(is_array($r['quote_revisions'] ?? null));
        QuoteTransfer::validate($r['quote_revisions'], $r['request_id']);
        HistoryTransfer::validate($r, static fn ($previous) => self::validate($previous));
        self::check((bool) preg_match('~^[A-Za-z0-9_/-]{1,80}$~D', $r['request_id']));
        self::check(in_array($r['status'], ['received', 'review', 'quoted', 'closed'], true));
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $r['created_utc'], new \DateTimeZone('UTC'));
        self::check($date && $date->format('Y-m-d H:i:s') === $r['created_utc'] && (int) $date->format('Y') >= 1000);
        self::check(strlen($r['internal_notes']) <= 60000);
        $s = $r['snapshot'] ?? null;
        self::strings($s, 'locale message currency');
        self::check(($s['version'] ?? null) === 1 && is_array($s['totals'] ?? null));
        self::check((bool) preg_match('/^[A-Z]{3}$/D', $s['currency']) && (bool) preg_match('/^[a-z]{2,3}(_[a-zA-Z0-9]+)*$/D', $s['locale']));
        self::strings($s['contact'] ?? null, 'first_name last_name email reference phone');
        self::check((bool) is_email($s['contact']['email']) && trim($s['contact']['first_name']) !== '' && trim($s['contact']['last_name']) !== '');
        self::check(array_key_exists('shipping', $s));
        foreach ([$s['billing'] ?? null, $s['shipping'] ?? $s['billing'] ?? null] as $a) {
            self::strings($a, 'company first_name last_name address_1 address_2 postcode city state country');
            self::check((bool) preg_match('/^[A-Z]{2}$/D', $a['country']) && $a['city'] !== '' && $a['postcode'] !== '' && $a['address_1'] !== '');
        }
        self::check(!empty($s['items']) && is_array($s['items']) && array_is_list($s['items']));
        foreach ($s['items'] as $item) {
            self::strings($item, 'sku name');
            self::check(is_array($item['attributes'] ?? null));
            if (isset($item['custom'])) {
                self::check(is_bool($item['custom']) && (!$item['custom'] || ((int) ($item['product_id'] ?? 0) === 0 && (int) ($item['variation_id'] ?? 0) === 0)));
            }
            foreach ($item['attributes'] as $key => $v) {
                self::check(is_string($key) && is_string($v));
            }
            foreach (['product_id', 'variation_id', 'quantity', 'subtotal', 'total', 'tax'] as $key) {
                self::check(is_numeric($item[$key] ?? null) && is_finite((float) $item[$key]));
            }
            self::check(isset($item['unit_price']) && ($item['unit_price'] === '' || is_numeric($item['unit_price'])));
            self::check(!array_key_exists('unit_price_net', $item) || $item['unit_price_net'] === '' || (is_numeric($item['unit_price_net']) && is_finite((float) $item['unit_price_net']) && (float) $item['unit_price_net'] >= 0));
            $qty = array_key_exists('requested_quantity', $item) ? $item['requested_quantity'] : $item['quantity'];
            self::check($item['quantity'] >= 0 && is_numeric($qty) && is_finite((float) $qty) && $qty > 0);
        }
    }

    public static function canonical(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $part) {
            if (is_array($part)) {
                $value[$key] = self::canonical($part);
            }
        }
        return $value;
    }

    /** Validate the entire file before writing. Never trigger mail, orders or stock updates. */
    public static function restore(string $json, bool $correct = false): array
    {
        global $wpdb;
        $doc = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (($doc['schema'] ?? '') !== 'librerfq.requests' || !in_array($doc['schema_version'] ?? '', ['1.0', '1.1', '1.2', '1.3'], true) ||
            ($doc['redacted'] ?? true) !== false || !is_array($doc['requests'] ?? null) || !array_is_list($doc['requests'])) {
            throw new InvalidArgumentException(__('Select a full LibreRFQ JSON export.', 'librerfq'));
        }
        foreach ($doc['requests'] as $i => $r) {
            try {
                self::validate($r);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException('#' . ($i + 1) . ' · ' . $e->getMessage());
            }
        }
        $added = $skipped = $conflicts = $corrected = $quotesAdded = 0;
        $seen = [];
        $table = $wpdb->prefix . 'librerfq_requests';
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new RuntimeException();
        }
        try {
            foreach ($doc['requests'] as $r) {
                $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE reference=%s FOR UPDATE", $r['request_id']));
                if ($wpdb->last_error) {
                    throw new RuntimeException();
                }
                if ($existing) {
                    $current = Requests::find((int) $existing);
                    $stored = self::document([$current], false, false)['requests'][0];
                    $incoming = $r;
                    $incoming['quote_revisions'] = [];
                    unset($incoming['corrections'],$incoming['communication']);
                    if (self::canonical($stored) === self::canonical($incoming)) {
                        ++$skipped;
                        $quotesAdded += QuoteTransfer::restore((int) $existing, $r['quote_revisions']);
                        HistoryTransfer::restore((int) $existing, $r);
                    } elseif ($correct && !isset($seen[$existing]) && $stored['created_utc'] === $r['created_utc']
                        && $stored['request_id'] === $r['request_id']) {
                        $revision = (int) $current['revision'];
                        if ($wpdb->insert($table . '_history', [
                            'request_id' => $existing, 'revision' => $revision, 'saved_utc' => current_time('mysql', true),
                            'user_id' => get_current_user_id(), 'previous' => json_encode($stored, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        ]) !== 1) {
                            throw new RuntimeException();
                        }
                        $updated = $wpdb->update($table, [
                            'snapshot' => json_encode($r['snapshot'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                            'internal_notes' => $r['internal_notes'], 'status' => $r['status'], 'revision' => $revision + 1,
                        ], ['id' => $existing, 'revision' => $revision]);
                        if ($updated !== 1) {
                            throw new RuntimeException();
                        }
                        ++$corrected;
                        $quotesAdded += QuoteTransfer::restore((int) $existing, $r['quote_revisions']);
                        HistoryTransfer::restore((int) $existing, $r);
                    } else {
                        ++$conflicts;
                    }
                    $seen[$existing] = true;
                    continue;
                }
                $ok = $wpdb->insert($table, [
                    'reference' => $r['request_id'], 'created_utc' => $r['created_utc'], 'status' => $r['status'],
                    'internal_notes' => $r['internal_notes'],
                    'snapshot' => json_encode($r['snapshot'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
                if ($ok !== 1) {
                    throw new RuntimeException();
                }
                $newId = (int) $wpdb->insert_id;
                $seen[$newId] = true;
                $quotesAdded += QuoteTransfer::restore($newId, $r['quote_revisions']);
                HistoryTransfer::restore($newId, $r);
                ++$added;
            }
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException();
            }
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
        return ['rfq_added' => $added, 'rfq_skipped' => $skipped, 'rfq_conflicts' => $conflicts, 'rfq_corrected' => $corrected, 'rfq_quotes' => $quotesAdded];
    }

    public static function handle(): void
    {
        if (!current_user_can('manage_woocommerce') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('403', '', 403);
        }
        check_admin_referer('librerfq_transfer');
        $post = wp_unslash($_POST);
        $format = $post['format'] ?? '';
        try {
            if ($format === 'previous') {
                global $wpdb;
                $id = absint($post['request_id'] ?? 0);
                $revision = absint($post['revision'] ?? 0);
                $old = $wpdb->get_var($wpdb->prepare(
                    "SELECT previous FROM {$wpdb->prefix}librerfq_requests_history WHERE request_id=%d AND revision=%d",
                    $id,
                    $revision
                ));
                self::check((bool) $old);
                nocache_headers();
                header('Content-Type: application/json; charset=UTF-8');
                header('Content-Disposition: attachment; filename="librerfq-previous-' . $revision . '.json"');
                echo json_encode(['schema' => 'librerfq.requests', 'schema_version' => '1.0', 'redacted' => false,
                    'requests' => [json_decode($old, true, 64, JSON_THROW_ON_ERROR)]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                exit;
            }
            if ($format === 'import') {
                $file = $_FILES['document'] ?? [];
                if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                    throw new InvalidArgumentException(__('JSON upload failed.', 'librerfq'));
                }
                $counts = self::restore((string) file_get_contents($file['tmp_name']), isset($post['correct']));
                wp_safe_redirect(add_query_arg(['page' => 'librerfq-requests'] + $counts, admin_url('admin.php')), 303);
                exit;
            }
            self::check(in_array($format, ['json', 'csv'], true));
            $doc = self::document(self::rows($post), isset($post['redact']), $format === 'json');
            $filename = 'librerfq-' . ($doc['redacted'] ? 'reduced-' : 'full-') . gmdate('Ymd-His') . '.' . $format;
            nocache_headers();
            header('Content-Type: ' . ($format === 'csv' ? 'text/csv' : 'application/json') . '; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            if ($format === 'csv') {
                self::csv(fopen('php://output', 'wb'), $doc);
            } else {
                echo json_encode($doc, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            }
            exit;
        } catch (InvalidArgumentException $e) {
            wp_die(esc_html($e->getMessage()), '', ['response' => 400, 'back_link' => true]);
        } catch (\Throwable $e) {
            wp_die(__('Check file or database.', 'librerfq'), '', ['response' => 400, 'back_link' => true]);
        }
    }
}

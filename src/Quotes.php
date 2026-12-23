<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

/** Internal quote repository. Callers authorize access and validate commercial terms. */
final class Quotes
{
    public const OPTION = 'librerfq_quote_suffix';
    public const STYLES = ['numeric' => '01, 02, 03', 'alpha' => 'A, B, C', 'revision' => 'R01, R02, R03'];

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'librerfq_quotes';
    }

    public static function install(): void
    {
        global $wpdb;
        $table = self::table();
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            request_id bigint(20) unsigned NOT NULL,
            sequence_no int unsigned NOT NULL,
            reference varchar(128) NOT NULL,
            stem varchar(96) NOT NULL,
            suffix_style varchar(12) NOT NULL,
            status varchar(16) NOT NULL,
            edit_version bigint(20) unsigned NOT NULL DEFAULT 0,
            created_utc datetime NOT NULL,
            finalized_utc datetime DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL,
            reason text NOT NULL,
            snapshot longtext NOT NULL,
            preview_pdf longtext NULL,
            preview_pdf_de longtext NULL,
            preview_pdf_en longtext NULL,
            table_pdf_de longtext NULL,
            table_pdf_en longtext NULL,
            sent_pdf_de longtext NULL,
            sent_pdf_en longtext NULL,
            issued_pdf_de longtext NULL,
            issued_pdf_en longtext NULL,
            issued_pdf_extra longtext NULL,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            source_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            reminder_attempted_utc datetime DEFAULT NULL,
            decision varchar(12) DEFAULT NULL,
            decision_utc datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY case_sequence (request_id,sequence_no),
            UNIQUE KEY quote_reference (reference)
        ) ENGINE=InnoDB {$wpdb->get_charset_collate()};");
        foreach (['case_sequence', 'quote_reference'] as $index) {
            if (!$wpdb->get_row($wpdb->prepare("SHOW INDEX FROM {$table} WHERE Key_name=%s AND Non_unique=0", $index))) {
                throw new RuntimeException('LibreRFQ quote schema failed.');
            }
        }
        if (!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'reminder_attempted_utc'")) {
            throw new RuntimeException('Reminder schema failed.');
        }
        if (!$wpdb->get_row("SHOW COLUMNS FROM {$table} LIKE 'decision'")) {
            throw new RuntimeException('Decision schema failed.');
        }
        $log = $wpdb->prefix . 'librerfq_messages';
        dbDelta("CREATE TABLE {$log} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            request_id bigint(20) unsigned NOT NULL,
            quote_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_utc datetime NOT NULL,
            recipient varchar(254) NOT NULL,
            kind varchar(24) NOT NULL,
            languages text NULL,
            success tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY request_id (request_id)
        ) ENGINE=InnoDB {$wpdb->get_charset_collate()};");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($log))) !== $log) {
            throw new RuntimeException('Communication schema failed.');
        }
        foreach ([$table => 'issued_pdf_extra', $log => 'languages'] as $name => $column) {
            if (!$wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM {$name} LIKE %s", $column))) {
                throw new RuntimeException('Language archive schema failed.');
            }
        }
    }

    public static function suffix(string $style, int $number): string
    {
        if (!isset(self::STYLES[$style]) || $number < 1) {
            throw new InvalidArgumentException('Invalid suffix');
        }
        if ($style !== 'alpha') {
            return ($style === 'revision' ? 'R' : '') . sprintf('%02d', $number);
        }
        $letters = '';
        while ($number > 0) {
            --$number;
            $letters = chr(65 + $number % 26) . $letters;
            $number = intdiv($number, 26);
        }
        return $letters;
    }

    private static function read(string $where, int $value): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE ' . $where . ' ORDER BY sequence_no DESC LIMIT 1',
            self::table(),
            $value
        ), ARRAY_A);
        if ($wpdb->last_error) {
            throw new RuntimeException('Quote lookup failed');
        }
        if (!$row) {
            return null;
        }
        $row['snapshot'] = json_decode($row['snapshot'], true, 512, JSON_THROW_ON_ERROR);
        return $row;
    }

    public static function find(int $id): ?array
    {
        return self::read('id=%d', $id);
    }

    public static function latest(int $requestId): ?array
    {
        return self::read('request_id=%d', $requestId);
    }

    public static function initial(array $request): array
    {
        QuoteCalculation::loadCartFunctions();
        $s = $request['snapshot'];
        $data = array_intersect_key($s, array_flip(['locale', 'currency', 'contact', 'billing', 'shipping']));
        $data['version'] = 1;
        $data['request_reference'] = $request['reference'];
        $data['items'] = [];
        foreach ($s['items'] as $item) {
            // Cart line totals may describe different quantities. Recalculate before issue.
            $line = array_intersect_key($item, array_flip(['custom', 'product_id', 'variation_id', 'attributes', 'sku', 'name', 'unit_price', 'tax_class']));
            $line['quantity'] = $item['requested_quantity'] ?? $item['quantity'];
            $line['unit_price'] = $item['unit_price_net'] ?? (wc_prices_include_tax() ? '' : $item['unit_price']);
            $line['discount_percent'] = '0';
            $line['tax_percent'] = '';
            if (!empty($line['custom'])) {
                $line['tax_class'] = '';
            }
            $productId = (int) (($line['variation_id'] ?? 0) ?: ($line['product_id'] ?? 0));
            $product = $productId ? wc_get_product($productId) : false;
            if ($product && empty($line['custom']) && wc_tax_enabled()) {
                $customer = new \WC_Customer(0, false);
                foreach (['billing' => $s['billing'], 'shipping' => $s['shipping'] ?? $s['billing']] as $kind => $address) {
                    foreach (['country', 'state', 'postcode', 'city'] as $field) {
                        $setter = 'set_' . $kind . '_' . $field;
                        $customer->$setter($address[$field] ?? '');
                    }
                }
                $rates = $product->is_taxable() ? \WC_Tax::get_rates($product->get_tax_class(), $customer) : [];
                if (!$product->is_taxable()) {
                    $line['tax_percent'] = '0';
                } elseif (count($rates) === 1 && (reset($rates)['compound'] ?? 'no') === 'no') {
                    $line['tax_percent'] = (string) reset($rates)['rate'];
                }
            }
            foreach (I18n::languages() as $key => $locale) {
                if ($key === I18n::key($s['locale'])) {
                    continue;
                }
                $name = apply_filters('librerfq_product_name', $line['name'], $productId, $locale);
                if (is_string($name) && trim($name) !== '' && $name !== $line['name']) {
                    $line['name_translations'][$key] = sanitize_text_field($name);
                }
            }
            $data['items'][] = $line;
        }
        $data['terms'] = [
            'discount_percent' => '0', 'early_payment_percent' => '0', 'early_payment_days' => null,
            'payment' => '', 'delivery' => '', 'shipping_cost' => null, 'shipping_tax_percent' => '', 'valid_until' => null, 'special_terms' => '',
            'decimals' => (int) ($s['currency_decimals'] ?? 2),
        ];
        $data['terms'] = array_replace($data['terms'], Automation::defaults($s['locale']));
        return $data;
    }

    /** Pass the expected latest finalized ID for a revision, or null for the first draft. */
    public static function draft(int $requestId, ?int $previousId = null, string $reason = ''): int
    {
        global $wpdb;
        $request = Requests::find($requestId);
        if (!$request) {
            throw new InvalidArgumentException('Unknown request');
        }
        $last = self::latest($requestId);
        if ($last) {
            if ($last['status'] !== 'final' || (int) $last['id'] !== $previousId) {
                throw new RuntimeException('Open draft or stale revision');
            }
            $data = self::withCurrentContact($last['snapshot'], $request['snapshot']);
            $data['terms']['valid_until'] = null;
            $stem = $last['stem'];
            $style = $last['suffix_style'];
            $sequence = (int) $last['sequence_no'] + 1;
        } else {
            if ($previousId !== null) {
                throw new InvalidArgumentException('Unknown previous revision');
            }
            $data = self::initial($request);
            $stem = 'QUO-' . preg_replace('/^RFQ[-_]/', '', $request['reference']);
            $style = get_option(self::OPTION, 'numeric');
            $sequence = 1;
        }
        $suffix = self::suffix($style, $sequence);
        // Keep the familiar stem when possible. A different request prefix may collide.
        foreach (array_unique([$stem, 'QUO-' . $request['reference']]) as $candidate) {
            if ($last && $candidate !== $stem) {
                break;
            }
            $ref = $candidate . '-' . $suffix;
            $used = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE reference=%s', self::table(), $ref));
            if ($wpdb->last_error) {
                throw new RuntimeException('Reference check failed');
            }
            if ($used) {
                continue;
            }
            $ok = $wpdb->insert(self::table(), [
                'request_id' => $requestId, 'sequence_no' => $sequence, 'reference' => $ref,
                'stem' => $candidate, 'suffix_style' => $style, 'status' => 'draft',
                'created_utc' => current_time('mysql', true), 'created_by' => get_current_user_id(),
                'reason' => sanitize_textarea_field($reason),
                'snapshot' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
            if ($ok !== 1) {
                throw new RuntimeException('Draft creation failed. Reload the latest revision.');
            }
            return (int) $wpdb->insert_id;
        }
        throw new RuntimeException('Quote reference already allocated');
    }

    private static function withCurrentContact(array $data, array $request): array
    {
        $location = static fn (array $address): array => array_intersect_key($address, array_flip(['address_1', 'address_2', 'postcode', 'city', 'state', 'country']));
        if ($location($data['billing']) != $location($request['billing']) ||
            $location($data['shipping'] ?? $data['billing']) != $location($request['shipping'] ?? $request['billing'])) {
            $data['terms']['shipping_cost'] = null;
            $data['terms']['shipping_tax_percent'] = '';
            unset($data['terms']['shipping_method'],$data['terms']['shipping_method_id'],$data['terms']['shipping_instance_id']);
            foreach ($data['items'] as &$item) {
                $item['tax_percent'] = '';
            }
            unset($item);
        }
        foreach (['contact', 'billing', 'shipping'] as $field) {
            $data[$field] = $request[$field];
        }
        return $data;
    }

    /** Keep editable drafts synchronized without changing finalized revisions. */
    public static function syncContact(int $requestId): void
    {
        $quote = self::latest($requestId);
        if (!$quote || $quote['status'] !== 'draft') {
            return;
        }
        $request = Requests::find($requestId);
        if (!$request) {
            throw new RuntimeException('Request lookup failed.');
        }
        $data = self::withCurrentContact($quote['snapshot'], $request['snapshot']);
        if ($data !== $quote['snapshot'] && !self::save((int) $quote['id'], (int) $quote['edit_version'], $data, $quote['reason'])) {
            throw new RuntimeException('Draft contact update failed.');
        }
    }

    /** Update only a draft at its expected edit version. No order or email is triggered. */
    public static function save(int $id, int $version, array $data, string $reason): bool
    {
        global $wpdb;
        $old = self::find($id);
        if (!$old || $old['status'] !== 'draft' || (int) $old['edit_version'] !== $version) {
            return false;
        }
        if (($data['version'] ?? null) !== 1 || ($data['request_reference'] ?? null) !== $old['snapshot']['request_reference']
            || empty($data['items']) || !is_array($data['items']) || !is_array($data['terms'] ?? null)) {
            throw new InvalidArgumentException('Invalid quote snapshot');
        }
        $changed = $wpdb->update(self::table(), [
            'snapshot' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'reason' => sanitize_textarea_field($reason), 'edit_version' => $version + 1,
        ], ['id' => $id, 'status' => 'draft', 'edit_version' => $version]);
        if ($changed === false) {
            throw new RuntimeException('Quote update failed');
        }
        return $changed === 1;
    }

    /** Freeze content only. Delivery and PDF generation are separate steps. */
    public static function freeze(int $id, int $version): bool
    {
        global $wpdb;
        $changed = $wpdb->update(self::table(), [
            'status' => 'final', 'finalized_utc' => current_time('mysql', true), 'edit_version' => $version + 1,
        ], ['id' => $id, 'status' => 'draft', 'edit_version' => $version]);
        if ($changed === false) {
            throw new RuntimeException('Quote finalization failed');
        }
        if ($changed === 1) {
            Integration::notify('librerfq_quote_finalized', $id);
        }
        return $changed === 1;
    }
    public static function ready(array $quote): bool
    {
        return self::missingFields($quote) === [];
    }

    /** A timely recorded acceptance remains usable after the offer expires. */
    public static function readyForOrder(array $quote): bool
    {
        $missing = self::missingFields($quote);
        $validUntil = $quote['snapshot']['terms']['valid_until'] ?? '';
        if (($quote['decision'] ?? '') === 'accepted' && !empty($quote['decision_utc']) && $validUntil !== '' &&
            get_date_from_gmt($quote['decision_utc'], 'Y-m-d') <= $validUntil) {
            $missing = array_diff($missing, ['valid_until']);
        }
        return !$missing && ($quote['decision'] ?? '') !== 'declined';
    }

    public static function missingFields(array $quote): array
    {
        $s = $quote['snapshot'];
        $terms = $s['terms'];
        $missing = [];
        if ($terms['shipping_cost'] === null || !is_numeric($terms['shipping_cost']) || (float) $terms['shipping_cost'] < 0) {
            $missing[] = 'shipping_cost';
        }
        if ((float) ($terms['shipping_cost'] ?? 0) > 0 && (!is_numeric($terms['shipping_tax_percent'] ?? 19) || (float) ($terms['shipping_tax_percent'] ?? 19) < 0 || (float) ($terms['shipping_tax_percent'] ?? 19) > 100)) {
            $missing[] = 'shipping_tax_percent';
        }
        foreach (['discount_percent', 'early_payment_percent'] as $field) {
            if (!is_numeric($terms[$field] ?? null) || (float) $terms[$field] < 0 || (float) $terms[$field] > 100) {
                $missing[] = $field;
            }
        }
        if ((float) ($terms['early_payment_percent'] ?? 0) > 0 && !filter_var($terms['early_payment_days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]])) {
            $missing[] = 'early_payment_days';
        }
        $validUntil = $terms['valid_until'] ?? null;
        $date = is_string($validUntil) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $validUntil) : false;
        if (!$date || $date->format('Y-m-d') !== $validUntil || $validUntil < wp_date('Y-m-d')) {
            $missing[] = 'valid_until';
        }
        if (trim($terms['payment']) === '') {
            $missing[] = 'payment';
        }
        if (trim($terms['delivery']) === '') {
            $missing[] = 'delivery';
        }
        if (!is_email($s['contact']['email'])) {
            $missing[] = 'email';
        }
        if (empty($s['items'])) {
            $missing[] = 'items';
        }
        foreach ($s['items'] as $item) {
            if (self::missingItemFields($item)) {
                $missing[] = 'items';
                break;
            }
        }
        return $missing;
    }

    public static function missingItemFields(array $item): array
    {
        $missing = [];
        if (trim($item['name'] ?? '') === '') {
            $missing[] = 'name';
        }
        if (!filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]])) {
            $missing[] = 'quantity';
        }
        if (!is_numeric($item['unit_price'] ?? null) || (float) $item['unit_price'] < 0) {
            $missing[] = 'unit_price';
        }
        foreach (['discount_percent' => 0, 'tax_percent' => 19] as $field => $default) {
            $value = $item[$field] ?? $default;
            if (!is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
                $missing[] = $field;
            }
        }
        return $missing;
    }

}

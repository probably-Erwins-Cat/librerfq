<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

/** Internal storage only. Callers must authorize access before reading requests. */
final class Requests
{
    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'librerfq_requests';
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            reference varchar(80) DEFAULT NULL,
            submission_key char(64) DEFAULT NULL,
            created_utc datetime NOT NULL,
            status varchar(24) NOT NULL,
            internal_notes text NULL,
            revision bigint(20) unsigned NOT NULL DEFAULT 0,
            customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
            snapshot longtext NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY reference (reference),
            UNIQUE KEY submission_key (submission_key),
            KEY status_created (status,created_utc),
            KEY customer_id (customer_id)
        ) ENGINE=InnoDB {$wpdb->get_charset_collate()};");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            wp_die(esc_html__('LibreRFQ could not create its request table.', 'librerfq'));
        }
        if (count($wpdb->get_results("SHOW COLUMNS FROM {$table} WHERE Field IN ('internal_notes','revision','customer_id','submission_key')")) !== 4) {
            throw new RuntimeException('LibreRFQ request upgrade failed.');
        }
        if (!$wpdb->get_row("SHOW INDEX FROM {$table} WHERE Key_name='submission_key' AND Non_unique=0")) {
            throw new RuntimeException('LibreRFQ submission index upgrade failed.');
        }
        $history = self::table() . '_history';
        dbDelta("CREATE TABLE {$history} (
            request_id bigint(20) unsigned NOT NULL,
            revision bigint(20) unsigned NOT NULL,
            saved_utc datetime NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            previous longtext NOT NULL,
            PRIMARY KEY  (request_id,revision)
        ) ENGINE=InnoDB {$wpdb->get_charset_collate()};");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($history))) !== $history) {
            throw new RuntimeException('LibreRFQ history upgrade failed.');
        }
        Quotes::install();
        SpamProtection::install();
        Numbers::install();
    }

    private static function fields(array $source, array $keys): array
    {
        $result = [];
        foreach ($keys as $key) {
            $value = $source[$key] ?? '';
            if (!is_string($value)) {
                throw new InvalidArgumentException($key);
            }
            $result[$key] = sanitize_text_field($value);
        }
        return $result;
    }

    private static function address(array $input): array
    {
        $address = self::fields($input, [
            'company', 'first_name', 'last_name', 'address_1', 'address_2',
            'postcode', 'city', 'state', 'country',
        ]);
        $address['country'] = strtoupper($address['country']);
        foreach (['address_1', 'postcode', 'city', 'country'] as $field) {
            if ($address[$field] === '') {
                throw new InvalidArgumentException($field);
            }
        }
        if (!isset(WC()->countries->get_countries()[$address['country']])) {
            throw new InvalidArgumentException('country');
        }
        return $address;
    }

    /** Capture the calculated server cart. Amounts are snapshots, never a promise to supply. */
    public static function create(
        array $contact,
        array $billing,
        ?array $shipping,
        string $message,
        string $locale,
        \WC_Cart $cart,
        array $requested = [],
        array $extraItems = [],
        bool $selectedOnly = false,
        array $customItems = [],
        ?string $submissionKey = null,
        ?bool &$created = null
    ): int {
        global $wpdb;
        $person = self::fields($contact, ['first_name', 'last_name', 'email', 'phone', 'reference']);
        if (!$person['first_name'] || !$person['last_name'] || !is_email($person['email'])) {
            throw new InvalidArgumentException('contact');
        }
        if (!preg_match('/^[a-z]{2,3}(?:_[A-Za-z0-9]+)*$/D', $locale)) {
            throw new InvalidArgumentException('locale');
        }
        $items = [];
        $omittedCartItem = false;
        foreach ($cart->get_cart() as $key => $line) {
            if ($selectedOnly && (!array_key_exists($key, $requested) || ProductRules::mode($line['data']) === 'disabled')) {
                $omittedCartItem = true;
                continue;
            }
            $product = $line['data'];
            if (!$product instanceof \WC_Product || $line['quantity'] <= 0 || !isset($line['line_total'], $line['line_tax'])) {
                throw new InvalidArgumentException('cart_item');
            }
            $quantity = $requested[$key] ?? $line['quantity'];
            if (!is_numeric($quantity) || $quantity <= 0) {
                throw new InvalidArgumentException('quantity');
            }
            $items[] = [
                'product_id' => $line['product_id'],
                'variation_id' => $line['variation_id'],
                'attributes' => $line['variation'],
                'sku' => $product->get_sku(),
                'name' => $product->get_name(),
                'quantity' => $line['quantity'],
                'requested_quantity' => $quantity,
                'unit_price' => $product->get_price(),
                'unit_price_net' => QuoteCalculation::netUnitPrice($product),
                'subtotal' => wc_format_decimal($line['line_subtotal']),
                'total' => wc_format_decimal($line['line_total']),
                'tax' => wc_format_decimal($line['line_tax']),
            ];
        }
        foreach ($extraItems as $extra) {
            $direct = $extra['product'];
            $directQuantity = $extra['quantity'];
            if (!$direct instanceof \WC_Product || $directQuantity <= 0) {
                throw new InvalidArgumentException('quantity');
            }
            $variation = $direct->is_type('variation');
            $items[] = [
                'product_id' => $variation ? $direct->get_parent_id() : $direct->get_id(),
                'variation_id' => $variation ? $direct->get_id() : 0,
                'attributes' => $variation ? $direct->get_variation_attributes() : [],
                'sku' => $direct->get_sku(), 'name' => $direct->get_name(),
                'quantity' => 0, 'requested_quantity' => $directQuantity,
                'unit_price' => $direct->get_price(), 'unit_price_net' => QuoteCalculation::netUnitPrice($direct), 'subtotal' => '0', 'total' => '0', 'tax' => '0',
            ];
        }
        foreach ($customItems as $custom) {
            $name = sanitize_text_field($custom['name'] ?? '');
            $quantity = filter_var($custom['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]]);
            if ($name === '' || !$quantity) {
                throw new InvalidArgumentException('custom_item');
            }
            $items[] = ['custom' => true, 'product_id' => 0, 'variation_id' => 0, 'attributes' => [], 'sku' => '', 'name' => $name,
                'quantity' => 0, 'requested_quantity' => $quantity, 'unit_price' => '', 'subtotal' => '0', 'total' => '0', 'tax' => '0'];
        }
        if (!$items) {
            throw new InvalidArgumentException('empty_cart');
        }
        $snapshot = [
            'version' => 1,
            'locale' => $locale,
            'contact' => $person,
            'billing' => self::address($billing),
            'shipping' => $shipping === null ? null : self::address($shipping),
            'message' => sanitize_textarea_field($message),
            'currency' => get_woocommerce_currency(),
            'currency_decimals' => min(6, wc_get_price_decimals()),
            'items' => $items,
            // Whole-cart shipping, fees and totals do not describe a partial request.
            'totals' => $omittedCartItem ? [
                'subtotal' => wc_format_decimal(array_sum(array_column($items, 'subtotal'))),
                'cart_contents_total' => wc_format_decimal(array_sum(array_column($items, 'total'))),
                'cart_contents_tax' => wc_format_decimal(array_sum(array_column($items, 'tax'))),
            ] : $cart->get_totals(),
        ];
        $record = [
            'reference' => Numbers::next(),
            'created_utc' => current_time('mysql', true),
            'status' => 'received',
            'customer_id' => $selectedOnly ? CustomerAccount::currentOwner($person['email']) : 0,
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ];
        if ($submissionKey !== null) {
            $record['submission_key'] = $submissionKey;
            $ok = $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (reference,created_utc,status,customer_id,snapshot,submission_key) VALUES (%s,%s,%s,%d,%s,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)',
                self::table(),
                $record['reference'],
                $record['created_utc'],
                $record['status'],
                $record['customer_id'],
                $record['snapshot'],
                $submissionKey
            ));
            if ($ok !== false) {
                $saved = $wpdb->get_row($wpdb->prepare('SELECT id,reference FROM %i WHERE submission_key=%s', self::table(), $submissionKey), ARRAY_A);
                if (!$saved) {
                    throw new RuntimeException('Request reference collision.');
                }
                if ($saved['reference'] !== $record['reference']) {
                    $created = false;
                    return (int) $saved['id'];
                }
                $id = (int) $saved['id'];
            }
        } else {
            $ok = $wpdb->insert(self::table(), $record);
        }
        if ($ok !== 1) {
            throw new RuntimeException('Request storage failed.');
        }
        $created = true;
        $id = $id ?? (int) $wpdb->insert_id;
        Integration::notify('librerfq_request_created', $id);
        return $id;
    }

    /** Search individual snapshot fields rather than keys in the serialized JSON. */
    public static function search(string $query, string $status, int $page): array
    {
        global $wpdb;
        $where = '1=1';
        if ($status !== '') {
            $where .= $wpdb->prepare(' AND status=%s', $status);
        }
        foreach (array_filter(explode(' ', $query), 'strlen') as $word) {
            $like = '%' . $wpdb->esc_like($word) . '%';
            $where .= $wpdb->prepare(' AND (reference LIKE %s OR snapshot LIKE %s)', $like, $like);
        }
        $table = self::table();
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE {$where}");
        if ($wpdb->last_error) {
            throw new RuntimeException('Count failed');
        }
        $pages = max(1, (int) ceil($total / 20));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * 20;
        $rows = $wpdb->get_results("SELECT id,reference,created_utc,status,snapshot,internal_notes FROM {$table}
            WHERE {$where} ORDER BY created_utc DESC,id DESC LIMIT 20 OFFSET {$offset}", ARRAY_A);
        if ($wpdb->last_error) {
            throw new RuntimeException('Search failed');
        }
        foreach ($rows as $i => $row) {
            $rows[$i]['snapshot'] = json_decode($row['snapshot'], true, 512, JSON_THROW_ON_ERROR);
        }
        return compact('total', 'page', 'pages', 'rows');
    }

    public static function updateReview(int $id, int $revision, string $status, string $notes): bool
    {
        global $wpdb;
        if (!in_array($status, ['received', 'review', 'quoted', 'closed'], true)) {
            throw new InvalidArgumentException('Invalid status');
        }
        $changed = $wpdb->update(self::table(), [
            'status' => $status, 'internal_notes' => sanitize_textarea_field($notes),
            'revision' => $revision + 1,
        ], ['id' => $id, 'revision' => $revision]);
        if ($changed === false) {
            throw new RuntimeException('Update failed');
        }
        return $changed === 1;
    }

    public static function correctContact(int $id, int $revision, array $input): bool
    {
        global $wpdb;
        $contact = self::fields($input['contact'] ?? [], ['first_name', 'last_name', 'email', 'phone', 'reference']);
        if (!$contact['first_name'] || !$contact['last_name'] || !is_email($contact['email'])) {
            throw new InvalidArgumentException('contact');
        }
        $billing = self::address($input['billing'] ?? []);
        $shipping = empty($input['different']) ? null : self::address($input['shipping'] ?? []);
        $table = self::table();
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new RuntimeException('Transaction failed');
        }
        try {
            $locked = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE id=%d FOR UPDATE", $id));
            $row = $locked ? self::find($id) : null;
            if (!$row || (int) $row['revision'] !== $revision) {
                $wpdb->query('ROLLBACK');
                return false;
            }
            $snapshot = $row['snapshot'];
            $snapshot['contact'] = $contact;
            $snapshot['billing'] = $billing;
            $snapshot['shipping'] = $shipping;
            if ($snapshot !== $row['snapshot']) {
                $previous = [
                    'status' => $row['status'], 'quote_revisions' => [], 'request_id' => $row['reference'],
                    'created_utc' => $row['created_utc'], 'internal_notes' => $row['internal_notes'] ?? '', 'snapshot' => $row['snapshot'],
                ];
                if ($wpdb->insert($table . '_history', [
                    'request_id' => $id, 'revision' => $revision, 'saved_utc' => current_time('mysql', true),
                    'user_id' => get_current_user_id(), 'previous' => json_encode($previous, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]) !== 1) {
                    throw new RuntimeException('History failed');
                }
                if ($wpdb->update($table, [
                    'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'revision' => $revision + 1,
                ], ['id' => $id, 'revision' => $revision]) !== 1) {
                    throw new RuntimeException('Contact update failed');
                }
            }
            Quotes::syncContact($id);
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('Commit failed');
            }
            return true;
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }

    public static function find(int $id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            self::table(),
            $id
        ), ARRAY_A);
        if ($wpdb->last_error) {
            throw new RuntimeException('Request lookup failed.');
        }
        if (!$row) {
            return null;
        }
        $row['number'] = $row['reference'];
        $row['snapshot'] = json_decode($row['snapshot'], true, 512, JSON_THROW_ON_ERROR);
        return $row;
    }
}

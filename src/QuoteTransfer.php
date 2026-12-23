<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

final class QuoteTransfer
{
    public static function export(int $requestId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}librerfq_quotes WHERE request_id=%d ORDER BY sequence_no", $requestId), ARRAY_A);
        if ($wpdb->last_error) {
            throw new RuntimeException('Quote export failed');
        }
        return array_map(static function ($row) {
            $record = array_intersect_key($row, array_flip(['reference', 'stem', 'suffix_style', 'status', 'created_utc', 'finalized_utc', 'reason', 'issued_pdf_de', 'issued_pdf_en']));
            $record['sequence_no'] = (int) $row['sequence_no'];
            $record['snapshot'] = json_decode($row['snapshot'], true, 64, JSON_THROW_ON_ERROR);
            $record['source_order_id'] = (int) $row['order_id'] ?: ((int) ($row['source_order_id'] ?? 0));
            $extra = json_decode($row['issued_pdf_extra'] ?? '{}', true);
            if ($extra) {
                $record['issued_pdf_extra'] = $extra;
            }
            if (!empty($row['reminder_attempted_utc'])) {
                $record['reminder_attempted_utc'] = $row['reminder_attempted_utc'];
            }
            if (!empty($row['decision'])) {
                $record['decision'] = $row['decision'];
                $record['decision_utc'] = $row['decision_utc'];
            }
            return $record;
        }, $rows);
    }

    public static function validate(array $records, string $reference): void
    {
        if (!array_is_list($records)) {
            throw new InvalidArgumentException(__('Invalid quote revisions', 'librerfq'));
        }
        $previousSequence = 0;
        foreach ($records as $record) {
            if (!is_array($record)) {
                throw new InvalidArgumentException(__('Invalid quote revision', 'librerfq'));
            }
            foreach (['reference', 'stem', 'suffix_style', 'status', 'created_utc', 'reason'] as $field) {
                if (!is_string($record[$field] ?? null)) {
                    throw new InvalidArgumentException(__('Invalid quote field', 'librerfq'));
                }
            }
            if (
                !is_int($record['sequence_no'] ?? null)
                || $record['sequence_no'] <= $previousSequence
                || $record['sequence_no'] > 2147483647
                || !isset(Quotes::STYLES[$record['suffix_style']])
                || !in_array($record['status'], ['draft', 'final'], true)
                || !preg_match('~^[A-Za-z0-9_/-]{1,96}$~D', $record['stem'])
                || $record['reference'] !== $record['stem'] . '-' . Quotes::suffix($record['suffix_style'], $record['sequence_no'])
            ) {
                throw new InvalidArgumentException(__('Invalid quote numbering', 'librerfq'));
            }
            $previousSequence = $record['sequence_no'];
            foreach (['created_utc', 'finalized_utc'] as $field) {
                if ($field === 'finalized_utc' && ($record[$field] ?? null) === null && $record['status'] === 'draft') {
                    continue;
                }
                $date = is_string($record[$field] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $record[$field]) : false;
                if (!$date || $date->format('Y-m-d H:i:s') !== $record[$field]) {
                    throw new InvalidArgumentException(__('Invalid quote date', 'librerfq'));
                }
            }
            self::validateSnapshot($record, $reference);
            self::validatePdfArchive($record);
            if (!is_int($record['source_order_id'] ?? 0) || ($record['source_order_id'] ?? 0) < 0) {
                throw new InvalidArgumentException(__('Invalid order reference', 'librerfq'));
            }
            if (isset($record['reminder_attempted_utc'])) {
                $date = is_string($record['reminder_attempted_utc']) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $record['reminder_attempted_utc']) : false;
                if (!$date || $date->format('Y-m-d H:i:s') !== $record['reminder_attempted_utc']) {
                    throw new InvalidArgumentException(__('Invalid reminder date', 'librerfq'));
                }
            }
            if (isset($record['decision']) || isset($record['decision_utc'])) {
                $date = is_string($record['decision_utc'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $record['decision_utc']) : false;
                if ($record['status'] !== 'final' || !in_array($record['decision'] ?? null, ['accepted', 'declined'], true) || !$date || $date->format('Y-m-d H:i:s') !== $record['decision_utc']) {
                    throw new InvalidArgumentException(__('Invalid quotation decision', 'librerfq'));
                }
            }
        }
    }

    private static function validateSnapshot(array $record, string $reference): void
    {
        $snapshot = $record['snapshot'] ?? null;
        if (
            !is_array($snapshot)
            || ($snapshot['version'] ?? null) !== 1
            || ($snapshot['request_reference'] ?? null) !== $reference
            || empty($snapshot['items'])
            || !is_array($snapshot['items'])
            || !is_array($snapshot['terms'] ?? null)
            || !is_array($snapshot['billing'] ?? null)
            || !is_array($snapshot['contact'] ?? null)
            || !is_string($snapshot['locale'] ?? null)
            || !is_string($snapshot['currency'] ?? null)
        ) {
            throw new InvalidArgumentException(__('Invalid quote snapshot', 'librerfq'));
        }
        if (!is_email($snapshot['contact']['email'] ?? '') || !preg_match('/^[A-Z]{3}$/D', $snapshot['currency'])) {
            throw new InvalidArgumentException(__('Invalid quote contact or currency', 'librerfq'));
        }
        foreach ([$snapshot['billing'], $snapshot['shipping'] ?? $snapshot['billing']] as $address) {
            foreach (['company', 'first_name', 'last_name', 'address_1', 'address_2', 'postcode', 'city', 'state', 'country'] as $field) {
                if (!is_string($address[$field] ?? null)) {
                    throw new InvalidArgumentException(__('Invalid quote address', 'librerfq'));
                }
            }
        }
        foreach (['payment', 'delivery', 'special_terms'] as $field) {
            if (!is_string($snapshot['terms'][$field] ?? null)) {
                throw new InvalidArgumentException(__('Invalid quote terms', 'librerfq'));
            }
        }
        if (isset($snapshot['terms']['decimals']) && (!is_int($snapshot['terms']['decimals']) || $snapshot['terms']['decimals'] < 0 || $snapshot['terms']['decimals'] > 6)) {
            throw new InvalidArgumentException(__('Invalid currency precision', 'librerfq'));
        }
        if (isset($snapshot['terms']['translations'])) {
            if (!is_array($snapshot['terms']['translations'])) {
                throw new InvalidArgumentException(__('Invalid translated terms', 'librerfq'));
            }
            foreach ($snapshot['terms']['translations'] as $lang => $fields) {
                if (!is_string($lang) || !preg_match('/^[a-z]{2,3}(?:_[a-z0-9]+)*$/D', $lang) || !is_array($fields)) {
                    throw new InvalidArgumentException(__('Invalid translated terms', 'librerfq'));
                }
                foreach ($fields as $key => $text) {
                    if (!in_array($key, ['payment', 'delivery', 'special_terms'], true) || !is_string($text)) {
                        throw new InvalidArgumentException(__('Invalid translated terms', 'librerfq'));
                    }
                }
            }
        }
        foreach (['discount_percent', 'early_payment_percent'] as $field) {
            if (!is_numeric($snapshot['terms'][$field] ?? null) || (float) $snapshot['terms'][$field] < 0 || (float) $snapshot['terms'][$field] > 100) {
                throw new InvalidArgumentException(__('Invalid discount', 'librerfq'));
            }
        }
        if (($snapshot['terms']['shipping_cost'] ?? null) !== null && (!is_numeric($snapshot['terms']['shipping_cost']) || !is_finite((float) $snapshot['terms']['shipping_cost']) || (float) $snapshot['terms']['shipping_cost'] < 0)) {
            throw new InvalidArgumentException(__('Invalid shipping', 'librerfq'));
        }
        $shippingTax = $snapshot['terms']['shipping_tax_percent'] ?? 19;
        if (($shippingTax !== '' || ($record['status'] === 'final' && (float) ($snapshot['terms']['shipping_cost'] ?? 0) > 0)) &&
            (!is_numeric($shippingTax) || !is_finite((float) $shippingTax) || (float) $shippingTax < 0 || (float) $shippingTax > 100)) {
            throw new InvalidArgumentException(__('Invalid shipping', 'librerfq'));
        }
        $validUntil = $snapshot['terms']['valid_until'] ?? null;
        if ($validUntil !== null) {
            $date = is_string($validUntil) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $validUntil) : false;
            if (!$date || $date->format('Y-m-d') !== $validUntil) {
                throw new InvalidArgumentException(__('Invalid quote date', 'librerfq'));
            }
        }
        foreach ($snapshot['items'] as $item) {
            foreach (['quantity', 'unit_price', 'discount_percent'] as $field) {
                if ($record['status'] === 'draft' && $field === 'unit_price' && ($item[$field] ?? null) === '') {
                    continue;
                }
                if (!is_numeric($item[$field] ?? null) || !is_finite((float) $item[$field]) || (float) $item[$field] < 0) {
                    throw new InvalidArgumentException(__('Invalid quote amount', 'librerfq'));
                }
            }
            $tax = $item['tax_percent'] ?? 19;
            if (($record['status'] !== 'draft' || $tax !== '') && (!is_numeric($tax) || !is_finite((float) $tax) || (float) $tax < 0 || (float) $tax > 100)) {
                throw new InvalidArgumentException(__('Invalid quote amount', 'librerfq'));
            }
            if (
                !filter_var($item['quantity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]])
                || (float) $item['discount_percent'] > 100
                || !is_string($item['name'] ?? null)
                || !is_string($item['sku'] ?? null)
            ) {
                throw new InvalidArgumentException(__('Invalid quote item', 'librerfq'));
            }
            if (isset($item['custom']) && (!is_bool($item['custom']) || ($item['custom'] && (!is_string($item['tax_class'] ?? null) ||
                (int) ($item['product_id'] ?? 0) !== 0 || (int) ($item['variation_id'] ?? 0) !== 0)))) {
                throw new InvalidArgumentException(__('Invalid quote item', 'librerfq'));
            }
            if (isset($item['name_translations'])) {
                if (!is_array($item['name_translations'])) {
                    throw new InvalidArgumentException(__('Invalid translated item', 'librerfq'));
                }
                foreach ($item['name_translations'] as $lang => $name) {
                    if (!is_string($lang) || !preg_match('/^[a-z]{2,3}(?:_[a-z0-9]+)*$/D', $lang) || !is_string($name)) {
                        throw new InvalidArgumentException(__('Invalid translated item', 'librerfq'));
                    }
                }
            }
        }
    }

    private static function validatePdfArchive(array $record): void
    {
        foreach (['de', 'en'] as $lang) {
            $pdf = $record['issued_pdf_' . $lang] ?? null;
            if ($pdf !== null && (!is_string($pdf) || strlen($pdf) > 20 * 1024 * 1024 || !str_starts_with((string) base64_decode($pdf, true), '%PDF-'))) {
                throw new InvalidArgumentException(__('Invalid PDF archive', 'librerfq'));
            }
        }
        if (!empty($record['issued_pdf_de']) !== !empty($record['issued_pdf_en'])) {
            throw new InvalidArgumentException(__('Incomplete PDF archive', 'librerfq'));
        }
        $extra = $record['issued_pdf_extra'] ?? [];
        if (!is_array($extra) || count($extra) > 40 || ($extra && empty($record['issued_pdf_de']))) {
            throw new InvalidArgumentException(__('Invalid language archive', 'librerfq'));
        }
        foreach ($extra as $key => $pdf) {
            if (!is_string($key) || in_array($key, ['de', 'en'], true) || !preg_match('/^[a-z]{2,3}(?:_[a-z0-9]+)*$/D', $key) ||
                !is_string($pdf) || strlen($pdf) > 20 * 1024 * 1024 || !str_starts_with((string) base64_decode($pdf, true), '%PDF-')) {
                throw new InvalidArgumentException(__('Invalid language PDF', 'librerfq'));
            }
        }
    }

    public static function restore(int $requestId, array $records): int
    {
        if (!$records) {
            return 0;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'librerfq_quotes';
        $existing = [];
        foreach (self::export($requestId) as $record) {
            $existing[$record['reference']] = $record;
        }
        $added = 0;
        foreach ($records as $incomingRecord) {
            if (isset($existing[$incomingRecord['reference']])) {
                $old = $existing[$incomingRecord['reference']];
                $incoming = $incomingRecord;
                $oldDecision = $old['decision'] ?? null;
                $oldDecisionDate = $old['decision_utc'] ?? null;
                unset($old['reminder_attempted_utc'],$incoming['reminder_attempted_utc'],$old['decision'],$old['decision_utc'],$incoming['decision'],$incoming['decision_utc']);
                if (Transfer::canonical($old) !== Transfer::canonical($incoming)) {
                    throw new InvalidArgumentException(__('Offer revision conflict:', 'librerfq') . ' ' . $incomingRecord['reference']);
                }
                if (!empty($incomingRecord['reminder_attempted_utc'])) {
                    $wpdb->query($wpdb->prepare("UPDATE {$table} SET reminder_attempted_utc=COALESCE(reminder_attempted_utc,%s) WHERE request_id=%d AND reference=%s", $incomingRecord['reminder_attempted_utc'], $requestId, $incomingRecord['reference']));
                }
                if (isset($incomingRecord['decision'])) {
                    if ($oldDecision && ($oldDecision !== $incomingRecord['decision'] || $oldDecisionDate !== $incomingRecord['decision_utc'])) {
                        throw new InvalidArgumentException(__('Quotation decision conflict', 'librerfq'));
                    }
                    if (!$oldDecision && $wpdb->update($table, ['decision' => $incomingRecord['decision'], 'decision_utc' => $incomingRecord['decision_utc']], ['request_id' => $requestId, 'reference' => $incomingRecord['reference'], 'decision' => null]) === false) {
                        throw new RuntimeException('Decision import failed');
                    }
                }
                continue;
            }
            $row = array_intersect_key($incomingRecord, array_flip(['reference', 'stem', 'suffix_style', 'status', 'created_utc', 'finalized_utc', 'reason', 'issued_pdf_de', 'issued_pdf_en', 'sequence_no', 'source_order_id']));
            $row['request_id'] = $requestId;
            $row['created_by'] = get_current_user_id();
            $row['snapshot'] = json_encode($incomingRecord['snapshot'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (!empty($incomingRecord['issued_pdf_extra'])) {
                $row['issued_pdf_extra'] = wp_json_encode($incomingRecord['issued_pdf_extra']);
            }
            if (isset($incomingRecord['reminder_attempted_utc'])) {
                $row['reminder_attempted_utc'] = $incomingRecord['reminder_attempted_utc'];
            }
            if (isset($incomingRecord['decision'])) {
                $row['decision'] = $incomingRecord['decision'];
                $row['decision_utc'] = $incomingRecord['decision_utc'];
            }
            if ($wpdb->insert($table, $row) !== 1) {
                throw new RuntimeException('Quote import failed');
            }
            ++$added;
        }
        return $added;
    }
}

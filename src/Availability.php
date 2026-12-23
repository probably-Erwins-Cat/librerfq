<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class Availability
{
    /**
     * Read current stock, including shared variation stock and WooCommerce holds.
     * This check does not reserve anything.
     */
    public static function check(array $items): array
    {
        $groups = [];
        $lines = [];
        foreach ($items as $index => $item) {
            $quantity = (float) ($item['requested_quantity'] ?? $item['quantity'] ?? 0);
            if (!empty($item['custom'])) {
                $lines[$index] = ['name' => $item['name'], 'quantity' => $quantity, 'available' => null, 'status' => 'unknown'];
                continue;
            }
            $sku = (string) ($item['sku'] ?? '');
            $id = (int) (($item['variation_id'] ?? 0) ?: ($item['product_id'] ?? 0));
            $product = $id ? wc_get_product($id) : false;
            if ($sku !== '' && (!$product || $product->get_sku() !== $sku)) {
                $id = wc_get_product_id_by_sku($sku);
                $product = $id ? wc_get_product($id) : false;
            }
            $lines[$index] = ['name' => $item['name'] ?? $sku, 'quantity' => $quantity, 'available' => null, 'status' => 'unknown'];
            if (!$product || !is_finite($quantity) || $quantity <= 0 || !$product->is_purchasable()) {
                continue;
            }
            if (!$product->is_in_stock() || $product->is_on_backorder($quantity)) {
                $lines[$index]['status'] = 'short';
                continue;
            }
            if (!$product->managing_stock()) {
                continue;
            }
            $ownerId = $product->get_stock_managed_by_id();
            $owner = wc_get_product($ownerId);
            if (!$owner || $owner->get_stock_quantity() === null) {
                continue;
            }
            if (!isset($groups[$ownerId])) {
                $held = function_exists('wc_get_held_stock_quantity') ? wc_get_held_stock_quantity($owner) : 0;
                $groups[$ownerId] = ['available' => max(0, (float) $owner->get_stock_quantity() - (float) $held), 'requested' => 0, 'lines' => []];
            }
            $groups[$ownerId]['requested'] += $quantity;
            $groups[$ownerId]['lines'][] = $index;
        }
        foreach ($groups as $group) {
            foreach ($group['lines'] as $index) {
                $lines[$index]['available'] = $group['available'];
                $lines[$index]['status'] = $group['requested'] <= $group['available'] ? 'available' : 'short';
                $lines[$index]['combined'] = $group['requested'];
            }
        }
        return ['all_available' => !empty($lines) && !array_filter($lines, static fn ($line) => $line['status'] !== 'available'), 'lines' => $lines];
    }
}

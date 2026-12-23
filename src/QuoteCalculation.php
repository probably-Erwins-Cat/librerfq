<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

use RuntimeException;

defined('ABSPATH') || exit;

final class QuoteCalculation
{
    public static function loadCartFunctions(): void
    {
        if (!function_exists('wc_get_chosen_shipping_method_ids')) {
            require_once WC_ABSPATH . 'includes/wc-cart-functions.php';
        }
        if (!function_exists('wc_add_notice')) {
            require_once WC_ABSPATH . 'includes/wc-notice-functions.php';
        }
    }

    public static function netUnitPrice(\WC_Product $product): string
    {
        if ($product->get_price() === '') {
            return '';
        }
        if (!wc_prices_include_tax()) {
            return (string) $product->get_price();
        }
        if (!wc_tax_enabled() || ($product->is_taxable() && !\WC_Tax::get_base_tax_rates($product->get_tax_class()))) {
            return '';
        }
        return wc_format_decimal(wc_get_price_excluding_tax($product, ['qty' => 1]), 6);
    }

    private static function percentage(array $rates): string
    {
        if (count($rates) > 1) {
            throw new RuntimeException('multiple_tax_rates');
        }
        if (!$rates) {
            return '0';
        }
        $rate = reset($rates);
        if (!empty($rate['compound']) && $rate['compound'] !== 'no') {
            throw new RuntimeException('compound_tax');
        }
        return (string) $rate['rate'];
    }

    /** Reprice the saved offer using the configured shop and its destination. */
    public static function calculate(array $data): array
    {
        self::loadCartFunctions();
        if (!wc_tax_enabled()) {
            throw new RuntimeException('taxes_disabled');
        }
        $precision = QuotePdf::precision($data['terms']);
        if ($data['currency'] !== get_woocommerce_currency() || $precision !== wc_get_price_decimals()) {
            throw new RuntimeException('currency');
        }
        $billing = $data['billing'];
        $shipping = $data['shipping'] ?? $billing;
        if (!isset(WC()->countries->get_shipping_countries()[$shipping['country']])) {
            throw new RuntimeException('shipping_country');
        }
        $customer = new \WC_Customer(0, false);
        foreach (['billing' => $billing, 'shipping' => $shipping] as $kind => $address) {
            foreach (['country', 'state', 'postcode', 'city', 'address_1', 'address_2'] as $field) {
                $setter = 'set_' . $kind . '_' . $field;
                $customer->$setter($address[$field] ?? '');
            }
        }
        $originalCustomer = WC()->customer;
        $originalCart = WC()->cart;
        // A temporary read-only cart context with no session hooks.
        $cart = new class () extends \WC_Cart {
            public function __construct()
            {
            }
            public function get_cart()
            {
                return $this->get_cart_contents();
            }
        };
        WC()->customer = $customer;
        WC()->cart = $cart;
        try {
            $contents = [];
            $shippable = [];
            $contentsCost = 0;
            foreach ($data['items'] as $i => &$item) {
                if (!empty($item['custom'])) {
                    throw new RuntimeException('custom_line');
                }
                $id = (int) (($item['variation_id'] ?? 0) ?: ($item['product_id'] ?? 0));
                $sku = (string) ($item['sku'] ?? '');
                $product = $id ? wc_get_product($id) : false;
                if ($sku !== '' && (!$product || $product->get_sku() !== $sku)) {
                    $product = wc_get_product(wc_get_product_id_by_sku($sku));
                }
                if (!$product || $product->get_price() === '' || $product->get_status() !== 'publish') {
                    throw new RuntimeException('product');
                }
                $qty = filter_var($item['quantity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$qty) {
                    throw new RuntimeException('quantity');
                }
                $rates = $product->is_taxable() ? \WC_Tax::get_rates($product->get_tax_class(), $customer) : [];
                if ($product->is_taxable() && !$rates) {
                    throw new RuntimeException('tax_rate');
                }
                $item['tax_percent'] = self::percentage($rates);
                $item['unit_price'] = self::netUnitPrice($product);
                if ($item['unit_price'] === '') {
                    throw new RuntimeException('tax_rate');
                }
                $amount = QuotePdf::lineAmounts($item, $data['terms']);
                $line = ['data' => $product, 'product_id' => $product->is_type('variation') ? $product->get_parent_id() : $product->get_id(),
                    'variation_id' => $product->is_type('variation') ? $product->get_id() : 0, 'variation' => $item['attributes'] ?? [],
                    'quantity' => $qty, 'line_total' => $amount['net'], 'line_tax' => $amount['tax'],
                    'line_subtotal' => $amount['net'], 'line_subtotal_tax' => $amount['tax']];
                $contents['quote_' . $i] = $line;
                if ($product->needs_shipping()) {
                    $shippable['quote_' . $i] = $line;
                    $contentsCost += $amount['net'];
                }
            }
            unset($item);
            $cart->set_cart_contents($contents);
            $data['terms']['shipping_cost'] = '0';
            $data['terms']['shipping_tax_percent'] = '0';
            if ($shippable) {
                $package = ['contents' => $shippable, 'contents_cost' => $contentsCost, 'applied_coupons' => [],
                    'user' => ['ID' => 0], 'destination' => array_merge($shipping, ['address' => $shipping['address_1'] ?? '']),
                    'cart_subtotal' => $contentsCost];
                $zone = \WC_Shipping_Zones::get_zone_matching_package($package);
                $candidates = [];
                foreach ($zone->get_shipping_methods(true) as $method) {
                    // Standard flat rates and unconditional free shipping are
                    // reproducible without coupon or live checkout state.
                    if ($method->id !== 'flat_rate' && !($method->id === 'free_shipping' && $method->get_option('requires', '') === '')) {
                        continue;
                    }
                    foreach ($method->get_rates_for_package($package) as $rate) {
                        $candidates[] = ['rate' => $rate, 'taxable' => $method->is_taxable()];
                    }
                }
                if (!$candidates) {
                    throw new RuntimeException('shipping_rate');
                }
                usort($candidates, static fn ($a, $b) => ($a['rate']->get_cost() + array_sum($a['rate']->get_taxes())) <=> ($b['rate']->get_cost() + array_sum($b['rate']->get_taxes())));
                $choice = $candidates[0];
                $rate = $choice['rate'];
                $shippingRates = $choice['taxable'] ? \WC_Tax::get_shipping_tax_rates(null, $customer) : [];
                if ($choice['taxable'] && !$shippingRates && (float) $rate->get_cost() > 0) {
                    throw new RuntimeException('shipping_tax');
                }
                $percent = self::percentage($shippingRates);
                if (abs(round((float) $rate->get_cost() * (float) $percent / 100, $precision) - array_sum($rate->get_taxes())) > 1.1 * pow(10, -$precision)) {
                    throw new RuntimeException('shipping_tax');
                }
                $data['terms']['shipping_cost'] = wc_format_decimal($rate->get_cost(), $precision);
                $data['terms']['shipping_tax_percent'] = $percent;
                $data['terms']['shipping_method'] = $rate->get_label();
                $data['terms']['shipping_method_id'] = $rate->get_method_id();
                $data['terms']['shipping_instance_id'] = (int) $rate->get_instance_id();
            } else {
                $data['terms']['shipping_method'] = '';
                unset($data['terms']['shipping_method_id'],$data['terms']['shipping_instance_id']);
            }
            return $data;
        } finally {
            WC()->cart = $originalCart;
            WC()->customer = $originalCustomer;
        }
    }
}

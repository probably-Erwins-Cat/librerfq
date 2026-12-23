<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

use RuntimeException;

defined('ABSPATH') || exit;

final class OrderTransfer
{
    public static function register(): void
    {
        add_action('admin_post_librerfq_order', [self::class, 'handle']);
        add_action('woocommerce_admin_order_data_after_billing_address', static function ($order) {
            $reference = $order->get_meta('_librerfq_quote');
            if (!$reference) {
                return;
            }
            echo '<p><strong>LibreRFQ</strong><br>' . esc_html($reference);
            $customerReference = $order->get_meta('_librerfq_customer_reference');
            if ($customerReference !== '') {
                echo '<br>' . esc_html(__('Your reference', 'librerfq') . ': ' . $customerReference);
            }
            echo '</p>';
        });
    }

    public static function linked(int $requestId): ?array
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT id,reference,order_id FROM {$wpdb->prefix}librerfq_quotes WHERE request_id=%d AND order_id>0 LIMIT 1", $requestId), ARRAY_A) ?: null;
    }

    private static function rateId(array $rates, float $percent): int
    {
        if ($percent === 0.0) {
            return 0;
        }
        foreach ($rates as $id => $rate) {
            if ((int) $id > 0 && abs((float) $rate['rate'] - $percent) < 0.00001 && (empty($rate['compound']) || $rate['compound'] === 'no')) {
                return (int) $id;
            }
        }
        throw new RuntimeException('tax_rate');
    }

    private static function product(array $item): \WC_Product
    {
        $product = wc_get_product((int) (($item['variation_id'] ?? 0) ?: ($item['product_id'] ?? 0)));
        $sku = $item['sku'] ?? '';
        if ($sku !== '' && (!$product || $product->get_sku() !== $sku)) {
            $product = wc_get_product(wc_get_product_id_by_sku($sku));
        }
        if (!$product) {
            throw new RuntimeException('product');
        }
        return $product;
    }

    public static function create(int $requestId, int $quoteId, bool $confirmedAvailability = false): int
    {
        QuoteCalculation::loadCartFunctions();
        global $wpdb;
        $requests = $wpdb->prefix . 'librerfq_requests';
        $quotes = $wpdb->prefix . 'librerfq_quotes';
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new RuntimeException('transaction');
        }
        try {
            if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM {$requests} WHERE id=%d FOR UPDATE", $requestId))) {
                throw new RuntimeException('request');
            }
            $linked = self::linked($requestId);
            if ($linked) {
                if ((int) $linked['id'] !== $quoteId) {
                    throw new RuntimeException('already_linked');
                }
                $wpdb->query('COMMIT');
                return (int) $linked['order_id'];
            }
            if ($wpdb->get_var($wpdb->prepare("SELECT source_order_id FROM {$quotes} WHERE request_id=%d AND source_order_id>0 LIMIT 1", $requestId))) {
                throw new RuntimeException('external_order');
            }
            $quote = Quotes::find($quoteId);
            if (!$quote || (int) $quote['request_id'] !== $requestId || $quote['status'] !== 'final') {
                throw new RuntimeException('incomplete');
            }
            if (($quote['decision'] ?? '') === 'declined') {
                throw new RuntimeException('declined');
            }
            if (!Quotes::readyForOrder($quote)) {
                throw new RuntimeException('incomplete');
            }
            $data = $quote['snapshot'];
            $availability = Availability::check($data['items']);
            if (!$availability['all_available'] && !$confirmedAvailability) {
                throw new RuntimeException('availability');
            }
            $terms = $data['terms'];
            $precision = QuotePdf::precision($terms);
            if ($data['currency'] !== get_woocommerce_currency() || $precision !== wc_get_price_decimals()) {
                throw new RuntimeException('currency');
            }
            $billing = $data['billing'];
            $shipping = $data['shipping'] ?? $billing;
            foreach (['first_name', 'last_name'] as $field) {
                if (empty($billing[$field])) {
                    $billing[$field] = $data['contact'][$field] ?? '';
                }
            }
            $billing['email'] = $data['contact']['email'];
            $billing['phone'] = $data['contact']['phone'] ?? '';
            $customer = new \WC_Customer(0, false);
            foreach (['billing' => $billing, 'shipping' => $shipping] as $kind => $address) {
                foreach (['country', 'state', 'postcode', 'city', 'address_1', 'address_2'] as $field) {
                    $setter = 'set_' . $kind . '_' . $field;
                    $customer->$setter($address[$field] ?? '');
                }
            }
            $order = new \WC_Order();
            $order->set_created_via('librerfq');
            $request = Requests::find($requestId);
            $accountId = (int) ($request['customer_id'] ?? 0);
            $account = $accountId ? get_userdata($accountId) : false;
            if ($account && strcasecmp($account->user_email, $billing['email']) === 0 &&
                strcasecmp($request['snapshot']['contact']['email'], $billing['email']) === 0) {
                $order->set_customer_id($accountId);
            }
            $order->set_status('pending');
            $order->set_currency($data['currency']);
            $order->set_address($billing, 'billing');
            $order->set_address($shipping, 'shipping');
            $order->set_prices_include_tax(false);
            $order->update_meta_data('_librerfq_request', $data['request_reference']);
            $order->update_meta_data('_librerfq_quote', $quote['reference']);
            $order->update_meta_data('_librerfq_terms', $terms);
            $order->update_meta_data('_librerfq_customer_reference', $data['contact']['reference'] ?? '');
            $order->update_meta_data('_librerfq_locale', $data['locale']);
            $order->update_meta_data('_librerfq_quote_snapshot', $data);
            $order->update_meta_data('_librerfq_request_message', $request['snapshot']['message'] ?? '');
            if (!$availability['all_available']) {
                $order->update_meta_data('_librerfq_availability_override', true);
            }
            $shippingRates = [];
            foreach ($data['items'] as $item) {
                $custom = !empty($item['custom']);
                $product = $custom ? null : self::product($item);
                $qty = filter_var($item['quantity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$qty) {
                    throw new RuntimeException('quantity');
                }
                $percent = (float) ($item['tax_percent'] ?? 19);
                $taxClass = $custom ? ($item['tax_class'] ?? '') : $product->get_tax_class();
                $rates = \WC_Tax::get_rates($taxClass, $customer);
                $rateId = self::rateId($rates, $percent);
                foreach ($rates as $key => $rate) {
                    if (($rate['shipping'] ?? '') === 'yes') {
                        $shippingRates[$key] = $rate;
                    }
                }
                $amount = QuotePdf::lineAmounts($item, $terms);
                $subtotal = round($qty * (float) $item['unit_price'], $precision);
                $line = new \WC_Order_Item_Product();
                if ($product) {
                    $line->set_product($product);
                } else {
                    $line->set_tax_class($taxClass);
                    $line->add_meta_data('_librerfq_custom', true, true);
                    $line->add_meta_data('_librerfq_sku', $item['sku'] ?? '', true);
                }
                $line->set_name($item['name']);
                $line->set_quantity($qty);
                $line->set_subtotal($subtotal);
                $line->set_total($amount['net']);
                $line->set_taxes(['subtotal' => $rateId ? [$rateId => round($subtotal * $percent / 100, $precision)] : [],
                    'total' => $rateId ? [$rateId => $amount['tax']] : []]);
                $order->add_item($line);
            }
            $shippingCost = round((float) $terms['shipping_cost'], $precision);
            $shippingPercent = (float) ($terms['shipping_tax_percent'] ?? 19);
            if ($shippingCost > 0 || !empty($terms['shipping_method'])) {
                $class = get_option('woocommerce_shipping_tax_class', 'inherit');
                if ($class !== 'inherit') {
                    $shippingRates = \WC_Tax::get_shipping_tax_rates($class, $customer);
                }
                $shippingId = $shippingCost > 0 ? self::rateId($shippingRates, $shippingPercent) : 0;
                $line = new \WC_Order_Item_Shipping();
                $line->set_method_title(($terms['shipping_method'] ?? '') ?: 'Versand / Shipping');
                $line->set_method_id(sanitize_key($terms['shipping_method_id'] ?? 'librerfq') ?: 'librerfq');
                $line->set_instance_id(absint($terms['shipping_instance_id'] ?? 0));
                $line->set_total($shippingCost);
                $line->set_taxes(['total' => $shippingId ? [$shippingId => round($shippingCost * $shippingPercent / 100, $precision)] : []]);
                $order->add_item($line);
            }
            $order->update_taxes();
            $order->calculate_totals(false);
            $expected = QuotePdf::totals($data);
            if (abs((float) $order->get_total() - $expected['gross']) > 0.001 || abs((float) $order->get_total_tax() - $expected['tax']) > 0.001) {
                throw new RuntimeException('totals');
            }
            $orderId = $order->get_id();
            if (!$orderId || $wpdb->update($quotes, ['order_id' => $orderId], ['id' => $quoteId, 'order_id' => 0]) !== 1) {
                throw new RuntimeException('link');
            }
            $wpdb->query($wpdb->prepare("UPDATE {$requests} SET status='closed',revision=revision+1 WHERE id=%d", $requestId));
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('commit');
            }
            Integration::notify('librerfq_order_created', $orderId, $requestId, $quoteId);
            return $orderId;
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }

    public static function handle(): void
    {
        if (!current_user_can('manage_woocommerce') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('403', '', 403);
        }
        $id = absint($_POST['request_id'] ?? 0);
        check_admin_referer('librerfq_order_' . $id);
        if (!isset($_POST['accepted'])) {
            wp_die('400', '', 400);
        }
        try {
            self::create($id, absint($_POST['quote_id'] ?? 0), isset($_POST['confirm_availability']));
        } catch (\Throwable $error) {

            $message = $error->getMessage() === 'availability' ? (__('Stock is insufficient or unknown. Confirm availability first.', 'librerfq')) :
                ($error->getMessage() === 'tax_rate' ? (__('Matching WooCommerce tax rate is missing. Check tax settings.', 'librerfq')) :
                (__('Could not create order. Check validity, products and existing orders.', 'librerfq')));
            wp_die(esc_html($message), '', ['response' => 409, 'back_link' => true]);
        }
        wp_safe_redirect(add_query_arg(['page' => 'librerfq-requests', 'request' => $id], admin_url('admin.php')), 303);
        exit;
    }
}

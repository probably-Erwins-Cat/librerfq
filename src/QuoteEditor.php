<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class QuoteEditor
{
    public static function register(): void
    {
        add_action('admin_post_librerfq_quote', [self::class, 'handle']);
    }

    private static function url(int $id): string
    {
        return add_query_arg(['page' => 'librerfq-requests', 'request' => $id], admin_url('admin.php'));
    }

    private static function decimal($value, float $min, float $max): string
    {
        if (!is_string($value) || !preg_match('/^[0-9]+(?:[.,][0-9]{1,6})?$/D', $value)) {
            throw new \InvalidArgumentException();
        }
        $number = str_replace(',', '.', $value);
        if ((float) $number < $min || (float) $number > $max) {
            throw new \InvalidArgumentException();
        }
        return $number;
    }

    private static function quantity($value): int
    {
        $quantity = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]]);
        if ($quantity === false) {
            throw new \InvalidArgumentException('quantity');
        }
        return $quantity;
    }

    public static function editItems(array $data, array $post, string $operation): array
    {
        $items = [];
        foreach ($data['items'] as $i => $item) {
            $input = $post['items'][$i] ?? [];
            if (!empty($input['remove'])) {
                continue;
            }
            $item['quantity'] = self::quantity($input['quantity'] ?? null);
            $item['unit_price'] = ($input['unit_price'] ?? '') === '' ? '' : self::decimal($input['unit_price'], 0, 100000000);
            $item['discount_percent'] = self::decimal($input['discount_percent'] ?? null, 0, 100);
            $item['tax_percent'] = ($input['tax_percent'] ?? '') === '' ? '' : self::decimal($input['tax_percent'], 0, 100);
            if (!empty($item['custom'])) {
                $item['name'] = sanitize_text_field($input['name'] ?? '');
                $item['sku'] = sanitize_text_field($input['sku'] ?? '');
                if ($item['name'] === '') {
                    throw new \InvalidArgumentException('item name');
                }
                $item['tax_class'] = self::taxClass($input['tax_class'] ?? '');
            }
            foreach (array_keys(I18n::languages()) as $lang) {
                if (!isset($post['translated_names'][$i][$lang])) {
                    continue;
                }
                $name = sanitize_text_field($post['translated_names'][$i][$lang]);
                if ($name === '') {
                    unset($item['name_translations'][$lang]);
                } else {
                    $item['name_translations'][$lang] = $name;
                }
            }
            $items[] = $item;
        }
        if ($operation === 'add_product') {
            $product = wc_get_product(absint($post['add_product'] ?? 0));
            if (!$product || !in_array($product->get_type(), ['simple', 'variation'], true) || $product->get_status() !== 'publish') {
                throw new \InvalidArgumentException('product');
            }
            $variation = $product->is_type('variation');
            $item = ['product_id' => $variation ? $product->get_parent_id() : $product->get_id(),
                'variation_id' => $variation ? $product->get_id() : 0, 'attributes' => $variation ? $product->get_variation_attributes() : [],
                'name' => $product->get_name(), 'sku' => $product->get_sku(), 'quantity' => self::quantity($post['add_quantity'] ?? null),
                'unit_price' => QuoteCalculation::netUnitPrice($product),
                'discount_percent' => '0', 'tax_percent' => $product->is_taxable() ? '' : '0'];
            foreach (I18n::languages() as $key => $locale) {
                if ($key === I18n::key($data['locale'])) {
                    continue;
                }
                $name = apply_filters('librerfq_product_name', $item['name'], $product->get_id(), $locale);
                if (is_string($name) && trim($name) !== '' && $name !== $item['name']) {
                    $item['name_translations'][$key] = sanitize_text_field($name);
                }
            }
            $items[] = $item;
        } elseif ($operation === 'add_custom') {
            $name = sanitize_text_field($post['custom_name'] ?? '');
            if ($name === '') {
                throw new \InvalidArgumentException('item name');
            }
            $items[] = ['custom' => true, 'product_id' => 0, 'variation_id' => 0, 'attributes' => [], 'name' => $name,
                'sku' => sanitize_text_field($post['custom_sku'] ?? ''), 'quantity' => self::quantity($post['custom_quantity'] ?? null),
                'unit_price' => self::decimal($post['custom_price'] ?? null, 0, 100000000),
                'discount_percent' => '0', 'tax_percent' => self::decimal($post['custom_tax'] ?? null, 0, 100),
                'tax_class' => self::taxClass($post['custom_tax_class'] ?? '')];
        }
        if (!$items) {
            throw new \InvalidArgumentException('empty quote');
        }
        return $items;
    }

    private static function taxClass($value): string
    {
        if (!is_string($value) || !in_array($value, array_merge([''], \WC_Tax::get_tax_class_slugs()), true)) {
            throw new \InvalidArgumentException('tax class');
        }
        return $value;
    }

    private static function applyDraftChanges(array $data, array $post, string $operation): array
    {
        $data['items'] = self::editItems($data, $post, $operation);
        foreach (['discount_percent', 'early_payment_percent'] as $key) {
            $data['terms'][$key] = self::decimal($post['terms'][$key] ?? null, 0, 100);
        }
        $shipping = $post['terms']['shipping_cost'] ?? '';
        $data['terms']['shipping_cost'] = $shipping === '' ? null : self::decimal($shipping, 0, 100000000);
        $data['terms']['shipping_tax_percent'] = ($post['terms']['shipping_tax_percent'] ?? '') === '' ? '' : self::decimal($post['terms']['shipping_tax_percent'], 0, 100);
        $days = $post['terms']['early_payment_days'] ?? '';
        $data['terms']['early_payment_days'] = $days === '' ? null : filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
        if ($data['terms']['early_payment_days'] === false) {
            throw new \InvalidArgumentException('early payment days');
        }
        foreach (['payment', 'delivery', 'special_terms'] as $key) {
            $data['terms'][$key] = sanitize_textarea_field($post['terms'][$key] ?? '');
        }
        foreach (array_keys(I18n::languages()) as $lang) {
            if ($lang === I18n::key($data['locale'])) {
                continue;
            }
            if (isset($post['translations'][$lang])) {
                foreach (['payment', 'delivery', 'special_terms'] as $key) {
                    $data['terms']['translations'][$lang][$key] = sanitize_textarea_field($post['translations'][$lang][$key] ?? '');
                }
            }
        }
        $date = $post['terms']['valid_until'] ?? '';
        if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ||
            !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)))) {
            throw new \InvalidArgumentException();
        }
        $data['terms']['valid_until'] = $date ?: null;
        return $data;
    }

    public static function handle(): void
    {
        if (!current_user_can('manage_woocommerce') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('403', '', 403);
        }
        $id = absint($_POST['request_id'] ?? 0);
        check_admin_referer('librerfq_quote_' . $id);
        $post = wp_unslash($_POST);
        $operation = $post['operation'] ?? '';
        $quoteId = absint($post['quote_id'] ?? 0);
        try {
            if ($operation === 'draft') {
                Quotes::draft($id, $quoteId ?: null);
            } else {
                Quotes::syncContact($id);
                $quote = Quotes::find($quoteId);
                $version = filter_var($post['edit_version'] ?? null, FILTER_VALIDATE_INT);
                if (!$quote || (int) $quote['request_id'] !== $id || $version === false || $version === null) {
                    throw new \RuntimeException();
                }
                if ($operation === 'calculate') {
                    try {
                        $data = QuoteCalculation::calculate($quote['snapshot']);
                    } catch (\RuntimeException $error) {
                        $labels = [
                            'taxes_disabled' => __('WooCommerce taxes are disabled.', 'librerfq'),
                            'tax_rate' => __('No matching tax rate for the address.', 'librerfq'),
                            'shipping_rate' => __('No supported flat rate or free shipping method found.', 'librerfq'),
                            'custom_line' => __('Quotes with custom lines require manual pricing.', 'librerfq'),
                        ];
                        wp_die(esc_html($labels[$error->getMessage()] ?? __('Shop calculation could not be determined. Review the terms manually.', 'librerfq')), '', ['response' => 409, 'back_link' => true]);
                    }
                    if (!Quotes::save($quoteId, $version, $data, $quote['reason'])) {
                        throw new \RuntimeException();
                    }
                } elseif ($operation === 'freeze') {
                    if (!isset($post['confirm']) || !Quotes::ready($quote) || !Quotes::freeze($quoteId, $version)) {
                        throw new \RuntimeException();
                    }
                } elseif (in_array($operation, ['save', 'add_product', 'add_custom'], true)) {
                    $data = self::applyDraftChanges($quote['snapshot'], $post, $operation);
                    if (!Quotes::save($quoteId, $version, $data, sanitize_textarea_field($post['reason'] ?? ''))) {
                        throw new \RuntimeException();
                    }
                } else {
                    throw new \InvalidArgumentException();
                }
            }
        } catch (\InvalidArgumentException | \RuntimeException $error) {
            wp_die(esc_html(__('Invalid input or stale quote. Reload and try again.', 'librerfq')), '', ['response' => 409, 'back_link' => true]);
        }
        wp_safe_redirect(self::url($id), 303);
        exit;
    }

    private static function fields(int $id, ?array $quote): void
    {
        wp_nonce_field('librerfq_quote_' . $id);
        echo '<input type="hidden" name="action" value="librerfq_quote"><input type="hidden" name="request_id" value="' . $id . '">';
        if ($quote) {
            echo '<input type="hidden" name="quote_id" value="' . (int) $quote['id'] . '"><input type="hidden" name="edit_version" value="' . (int) $quote['edit_version'] . '">';
        }
    }

    public static function render(int $id): void
    {
        Quotes::syncContact($id);
        $latest = Quotes::latest($id);
        $quote = $latest;
        if (isset($_GET['quote'])) {
            $selected = Quotes::find(absint($_GET['quote']));
            if ($selected && (int) $selected['request_id'] === $id) {
                $quote = $selected;
            }
        }
        require __DIR__ . '/quote-editor.php';
    }
}

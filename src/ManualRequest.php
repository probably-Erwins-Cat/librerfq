<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class ManualRequest
{
    public static function register(): void
    {
        add_action('admin_post_librerfq_manual_request', [self::class, 'handle']);
    }

    public static function create(array $data): int
    {
        $contact = $data['contact'] ?? [];
        $billing = $data['billing'] ?? [];
        $shipping = empty($data['different']) ? null : ($data['shipping'] ?? []);
        foreach (['first_name', 'last_name'] as $field) {
            if (empty($billing[$field])) {
                $billing[$field] = $contact[$field] ?? '';
            }
            if ($shipping !== null && empty($shipping[$field])) {
                $shipping[$field] = $contact[$field] ?? '';
            }
        }
        $items = [];
        foreach ((array) ($data['items'] ?? []) as $line) {
            $id = absint($line['product'] ?? 0);
            $qty = filter_var($line['quantity'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]]);
            if (!$id) {
                continue;
            }
            $product = wc_get_product($id);
            if (!$qty || !$product || !in_array($product->get_type(), ['simple', 'variation'], true) || $product->get_status() !== 'publish') {
                throw new \InvalidArgumentException('product');
            }
            if (isset($items[$id])) {
                $items[$id]['quantity'] += $qty;
                if ($items[$id]['quantity'] > 999999) {
                    throw new \InvalidArgumentException('quantity');
                }
            } else {
                $items[$id] = ['product' => $product, 'quantity' => $qty];
            }
        }
        $locale = $data['locale'] ?? '';
        $custom = [];
        if (trim((string) ($data['custom_name'] ?? '')) !== '') {
            $custom[] = ['name' => $data['custom_name'], 'quantity' => $data['custom_quantity'] ?? null];
        }
        if ((!$items && !$custom) || !in_array($locale, I18n::languages(), true)) {
            throw new \InvalidArgumentException('request');
        }
        $cart = new class () extends \WC_Cart {
            public function __construct()
            {
            }
            public function get_cart()
            {
                return [];
            }
        };
        return Requests::create($contact, $billing, $shipping, (string) ($data['message'] ?? ''), $locale, $cart, [], $items, false, $custom);
    }

    public static function handle(): void
    {
        if (!current_user_can('manage_woocommerce') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('403', '', 403);
        }
        check_admin_referer('librerfq_manual_request');
        try {
            $id = self::create(wp_unslash($_POST));
        } catch (\Throwable $error) {
            wp_die(esc_html(__('Check contact details, address, products and quantities.', 'librerfq')), '', ['response' => 400, 'back_link' => true]);
        }
        wp_safe_redirect(add_query_arg(['page' => 'librerfq-requests', 'request' => $id], admin_url('admin.php')), 303);
        exit;
    }

    private static function field(string $group, string $key, string $label, bool $required = false): void
    {
        ?><label><?= esc_html($label) ?><?= $required ? ' *' : '' ?><br>
        <?php if ($key === 'country'): ?>
        <select class="widefat" name="<?= $group ?>[country]" <?= $required ? 'required' : '' ?>>
        <?php foreach (WC()->countries->get_countries() as $code => $name): ?><option value="<?= esc_attr($code) ?>" <?php selected($code, WC()->countries->get_base_country()); ?>><?= esc_html($name) ?></option><?php endforeach; ?>
        </select>
        <?php else: ?><input class="widefat" type="<?= $key === 'email' ? 'email' : 'text' ?>" name="<?= $group ?>[<?= $key ?>]" <?= $required ? 'required' : '' ?>><?php endif; ?></label><?php
    }

    public static function page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('403', '', 403);
        }
        require __DIR__ . '/manual-request.php';
    }
}

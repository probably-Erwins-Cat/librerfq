<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class Frontend
{
    private static string $error = '';
    private static array $values = [];
    private static bool $productButtonShown = false;

    public static function register(): void
    {
        if (is_checkout() && (is_order_received_page() || is_checkout_pay_page())) {
            return;
        }
        add_action('wp_enqueue_scripts', static function () {
            wp_enqueue_style('librerfq', plugins_url('form.css', dirname(__DIR__) . '/librerfq.php'), [], '1.0.0-rc.1');
        });
        if (is_product() || is_cart()) {
            add_action('template_redirect', [self::class, 'manageList'], 1);
        }
        if (is_product()) {
            if (!wp_is_block_theme()) {
                add_action('woocommerce_single_product_summary', static function () {echo self::productButton();}, 35);
            }
            foreach (['woocommerce/add-to-cart-form', 'woocommerce/add-to-cart-with-options'] as $block) {
                add_filter('render_block_' . $block, static function ($html) {return $html . self::productButton();});
            }
            return;
        }
        if (is_cart() && isset($_GET['librerfq'])) {
            add_action('template_redirect', static function () {
                if (WC()->session && !WC()->session->has_session()) {
                    WC()->session->set_customer_session_cookie(true);
                }
            }, 1);
            add_action('template_redirect', [self::class, 'submit'], 5);
            add_filter('the_content', static function ($html) {
                return is_main_query() && in_the_loop() && is_cart() ? self::form() : $html;
            }, 99);
            return;
        }
        // Keep the link outside WooCommerce's client-rendered block tree.
        add_filter('the_content', static function ($html) {
            if (!is_main_query() || !in_the_loop() || (!self::cartItems() && !self::listItems())) {
                return $html;
            }
            return (is_cart() ? self::listSummary() : '') . '<div class="lrfq-action"' . ButtonSettings::style() . '><a class="button" href="' .
                esc_url(add_query_arg('librerfq', 'form', wc_get_cart_url())) . '">' .
                esc_html(ButtonSettings::text('request')) . '</a></div>' . $html;
        }, 30);
    }

    private static function allowedProduct(int $id): ?\WC_Product
    {
        $p = wc_get_product($id);
        if (!$p || !in_array($p->get_type(), ['simple', 'variation'], true) || $p->get_status() !== 'publish') {
            return null;
        }
        if (ProductRules::mode($p) === 'disabled') {
            return null;
        }
        if ($p->is_type('variation') && get_post_status($p->get_parent_id()) !== 'publish') {
            return null;
        }
        if ($p->get_catalog_visibility() === 'hidden') {
            return null;
        }
        return $p;
    }

    private static function listItems(): array
    {
        $items = [];
        foreach ((array) WC()->session->get('librerfq_list', []) as $id => $qty) {
            $product = self::allowedProduct((int) $id);
            if ($product && $qty > 0) {
                $items[(int) $id] = ['product' => $product, 'quantity' => (int) $qty];
            }
        }
        return $items;
    }

    private static function extraItems(): array
    {
        $items = self::listItems();
        foreach (self::cartItems() as $line) {
            unset($items[$line['data']->get_id()]);
        }
        return $items;
    }

    private static function cartItems(): array
    {
        return array_filter(WC()->cart->get_cart(), static fn ($line) => ProductRules::mode($line['data']) !== 'disabled');
    }

    public static function shortcode($attributes = []): string
    {
        if (!function_exists('WC') || !WC()->cart || !WC()->session) {
            return '';
        }
        $attributes = shortcode_atts(['product_id' => 0], (array) $attributes, 'librerfq_request');
        $id = absint($attributes['product_id']);
        if (!$id && is_product()) {
            $id = get_queried_object_id();
        }
        wp_enqueue_style('librerfq', plugins_url('form.css', dirname(__DIR__) . '/librerfq.php'), [], '1.0.0-rc.1');
        if (!$id) {
            return '<div class="lrfq-action"' . ButtonSettings::style() . '><a class="button" href="' . esc_url(self::formUrl()) . '">' . esc_html(ButtonSettings::text('request')) . '</a></div>';
        }
        if (!WC()->session->has_session() && !headers_sent()) {
            WC()->session->set_customer_session_cookie(true);
        }
        return self::productButton($id, true);
    }

    private static function formUrl(): string
    {
        return add_query_arg('librerfq', 'form', wc_get_cart_url());
    }

    public static function manageList(): void
    {
        if (!WC()->session->has_session()) {
            WC()->session->set_customer_session_cookie(true);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['lrfq_list_action'])) {
            return;
        }
        if (!wp_verify_nonce((string) ($_POST['lrfq_list_nonce'] ?? ''), 'lrfq_list_' . self::token())) {
            wp_die(esc_html(__('Invalid session', 'librerfq')), '', 403);
        }
        $list = (array) WC()->session->get('librerfq_list', []);
        $id = absint($_POST['librerfq_product'] ?? 0);
        if ($_POST['lrfq_list_action'] === 'remove') {
            unset($list[$id]);
        } elseif ($_POST['lrfq_list_action'] === 'add') {
            $qty = filter_var($_POST['librerfq_quantity'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]]);
            if (!$qty || !self::allowedProduct($id)) {
                wp_die(esc_html(__('Invalid product or quantity', 'librerfq')), '', 400);
            }
            $list[$id] = $qty;
        }
        WC()->session->set('librerfq_list', $list);
        wp_safe_redirect(is_product() ? get_permalink(get_queried_object_id()) : wc_get_cart_url(), 303);
        exit;
    }

    private static function listSummary(): string
    {
        $items = self::listItems();
        if (!$items) {
            return '';
        }
        $html = '<div class="lrfq"' . ButtonSettings::style() . '>'
            . '<h3>' . esc_html(ButtonSettings::text('list')) . '</h3>'
            . '<p>' . esc_html(__('These requested quantities are included when requesting a quote for the cart.', 'librerfq')) . '</p>';
        foreach ($items as $id => $item) {
            $html .= '<form method="post" class="lrfq-action" action="' . esc_url(wc_get_cart_url()) . '">'
                . wp_nonce_field('lrfq_list_' . self::token(), 'lrfq_list_nonce', false, false)
                . '<input type="hidden" name="librerfq_product" value="' . $id . '">'
                . '<strong>' . esc_html($item['product']->get_name() . ' × ' . $item['quantity']) . '</strong>'
                . '<button name="lrfq_list_action" value="remove">'
                . esc_html(__('Remove', 'librerfq')) . '</button></form>';
        }
        return $html . '</div>';
    }

    private static function productButton(int $id = 0, bool $shortcode = false): string
    {
        if (!$shortcode && self::$productButtonShown) {
            return '';
        }
        $product = wc_get_product($id ?: get_queried_object_id());
        if (!$product || ProductRules::mode($product) === 'disabled' || (!$shortcode && ProductRules::mode($product) === 'shortcode')) {
            return '';
        }
        $ids = $product->is_type('variable') ? $product->get_children() : [$product->get_id()];
        $products = [];
        foreach ($ids as $candidateId) {
            $candidate = self::allowedProduct((int) $candidateId);
            if ($candidate) {
                $products[] = $candidate;
            }
        }
        if (!$products) {
            return '';
        }
        if (!$shortcode) {
            self::$productButtonShown = true;
        }
        $html = '<form class="lrfq-action lrfq-product-action"' . ButtonSettings::style()
            . ' method="post" action="' . esc_url($shortcode ? wc_get_cart_url() : get_permalink($product->get_id())) . '">'
            . '<input type="hidden" name="lrfq_list_nonce" value="' . esc_attr(wp_create_nonce('lrfq_list_' . self::token())) . '">';
        if (count($products) === 1) {
            $html .= '<input type="hidden" name="librerfq_product" value="' . $products[0]->get_id() . '">';
        } else {
            $html .= '<label>' . esc_html(__('Variation', 'librerfq')) . '<select name="librerfq_product">';
            foreach ($products as $candidate) {
                $html .= '<option value="' . $candidate->get_id() . '">' . esc_html($candidate->get_name()) . '</option>';
            }
            $html .= '</select></label>';
        }
        $list = self::listItems();
        $quantity = count($products) === 1 ? ($list[$products[0]->get_id()]['quantity'] ?? 1) : 1;
        $quantityId = wp_unique_id('lrfq-product-quantity-');
        $hint = ButtonSettings::showHint() ? '<strong class="lrfq-product-hint">' . esc_html(ButtonSettings::text('hint')) . '</strong>' : '';
        return $html . $hint
            . '<div class="quantity">'
            . '<label class="screen-reader-text" for="' . esc_attr($quantityId) . '">'
            . esc_html(__('Requested quantity', 'librerfq')) . '</label>'
            . '<input id="' . esc_attr($quantityId) . '" class="input-text qty text" type="number"'
            . ' name="librerfq_quantity" min="1" max="999999" required value="' . (int) $quantity . '">'
            . '</div><button class="button alt wp-element-button" name="lrfq_list_action" value="add">'
            . esc_html(ButtonSettings::text('add')) . '</button>'
            . '<a class="lrfq-list-link" href="' . esc_url(wc_get_cart_url()) . '">'
            . esc_html(ButtonSettings::text('list') . ' (' . count($list) . ')') . '</a></form>';
    }

    private static function token(): string
    {
        $token = WC()->session->get('librerfq_token');
        if (!$token) {
            $token = wp_generate_password(40, false);
            WC()->session->set('librerfq_token', $token);
        }
        return $token;
    }

    private static function action(): string
    {
        $lines = [];
        foreach (self::cartItems() as $key => $line) {
            $lines[$key] = $line['quantity'];
        }
        $lines['extra'] = WC()->session->get('librerfq_list', []);
        return 'librerfq_' . self::token() . '_' . wp_json_encode($lines);
    }

    public static function submit(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['lrfq'])) {
            return;
        }
        $nonce = $_POST['lrfq_nonce'] ?? '';
        if (!is_string($nonce) || !wp_verify_nonce($nonce, self::action()) || (!self::cartItems() && !self::extraItems())) {
            self::$error = __('Session or cart changed. Please review your cart.', 'librerfq');
            return;
        }
        if (!empty($_POST['lrfq_website']) || !SpamProtection::permit(
            sanitize_email(is_string($_POST['lrfq']['email'] ?? null) ? wp_unslash($_POST['lrfq']['email']) : ''),
            (string) WC()->session->get_customer_id(),
            (string) ($_SERVER['REMOTE_ADDR'] ?? '')
        )) {
            self::$error = __('Request temporarily blocked. Try again later.', 'librerfq');
            return;
        }
        try {
            $key = hash_hmac('sha256', self::action() . '|' . WC()->session->get_customer_id(), wp_salt('nonce'));
            $created = false;
            $id = self::save(wp_unslash($_POST['lrfq']), $key, $created);
        } catch (\InvalidArgumentException $e) {
            self::$error = __('Please check the required fields, email address and quantities.', 'librerfq');
            return;
        } catch (\RuntimeException | \JsonException $e) {
            self::$error = __('Could not save your request. Please try again later.', 'librerfq');
            return;
        }
        WC()->session->set('librerfq_token', null);
        WC()->session->set('librerfq_list', []);
        $request = Requests::find($id);
        WC()->session->set('librerfq_receipt', $request['number']);
        $result = $created ? Mail::notify($request) : ['customer' => null];
        WC()->session->set('librerfq_customer_mail', $result['customer']);
        WC()->session->set('librerfq_auto_sent', $created && Automation::process($request));
        wp_safe_redirect(add_query_arg('librerfq', 'received', wc_get_cart_url()), 303);
        exit;
    }

    private static function save(mixed $data, ?string $submissionKey = null, ?bool &$created = null): int
    {
        if (!is_array($data)) {
            throw new \InvalidArgumentException();
        }
        foreach ($data as $key => $value) {
            if (!is_string($value) || strlen($value) > ($key === 'message' ? 6000 : 600)) {
                throw new \InvalidArgumentException();
            }
            self::$values[$key] = trim($value);
        }
        $v = self::$values;
        $amounts = [];
        foreach (self::cartItems() as $key => $item) {
            $qty = filter_var(
                $v['qty_' . $key] ?? '',
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 999999]]
            );
            if (!$qty) {
                throw new \InvalidArgumentException();
            }
            $amounts[$key] = $qty;
        }
        $shipping = null;
        if (isset($v['different'])) {
            $shipping = [];
            foreach ($v as $key => $value) {
                if (str_starts_with($key, 'ship_')) {
                    $shipping[substr($key, 5)] = $value;
                }
            }
        }
        WC()->cart->calculate_totals();
        $extras = self::extraItems();
        foreach ($extras as $id => &$extra) {
            $qty = filter_var($v['qty_extra_' . $id] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]]);
            if (!$qty) {
                throw new \InvalidArgumentException('quantity');
            }
            $extra['quantity'] = $qty;
        }
        unset($extra);
        return Requests::create($v, $v, $shipping, $v['message'] ?? '', get_locale(), WC()->cart, $amounts, $extras, true, [], $submissionKey, $created);
    }

    private static function field(string $key, string $label, bool $required = false, string $type = 'text'): void
    {
        $value = self::$values[$key] ?? '';
        echo '<label>' . esc_html($label) . ($required ? ' *' : '');
        $attributes = ' name="lrfq[' . esc_attr($key) . ']"' . ($required ? ' required' : '');
        if ($type === 'country') {
            echo '<select' . $attributes . '><option value="">–</option>';
            foreach (WC()->countries->get_countries() as $code => $name) {
                echo '<option value="' . esc_attr($code) . '"' . selected($value, $code, false) . '>' . esc_html($name) . '</option>';
            }
            echo '</select>';
        } else {
            echo '<input type="' . esc_attr($type) . '" maxlength="150" value="' . esc_attr($value) . '"' . $attributes . '>';
        }
        echo '</label>';
    }

    private static function address(string $prefix): void
    {
        self::field($prefix . 'company', __('Company, school or institution', 'librerfq'));
        self::field($prefix . 'address_1', __('Street address', 'librerfq'), true);
        self::field($prefix . 'address_2', __('Address line 2', 'librerfq'));
        self::field($prefix . 'postcode', _x('Postal code', "Frontend", 'librerfq'), true);
        self::field($prefix . 'city', __('City', 'librerfq'), true);
        self::field($prefix . 'state', __('State / region', 'librerfq'));
        self::field($prefix . 'country', __('Country', 'librerfq'), true, 'country');
    }

    public static function form(): string
    {
        $back = '<a href="' . esc_url(wc_get_cart_url()) . '">' . esc_html(__('Back to cart', 'librerfq')) . '</a>';
        $receipt = WC()->session->get('librerfq_receipt');
        if (($_GET['librerfq'] ?? '') === 'received' && $receipt && !self::$error) {
            $sent = WC()->session->get('librerfq_customer_mail');
            $notice = $sent === null ? '' : ($sent
                ? __('A confirmation email has been sent.', 'librerfq')
                : __('The confirmation email could not be sent. Please keep your request number and do not resubmit.', 'librerfq'));
            if (WC()->session->get('librerfq_auto_sent')) {
                $notice .= ' ' . __('Your quotation has also been sent by email.', 'librerfq');
            }
            return '<div class="lrfq"><h2>' . __('Request saved', 'librerfq') . '</h2><p><strong>' .
                esc_html($receipt) . '</strong> · ' . __('No order placed.', 'librerfq') .
                '</p>' . ($notice !== '' ? '<p>' . esc_html($notice) . '</p>' : '') . $back . '</div>';
        }
        if (!self::cartItems() && !self::extraItems()) {
            return '<p>' . __('No items available for quotation.', 'librerfq') . '</p>' . $back;
        }
        wp_enqueue_script('librerfq', plugins_url('form.js', dirname(__DIR__) . '/librerfq.php'), [], '1.0.0-rc.1', true);
        $different = isset(self::$values['different']);
        ob_start();
        require __DIR__ . '/form.php';
        return ob_get_clean();
    }
}

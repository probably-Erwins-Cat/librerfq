<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class ProductRules
{
    private const META = '_librerfq_mode';

    public static function mode(\WC_Product $product): string
    {
        if ($product->is_type('variation')) {
            $product = wc_get_product($product->get_parent_id()) ?: $product;
        }
        $mode = $product->get_meta(self::META);
        if (in_array($mode, ['auto', 'shortcode', 'disabled'], true)) {
            return $mode;
        }
        $rules = [];
        foreach ($product->get_category_ids() as $id) {
            foreach (array_merge([$id], get_ancestors($id, 'product_cat', 'taxonomy')) as $category) {
                $rule = get_term_meta($category, self::META, true);
                if (in_array($rule, ['auto', 'shortcode', 'disabled'], true)) {
                    $rules[] = $rule;
                    break;
                }
            }
        }
        if (in_array('disabled', $rules, true)) {
            return 'disabled';
        }
        if (in_array('shortcode', $rules, true)) {
            return 'shortcode';
        }
        return 'auto';
    }

    private static function options(): array
    {
        return ['' => __('Inherit category rule', 'librerfq'), 'auto' => __('Show automatically', 'librerfq'),
            'shortcode' => __('Button via shortcode', 'librerfq'), 'disabled' => __('Disable requests', 'librerfq')];
    }

    private static function categoryField(int $id = 0): void
    {
        wp_nonce_field('librerfq_category_rule', 'librerfq_category_nonce');
        $value = $id ? get_term_meta($id, self::META, true) : '';
        echo '<select name="' . esc_attr(self::META) . '">';
        foreach (self::options() as $mode => $label) {
            echo '<option value="' . esc_attr($mode) . '" ' . selected($value, $mode, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select><p class="description">' . esc_html(__('Products inherit the nearest category rule. Explicit product settings take precedence.', 'librerfq')) . '</p>';
    }

    public static function register(): void
    {
        add_action('woocommerce_product_options_general_product_data', static function () {

            woocommerce_wp_select([
                'id' => self::META,
                'label' => __('LibreRFQ quote requests', 'librerfq'),
                'options' => self::options(),
                'description' => __('Applies to all variations. Shortcode mode still allows requests from the cart.', 'librerfq'),
                'desc_tip' => true,
            ]);
        });
        add_action('woocommerce_admin_process_product_object', static function ($product) {
            if (!current_user_can('edit_post', $product->get_id())) {
                return;
            }
            if (!isset($_POST[self::META]) || !is_string($_POST[self::META])) {
                return;
            }
            $mode = sanitize_key(wp_unslash($_POST[self::META]));
            if (in_array($mode, ['auto', 'shortcode', 'disabled'], true)) {
                $product->update_meta_data(self::META, $mode);
            } else {
                $product->delete_meta_data(self::META);
            }
        });
        add_action('product_cat_add_form_fields', static function () {
            echo '<div class="form-field"><label>' . esc_html(__('LibreRFQ quote requests', 'librerfq')) . '</label>';
            self::categoryField();
            echo '</div>';
        });
        add_action('product_cat_edit_form_fields', static function ($term) {
            echo '<tr class="form-field"><th>' . esc_html(__('LibreRFQ quote requests', 'librerfq')) . '</th><td>';
            self::categoryField((int) $term->term_id);
            echo '</td></tr>';
        });
        $save = static function ($id) {
            if (!current_user_can('manage_product_terms') || !isset($_POST[self::META]) || !is_string($_POST[self::META]) ||
                !wp_verify_nonce((string) ($_POST['librerfq_category_nonce'] ?? ''), 'librerfq_category_rule')) {
                return;
            }
            $mode = sanitize_key(wp_unslash($_POST[self::META]));
            if (in_array($mode, ['auto', 'shortcode', 'disabled'], true)) {
                update_term_meta($id, self::META, $mode);
            } else {
                delete_term_meta($id, self::META);
            }
        };
        add_action('created_product_cat', $save);
        add_action('edited_product_cat', $save);
    }
}

<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class Settings
{
    public static function register(): void
    {
        add_action('wp_ajax_librerfq_preview', static function () {
            check_ajax_referer('librerfq_settings');
            if (!current_user_can('manage_woocommerce')) {
                wp_die(-1);
            }
            try {
                wp_send_json_success(Numbers::preview(Numbers::clean(wp_unslash($_POST))));
            } catch (\RuntimeException $e) {
                wp_send_json_error();
            }
        });
    }

    public static function page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(-1);
        }
        $invalid = __('Please check the prefix and seed.', 'librerfq');
        if (isset($_POST['lrfq_save'])) {
            check_admin_referer('librerfq_settings');
            try {
                $new = Numbers::clean(wp_unslash($_POST));
                if (Numbers::seedLocked() && $new['seed'] !== get_option(Numbers::OPTION)['seed']) {
                    echo '<div class="notice notice-error"><p>' . __('The seed is permanently locked after the first allocation.', 'librerfq') . '</p></div>';
                } elseif (Numbers::preview($new)['locked']) {
                    echo '<div class="notice notice-error"><p>' . __('Series already started. Choose a new prefix.', 'librerfq') . '</p></div>';
                } else {
                    update_option(Numbers::OPTION, $new, false);
                    echo '<div class="notice notice-success"><p>' . __('Saved.', 'librerfq') . '</p></div>';
                }
            } catch (\RuntimeException $e) {
                echo '<div class="notice notice-error"><p>' . $invalid . '</p></div>';
            }
        }
        $cfg = get_option(Numbers::OPTION);
        if (isset($_POST['lrfq_quote_save'])) {
            check_admin_referer('librerfq_quote_numbers');
            $style = sanitize_key($_POST['quote_style'] ?? '');
            if (!isset(Quotes::STYLES[$style])) {
                wp_die('400', '', 400);
            }
            update_option(Quotes::OPTION, $style, false);
            echo '<div class="notice notice-success"><p>' . __('Quote format saved.', 'librerfq') . '</p></div>';
        }
        $seedLocked = Numbers::seedLocked();
        wp_enqueue_script('librerfq-settings', plugins_url('settings.js', __FILE__), [], '1.0.0-rc.1', true);
        ?>
        <div class="wrap"><h1>LibreRFQ · <?= __('Numbering', 'librerfq') ?></h1>
        <h2><?= __('Request numbers', 'librerfq') ?></h2>
        <form id="lrfq-settings" method="post">
        <?php wp_nonce_field('librerfq_settings'); ?>
        <table class="form-table">
        <tr><th><label for="lrfq-prefix"><?= __('Prefix', 'librerfq') ?></label></th>
        <td><input id="lrfq-prefix" name="prefix" required pattern="[a-zA-Z0-9]{1,24}" maxlength="24" value="<?= esc_attr($cfg['prefix']) ?>"> A–Z, 0–9</td></tr>
        <tr><th><?= _x('Date', "Settings", 'librerfq') ?></th><td>
        <?php foreach (['year' => __('Year', 'librerfq'), 'month' => __('Month', 'librerfq'), 'day' => __('Day', 'librerfq')] as $key => $label): ?>
        <label><input type="checkbox" name="<?= $key ?>" <?php checked($cfg[$key]); ?>> <?= $label ?></label> &nbsp;
        <?php endforeach; ?></td></tr>
        <?php foreach ([
            'separator' => [__('Separator', 'librerfq'), [
                '-' => __('Hyphen (-)', 'librerfq'),
                '_' => __('Underscore (_)', 'librerfq'),
                '' => __('No separator', 'librerfq')]],
            'mode' => [__('Numbering', 'librerfq'), [
                'random' => __('Random · letters and digits', 'librerfq'),
                'digits' => __('Random · digits only', 'librerfq'),
                'serial' => __('Sequential', 'librerfq')]],
            'length' => [__('Length', 'librerfq'), [3 => 3, 4 => 4, 5 => 5, 6 => 6]],
        ] as $key => [$title,$choices]): ?>
        <tr><th><label for="lrfq-<?= $key ?>"><?= $title ?></label></th><td>
        <select id="lrfq-<?= $key ?>" name="<?= $key ?>">
        <?php foreach ($choices as $value => $label): ?>
        <option value="<?= esc_attr($value) ?>" <?php selected($cfg[$key], $value); ?>><?= esc_html($label) ?></option>
        <?php endforeach; ?></select></td></tr>
        <?php endforeach; ?>
        <tr><th><label for="lrfq-seed">Seed / Passphrase</label></th><td>
        <input id="lrfq-seed" class="regular-text" name="seed" required maxlength="120" autocomplete="off" value="<?= esc_attr($cfg['seed']) ?>" data-locked="<?= $seedLocked ? '1' : '0' ?>" <?= $seedLocked ? 'readonly' : '' ?>>
        <button type="button" class="button" id="lrfq-generate" <?php disabled($seedLocked); ?>><?= __('Generate random seed', 'librerfq') ?></button>
        <?php if ($seedLocked): ?><p class="description"><?= __('Locked after the first allocation. The seed remains fixed across date prefixes.', 'librerfq') ?></p><?php endif; ?>
        <p class="description"><?= __('Number or text. Stored in plain text. Do not use a real password.', 'librerfq') ?></p></td></tr>
        </table>
        <h2><?= __('First five reference numbers', 'librerfq') ?></h2>
        <output id="lrfq-preview" style="font:16px monospace;line-height:2;overflow-wrap:anywhere" data-invalid="<?= esc_attr($invalid) ?>"></output>
        <p id="lrfq-locked" hidden style="color:#a00"><?= __('Series already started. Choose another prefix for this change.', 'librerfq') ?></p>
        <p><?= __('Each prefix, date value and length keeps its original seed and mode. Existing references are preserved.', 'librerfq') ?></p>
        <?php submit_button(__('Save changes', 'librerfq'), 'primary', 'lrfq_save'); ?>
        </form>
        <hr>
        <form method="post">
        <?php wp_nonce_field('librerfq_quote_numbers'); ?>
        <h2><label for="lrfq-quote-style"><?= __('Quote numbers · revision suffix', 'librerfq') ?></label></h2>
        <select id="lrfq-quote-style" name="quote_style">
        <?php foreach (Quotes::STYLES as $key => $examples): ?>
            <option value="<?= esc_attr($key) ?>" <?php selected(get_option(Quotes::OPTION, 'numeric'), $key); ?>><?= esc_html('QUO-2026-12-FNW-' . Quotes::suffix($key, 1) . '  (' . $examples . ')') ?></option>
        <?php endforeach; ?>
        </select>
        <p class="description"><?= __('Applies from the first draft of each case. Existing quote series retain their format.', 'librerfq') ?></p>
        <?php submit_button(__('Save quote format', 'librerfq'), 'secondary', 'lrfq_quote_save'); ?>
        </form></div>
        <?php
    }
}

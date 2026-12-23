<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class ButtonSettings
{
    private const OPTION = 'librerfq_buttons';

    private static function defaults(): array
    {
        return [
            'request' => __('Request a quote', 'librerfq'),
            'add' => __('Add to quote list', 'librerfq'),
            'list' => __('Quote list', 'librerfq'),
            'submit' => __('Submit request', 'librerfq'),
            'hint' => __('Need a quote or a larger quantity? Just send us a request.', 'librerfq'),
        ];
    }

    private static function settings(): array
    {
        return array_replace(['custom_colors' => false, 'background' => '#20262a', 'text' => '#ffffff', 'hover' => '#394b54', 'show_hint' => true, 'labels' => []], (array) get_option(self::OPTION, []));
    }

    public static function text(string $kind): string
    {
        $cfg = self::settings();
        $lang = I18n::key(get_locale());
        return $cfg['labels'][$lang][$kind] ?? self::defaults()[$kind];
    }

    public static function showHint(): bool
    {
        return !empty(self::settings()['show_hint']);
    }

    public static function style(): string
    {
        $cfg = self::settings();
        if (!$cfg['custom_colors']) {
            return '';
        }
        $variables = [];
        foreach (['background' => 'bg', 'text' => 'fg', 'hover' => 'hover'] as $field => $name) {
            $color = sanitize_hex_color($cfg[$field]);
            if ($color) {
                $variables[] = '--lrfq-button-' . $name . ':' . $color;
            }
        }
        return $variables ? ' style="' . esc_attr(implode(';', $variables)) . '"' : '';
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('403', '', 403);
        }
        $cfg = self::settings();
        if (isset($_POST['lrfq_save_buttons'])) {
            check_admin_referer('librerfq_buttons');
            $input = wp_unslash($_POST);
            $cfg['custom_colors'] = !empty($input['custom_colors']);
            $cfg['show_hint'] = !empty($input['show_hint']);
            foreach (['background', 'text', 'hover'] as $field) {
                $cfg[$field] = sanitize_hex_color($input[$field] ?? '') ?: $cfg[$field];
            }
            foreach (array_keys(I18n::languages()) as $lang) {
                foreach (array_keys(self::defaults()) as $kind) {
                    $value = sanitize_text_field($input['labels'][$lang][$kind] ?? '');
                    if ($value === '') {
                        unset($cfg['labels'][$lang][$kind]);
                    } else {
                        $cfg['labels'][$lang][$kind] = $value;
                    }
                }
            }
            update_option(self::OPTION, $cfg, false);
            echo '<div class="notice notice-success"><p>' . esc_html(__('Saved.', 'librerfq')) . '</p></div>';
        }
        $labels = ['request' => __('Request button', 'librerfq'), 'add' => __('Product button', 'librerfq'), 'list' => __('Quote list link', 'librerfq'),
            'submit' => __('Form submit button', 'librerfq'), 'hint' => __('Product hint text', 'librerfq')];
        ?>
        <div class="wrap"><h1>LibreRFQ · <?= esc_html(__('Quote buttons', 'librerfq')) ?></h1>
        <form method="post"><?php wp_nonce_field('librerfq_buttons'); ?>
        <h2><?= esc_html(__('Appearance', 'librerfq')) ?></h2>
        <p><label><input type="checkbox" name="custom_colors" value="1" <?= checked($cfg['custom_colors'], true, false) ?>> <?= esc_html(__('Use custom button colors', 'librerfq')) ?></label></p>
        <p style="display:flex;flex-wrap:wrap;gap:20px">
        <?php foreach (['background' => __('Background color', 'librerfq'), 'text' => __('Text color', 'librerfq'), 'hover' => __('Hover color', 'librerfq')] as $field => $label): ?>
        <label><?= esc_html($label) ?><br><input type="color" name="<?= esc_attr($field) ?>" value="<?= esc_attr($cfg[$field]) ?>"></label>
        <?php endforeach; ?>
        </p>
        <p><label><input type="checkbox" name="show_hint" value="1" <?= checked($cfg['show_hint'], true, false) ?>> <?= esc_html(__('Show product hint text', 'librerfq')) ?></label></p>
        <h2><?= esc_html(__('Button text', 'librerfq')) ?></h2>
        <p class="description"><?= esc_html(__('Empty fields use the translated default text.', 'librerfq')) ?></p>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:16px;max-width:1100px">
        <?php foreach (I18n::languages() as $lang => $locale): $defaults = I18n::withLocale($lang, static fn () => self::defaults()); ?>
        <fieldset style="border:1px solid #c3c4c7;padding:12px;background:white;min-width:0"><legend><strong><?= esc_html(I18n::label($lang)) ?></strong></legend>
        <?php foreach ($labels as $key => $label): ?>
        <p><label><?= esc_html($label) ?><input class="widefat" name="labels[<?= esc_attr($lang) ?>][<?= esc_attr($key) ?>]" value="<?= esc_attr($cfg['labels'][$lang][$key] ?? '') ?>" placeholder="<?= esc_attr($defaults[$key]) ?>"></label></p>
        <?php endforeach; ?></fieldset>
        <?php endforeach; ?></div>
        <?php submit_button(__('Save buttons', 'librerfq'), 'primary', 'lrfq_save_buttons'); ?>
        </form></div>
        <?php
    }
}

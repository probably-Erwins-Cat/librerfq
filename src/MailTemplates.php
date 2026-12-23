<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class MailTemplates
{
    private const OPTION = 'librerfq_mail_templates';

    private static function defaultsFor(string $locale): array
    {
        return I18n::withLocale($locale, static fn () => [
            'customer' => [__('[{shop}] Quote request received · {reference}', 'librerfq'), __("Hello {name},\n\nThank you for your inquiry. We will review the requested quantities and get back to you. This confirmation is not a quotation. No order has been placed.", 'librerfq')],
            'shop' => [__('[{shop}] New quote request · {reference}', 'librerfq'), __('Please check availability and shipping costs before quoting.', 'librerfq')],
            'quote' => [__('Your quotation · {reference}', 'librerfq'), __('Thank you for your inquiry. Please find your quotation attached.', 'librerfq')],
            'status' => [__('Request status · {reference}', 'librerfq'), __('Current status: {status}', 'librerfq')],
            'reminder' => [__('Your quotation {reference} expires soon', 'librerfq'), __("Hello {name},\n\nYour quotation is valid until {valid_until}. Please contact us if you have any questions or would like a revision.", 'librerfq')],
            'decision_customer' => [__('Quotation decision · {reference}', 'librerfq'), __('Your decision has been recorded: {decision}. We will contact you about the next steps.', 'librerfq')],
            'decision_shop' => [__('[{shop}] Quotation decision · {reference}', 'librerfq'), __('The customer recorded the following decision: {decision}.', 'librerfq')],
        ]);
    }

    private static function defaults(): array
    {
        $result = [];
        foreach (I18n::languages() as $key => $locale) {
            foreach (self::defaultsFor($locale) as $kind => $fields) {
                $result[$kind][$key] = $fields;
            }
        }
        return $result;
    }

    public static function render(string $kind, string $locale, array $values): array
    {
        $lang = I18n::key($locale);
        $defaults = self::defaultsFor($locale)[$kind];
        $saved = get_option(self::OPTION, [])[$kind][$lang] ?? [];
        $tokens = [];
        foreach ($values as $key => $value) {
            $tokens['{' . $key . '}'] = (string) $value;
        }
        return [
            sanitize_text_field(strtr($saved[0] ?? $defaults[0], $tokens)),
            strtr($saved[1] ?? $defaults[1], $tokens),
        ];
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('403', '', 403);
        }

        $defaults = self::defaults();
        if (isset($_POST['lrfq_save_mail_templates'])) {
            check_admin_referer('librerfq_mail_templates');
            $input = wp_unslash($_POST['templates'] ?? []);
            $saved = (array) get_option(self::OPTION, []);
            foreach ($defaults as $kind => $languages) {
                foreach ($languages as $lang => $fields) {
                    unset($saved[$kind][$lang]);
                    $subject = $input[$kind][$lang][0] ?? '';
                    $body = $input[$kind][$lang][1] ?? '';
                    if (is_string($subject) && trim($subject) !== '') {
                        $saved[$kind][$lang][0] = sanitize_text_field($subject);
                    }
                    if (is_string($body) && trim($body) !== '') {
                        $saved[$kind][$lang][1] = sanitize_textarea_field($body);
                    }
                }
            }
            update_option(self::OPTION, $saved, false);
            echo '<div class="notice notice-success"><p>' . (__('Saved.', 'librerfq')) . '</p></div>';
        }
        $saved = get_option(self::OPTION, []);
        $labels = ['customer' => __('Acknowledgment (customer)', 'librerfq'), 'shop' => __('New request (shop)', 'librerfq'), 'quote' => __('Quote delivery', 'librerfq'), 'status' => __('Status update', 'librerfq'), 'reminder' => __('Expiry reminder', 'librerfq'),
            'decision_customer' => __('Decision confirmation (customer)', 'librerfq'), 'decision_shop' => __('Decision notification (shop)', 'librerfq')];
        ?>
        <div class="wrap"><h1>LibreRFQ · <?= __('Email templates', 'librerfq') ?></h1>
        <p><?= __('Empty fields use the displayed default. Request details, references and PDF attachments are still added automatically.', 'librerfq') ?></p>
        <p><?= __('Placeholders:', 'librerfq') ?> <code>{shop}</code> <code>{name}</code> <code>{reference}</code> <code>{status}</code> <?= __('(status update)', 'librerfq') ?> · <code>{valid_until}</code> <?= __('(expiry reminder)', 'librerfq') ?> · <code>{decision}</code> <?= __('(online decision)', 'librerfq') ?></p>
        <form method="post"><?php wp_nonce_field('librerfq_mail_templates'); ?>
        <?php foreach ($defaults as $kind => $languages): ?>
        <h2><?= esc_html($labels[$kind]) ?></h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,360px),1fr));gap:16px;max-width:1200px">
        <?php foreach ($languages as $lang => $fields): $prefix = "templates[$kind][$lang]"; ?>
        <fieldset style="border:1px solid #c3c4c7;padding:12px;background:white;min-width:0">
        <legend><strong><?= esc_html(I18n::label($lang)) ?></strong></legend>
        <label><?= __('Subject', 'librerfq') ?><input class="widefat" name="<?= esc_attr($prefix . '[0]') ?>" value="<?= esc_attr($saved[$kind][$lang][0] ?? $fields[0]) ?>" placeholder="<?= esc_attr($fields[0]) ?>"></label>
        <p><label><?= __('Message', 'librerfq') ?><textarea class="widefat" rows="6" name="<?= esc_attr($prefix . '[1]') ?>" placeholder="<?= esc_attr($fields[1]) ?>"><?= esc_textarea($saved[$kind][$lang][1] ?? $fields[1]) ?></textarea></label></p>
        </fieldset>
        <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
        <?php submit_button(__('Save templates', 'librerfq'), 'primary', 'lrfq_save_mail_templates'); ?>
        </form></div>
        <?php
    }
}

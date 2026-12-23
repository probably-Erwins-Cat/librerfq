<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class Admin
{
    private const PAGE = 'librerfq-requests';
    private const ACCESS = 'manage_woocommerce';

    private static function statuses(): array
    {
        return [
            'received' => __('New', 'librerfq'),
            'review' => __('In review', 'librerfq'),
            'quoted' => __('Quote sent', 'librerfq'),
            'closed' => __('Closed', 'librerfq'),
        ];
    }

    public static function register(): void
    {
        add_action('admin_menu', static function () {
            add_menu_page('LibreRFQ', 'LibreRFQ', self::ACCESS, self::PAGE, [self::class, 'page'], 'dashicons-clipboard', 57);
            add_submenu_page(self::PAGE, 'LibreRFQ', __('Requests', 'librerfq'), self::ACCESS, self::PAGE, [self::class, 'page']);
            add_submenu_page(self::PAGE, 'LibreRFQ', __('Quote delivery', 'librerfq'), 'manage_options', 'librerfq-settings', [self::class, 'settings']);
            add_submenu_page(self::PAGE, 'LibreRFQ', __('Email templates', 'librerfq'), 'manage_options', 'librerfq-mail', [MailTemplates::class, 'page']);
            add_submenu_page(self::PAGE, 'LibreRFQ', __('Quote buttons', 'librerfq'), 'manage_options', 'librerfq-buttons', [ButtonSettings::class, 'page']);
            add_submenu_page(self::PAGE, 'LibreRFQ', __('Numbering', 'librerfq'), self::ACCESS, 'librerfq', [Settings::class, 'page']);
            add_submenu_page(self::PAGE, 'LibreRFQ', __('Quote layout', 'librerfq'), 'manage_options', 'librerfq-pdf', [PdfSettings::class, 'page']);
        }, 90);
        add_action('admin_post_librerfq_review', [self::class, 'handle']);
        add_action('admin_post_librerfq_transfer', [Transfer::class, 'handle']);
        add_action('admin_enqueue_scripts', static function ($hook) {
            if (current_user_can(self::ACCESS)) {
                $menu = '#toplevel_page_librerfq-requests .wp-submenu';
                $label = wp_json_encode(__('Settings'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                wp_register_style('librerfq-menu', false);
                wp_enqueue_style('librerfq-menu');
                wp_add_inline_style(
                    'librerfq-menu',
                    "$menu > li:nth-child(3) { border-top:1px solid rgba(128,128,128,.5); margin-top:5px; padding-top:7px; }\n" .
                    "$menu > li:nth-child(3)::before { content:$label; display:block; padding:3px 12px; font-size:11px; font-weight:600; color:#c3c4c7; }\n" .
                    "body.admin-color-light $menu > li:nth-child(3)::before { color:#50575e; }\n" .
                    "$menu > li:nth-child(n+3) > a { padding-inline-start:23px; }"
                );
            }
            if ($hook === 'toplevel_page_' . self::PAGE) {
                wp_enqueue_style('librerfq-admin', plugins_url('admin.css', __FILE__), [], '1.0.0-rc.1');
                if (isset($_GET['manual']) || isset($_GET['request'])) {
                    wp_enqueue_style('woocommerce_admin_styles');
                    wp_enqueue_script('wc-enhanced-select');
                    wp_enqueue_script('librerfq-language-tabs', plugins_url('language-tabs.js', __FILE__), [], '1.0.0-rc.1', true);
                }
            }
        });
    }

    private static function url(array $args = []): string
    {
        return add_query_arg(['page' => self::PAGE] + $args, admin_url('admin.php'));
    }

    public static function settings(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('403', '', 403);
        }
        $auto = Automation::settings();
        if (isset($_POST['lrfq_auto_save'])) {
            check_admin_referer('librerfq_automation');
            $input = wp_unslash($_POST['auto'] ?? []);
            foreach (array_keys(I18n::languages()) as $lang) {
                foreach (['payment', 'delivery'] as $kind) {
                    $field = $kind . '_' . $lang;
                    $auto[$field] = sanitize_textarea_field($input[$field] ?? '');
                }
            }
            $auto['validity_days'] = max(1, min(365, absint($input['validity_days'] ?? 14)));
            $mode = $input['country_mode'] ?? 'include';
            $auto['country_mode'] = in_array($mode, ['all', 'include', 'exclude'], true) ? $mode : 'include';
            $countries = array_filter((array) ($input['countries'] ?? []), 'is_string');
            $auto['countries'] = implode(',', array_intersect(array_unique($countries), array_keys(WC()->countries->get_countries())));
            $auto['enabled'] = !empty($input['enabled']);
            if ($auto['enabled'] && (!Automation::eligibleCountries($auto) || !wc_tax_enabled() || !$auto['payment_de'] || !$auto['payment_en'] || !$auto['delivery_de'] || !$auto['delivery_en'])) {
                $auto['enabled'] = false;
                echo '<div class="notice notice-warning"><p>' . __('Defaults saved. Automation requires enabled WooCommerce taxes, eligible countries and complete terms in both languages.', 'librerfq') . '</p></div>';
            } else {
                echo '<div class="notice notice-success"><p>' . __('Quote settings saved.', 'librerfq') . '</p></div>';
            }
            update_option(Automation::OPTION, $auto, false);
        }
        if (isset($_POST['lrfq_email'])) {
            check_admin_referer('librerfq_email');
            $value = trim(wp_unslash((string) $_POST['lrfq_email']));
            if ($value !== '' && !is_email($value)) {
                wp_die(esc_html(__('Invalid address.', 'librerfq')));
            }
            update_option('librerfq_shop_email', $value, false);
            echo '<div class="notice notice-success"><p>' . __('Saved.', 'librerfq') . '</p></div>';
        }
        ?>
        <div class="wrap"><h1>LibreRFQ · <?= __('Quote delivery', 'librerfq') ?></h1>
        <form method="post">
        <?php wp_nonce_field('librerfq_email'); ?>
        <h2><label for="lrfq-email"><?= __('New request recipient', 'librerfq') ?></label></h2>
        <input id="lrfq-email" class="regular-text" type="email" name="lrfq_email" value="<?= esc_attr(get_option('librerfq_shop_email', '')) ?>" placeholder="<?= esc_attr(get_option('admin_email')) ?>">
        <p class="description"><?= __('Leave empty to use the WordPress admin address. Replies to confirmations also go here.', 'librerfq') ?></p>
        <?php submit_button(); ?>
        </form>
        <hr>
        <form method="post">
        <?php wp_nonce_field('librerfq_automation'); ?>
        <h2><?= __('Default quote terms', 'librerfq') ?></h2>
        <table class="form-table">
        <tr><th><label for="auto-days"><?= __('Validity (days)', 'librerfq') ?></label></th><td><input id="auto-days" type="number" min="1" max="365" name="auto[validity_days]" value="<?= esc_attr($auto['validity_days']) ?>"></td></tr>
        <?php foreach (I18n::languages() as $lang => $locale): foreach (['payment' => __('Payment terms', 'librerfq'), 'delivery' => __('Delivery time', 'librerfq')] as $kind => $label):
            $key = $kind . '_' . $lang;
            $sample = ['payment_de' => 'Rechnung, zahlbar innerhalb von 14 Tagen', 'payment_en' => 'Invoice, payable within 14 days', 'delivery_de' => '5 Werktage', 'delivery_en' => '5 working days'][$key] ?? '';
            ?>
        <tr><th><label for="auto-<?= esc_attr($key) ?>"><?= esc_html($label . ' ? ' . I18n::label($lang)) ?></label></th><td><textarea rows="2" id="auto-<?= esc_attr($key) ?>" class="large-text lrfq-placeholder" style="max-width:480px" name="auto[<?= esc_attr($key) ?>]" placeholder="<?= esc_attr($sample) ?>"><?= esc_textarea($auto[$key] ?? '') ?></textarea></td></tr>
        <?php endforeach; endforeach; ?>
        </table>
        <style>.lrfq-placeholder::placeholder {color:#999;opacity:1}.lrfq-placeholder:focus::placeholder {color:transparent}</style>
        <h2><?= __('Automatic quotations', 'librerfq') ?></h2>
        <p><label><input type="checkbox" name="auto[enabled]" value="1" <?php checked($auto['enabled']); ?>> <?= __('Automatically generate and email quotations when all items are available', 'librerfq') ?></label></p>
        <h3><?= __('Delivery countries for automatic quotes', 'librerfq') ?></h3>
        <?php foreach ([
            'all' => __('All countries enabled for shipping in WooCommerce', 'librerfq'),
            'include' => __('Selected countries only', 'librerfq'),
            'exclude' => __('All enabled countries except those selected', 'librerfq'),
        ] as $mode => $label): ?>
        <p><label><input type="radio" name="auto[country_mode]" value="<?= esc_attr($mode) ?>" <?php checked($auto['country_mode'], $mode); ?>> <?= esc_html($label) ?></label></p>
        <?php endforeach; ?>
        <div id="lrfq-country-picker" style="max-width:620px;border:1px solid #c3c4c7;background:#fff;padding:12px">
        <p style="margin-top:0"><strong id="lrfq-country-label"></strong></p>
        <p><input type="search" id="lrfq-country-search" class="regular-text" placeholder="<?= __('Search country …', 'librerfq') ?>">
        <button type="button" class="button" id="lrfq-country-select"><?= __('Select visible', 'librerfq') ?></button>
        <button type="button" class="button" id="lrfq-country-clear"><?= __('Clear selection', 'librerfq') ?></button></p>
        <div id="lrfq-country-list" style="max-height:230px;overflow:auto;display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:7px">
        <?php
            $selected = explode(',', $auto['countries']);
        $allowed = WC()->countries->get_shipping_countries();
        foreach (WC()->countries->get_countries() as $code => $name): ?>
        <label data-search="<?= esc_attr($name . ' ' . $code) ?>"><input type="checkbox" name="auto[countries][]" value="<?= esc_attr($code) ?>" <?php checked(in_array($code, $selected, true)); ?>> <?= esc_html($name) ?><?php if (!isset($allowed[$code])): ?> <small style="color:#777">(<?= __('shipping disabled', 'librerfq') ?>)</small><?php endif; ?></label>
        <?php endforeach; ?>
        </div><p id="lrfq-country-count" class="description"></p></div>
        <p class="description"><?= __('The selection always respects WooCommerce shipping countries. All other countries remain eligible for manual review.', 'librerfq') ?></p>
        <script>
        (function(){
            const modes=[...document.querySelectorAll('input[name="auto[country_mode]"]')];
            const picker=document.getElementById('lrfq-country-picker'), search=document.getElementById('lrfq-country-search');
            const labels=[...document.querySelectorAll('#lrfq-country-list label')], count=document.getElementById('lrfq-country-count');
            function update(){
                const mode=modes.find(x=>x.checked).value;
                picker.hidden=mode==='all';
                document.getElementById('lrfq-country-label').textContent=mode==='exclude'?<?= wp_json_encode(__('Exclude countries', 'librerfq')) ?>:<?= wp_json_encode(__('Include countries', 'librerfq')) ?>;
                count.textContent=labels.filter(x=>x.querySelector('input').checked).length+' '+<?= wp_json_encode(__('countries selected', 'librerfq')) ?>;
            }
            modes.forEach(x=>x.addEventListener('change',update));
            labels.forEach(x=>x.querySelector('input').addEventListener('change',update));
            search.addEventListener('input',()=>labels.forEach(x=>x.hidden=!x.dataset.search.toLowerCase().includes(search.value.toLowerCase())));
            document.getElementById('lrfq-country-select').onclick=()=>{labels.filter(x=>!x.hidden).forEach(x=>x.querySelector('input').checked=true);update();};
            document.getElementById('lrfq-country-clear').onclick=()=>{labels.forEach(x=>x.querySelector('input').checked=false);update();};
            update();
        })();
        </script>
        <p class="description"><?= __('Automation uses the cheapest supported WooCommerce shipping method and the configured tax rules. Requests with messages, short stock or unresolved calculations stay open. Quotes do not reserve stock.', 'librerfq') ?></p>
        <?php submit_button(__('Save quote settings', 'librerfq'), 'primary', 'lrfq_auto_save'); ?>
        </form>
        <?php Reminders::settingsForm(); ?>
        </div>
        <?php
    }

    public static function handle(): void
    {
        if (!current_user_can(self::ACCESS) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('403', '', 403);
        }
        $id = absint($_POST['request_id'] ?? 0);
        check_admin_referer('librerfq_review_' . $id);
        $row = Requests::find($id);
        if (!$row) {
            wp_die('404', '', 404);
        }
        $choice = sanitize_key($_POST['operation'] ?? '');
        if ($choice === 'contact') {
            $revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT);
            try {
                if ($revision === false || $revision === null || !Requests::correctContact($id, $revision, wp_unslash($_POST))) {
                    throw new \RuntimeException();
                }
            } catch (\InvalidArgumentException | \RuntimeException $error) {
                wp_die(esc_html(__('Check contact details or reload the request.', 'librerfq')), '', ['response' => 409, 'back_link' => true]);
            }
            $notice = 'saved';
        } elseif ($choice === 'save') {
            $notes = wp_unslash($_POST['notes'] ?? null);
            $status = sanitize_key($_POST['status'] ?? '');
            $revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT);
            if (!isset(self::statuses()[$status]) || !is_string($notes) || strlen($notes) > 60000 || $revision === false) {
                wp_die('400', '', 400);
            }
            $ok = Requests::updateReview($id, $revision, $status, $notes);
            if (!$ok) {
                wp_die(esc_html(__('The request has changed. Copy your notes and reload the request.', 'librerfq')) .
                    '<pre>' . esc_html($notes) . '</pre>', '', ['response' => 409, 'back_link' => true]);
            }
            $notice = 'saved';
        } elseif (in_array($choice, ['shop', 'customer'], true) && isset($_POST['confirm'])) {
            $sent = Mail::notify($row, $choice);
            $notice = !empty($sent[$choice]) ? 'sent' : 'failed';
        } else {
            wp_die('400', '', 400);
        }
        wp_safe_redirect(self::url(['request' => $id, 'result' => $notice]), 303);
        exit;
    }

    private static function options(string $current): void
    {
        foreach (self::statuses() as $key => $name) {
            echo '<option value="' . $key . '" ' . selected($current, $key, false) . '>' . esc_html($name) . '</option>';
        }
    }

    private static function date(string $utc): string
    {
        return get_date_from_gmt($utc, get_option('date_format') . ' H:i');
    }

    public static function page(): void
    {
        if (!current_user_can(self::ACCESS)) {
            wp_die('403', '', 403);
        }
        $id = absint($_GET['request'] ?? 0);
        $query = is_string($_GET['s'] ?? null) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $status = sanitize_key($_GET['status'] ?? '');
        if (!isset(self::statuses()[$status])) {
            $status = '';
        }
        $filters = ['s' => rawurlencode($query), 'status' => $status, 'paged' => max(1, absint($_GET['paged'] ?? 1))];
        echo '<div class="wrap lrfq-admin">';
        if (isset($_GET['manual'])) {
            ManualRequest::page();
        } elseif ($id) {
            $row = Requests::find($id);
            if (!$row) {
                wp_die('404', '', 404);
            }

            require __DIR__ . '/detail.php';
        } else {
            $list = Requests::search($query, $status, $filters['paged']);
            require __DIR__ . '/list.php';
        }
        echo '</div>';
    }

    private static function address(array $address): string
    {
        return nl2br(esc_html(implode("\n", array_filter([
            $address['company'], trim($address['first_name'] . ' ' . $address['last_name']),
            $address['address_1'], $address['address_2'], trim($address['postcode'] . ' ' . $address['city']),
            $address['state'], $address['country'],
        ], 'strlen'))));
    }
}

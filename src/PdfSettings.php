<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class PdfSettings
{
    public const OPTION = 'librerfq_pdf_layout';

    public static function get(): array
    {
        return array_replace([
            'name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            'address' => implode("\n", array_filter([get_option('woocommerce_store_address', ''), get_option('woocommerce_store_address_2', ''),
                trim(get_option('woocommerce_store_postcode', '') . ' ' . get_option('woocommerce_store_city', '')), get_option('woocommerce_default_country', '')])),
            'email' => '', 'phone' => '', 'website' => '', 'tax_id' => '', 'logo' => 0, 'color' => '#192834',
            'logo_width' => 50, 'logo_height' => 35, 'logo_position' => 'right', 'paper' => 'A4',
            'title_de' => 'Angebot', 'title_en' => 'Quotation',
            'header_de' => '', 'header_en' => '', 'footer_de' => '', 'footer_en' => '',
            'header_repeat' => true, 'footer_rule' => true, 'page_numbers' => true, 'footer_font' => 9, 'footer_align' => 'L',
            'margin' => 18, 'body_font' => 10, 'table_font' => 9,
        ], (array) get_option(self::OPTION, []));
    }

    public static function logoPath(int $id): ?string
    {
        if (!$id || !in_array(get_post_mime_type($id), ['image/jpeg', 'image/png'], true)) {
            return null;
        }
        $file = get_attached_file($id);
        $base = realpath(wp_get_upload_dir()['basedir']);
        $path = $file ? realpath($file) : false;
        if (!$base || !$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_readable($path) || filesize($path) > 5000000) {
            return null;
        }
        $size = @getimagesize($path);
        return $size && in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) ? $path : null;
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('403', '', 403);
        }
        $cfg = self::get();
        if (isset($_POST['lrfq_pdf_save'])) {
            check_admin_referer('librerfq_pdf_layout');
            $input = wp_unslash($_POST['layout'] ?? []);
            foreach (['name', 'email', 'phone', 'website', 'tax_id'] as $field) {
                $cfg[$field] = sanitize_text_field($input[$field] ?? '');
            }
            $cfg['address'] = sanitize_textarea_field($input['address'] ?? '');
            foreach (I18n::languages() as $lang => $locale) {
                $cfg['title_' . $lang] = sanitize_text_field($input['title_' . $lang] ?? '');
                foreach (['header', 'footer'] as $part) {
                    $field = $part . '_' . $lang;
                    $cfg[$field] = implode("\n", array_slice(explode("\n", mb_substr(sanitize_textarea_field($input[$field] ?? ''), 0, 600)), 0, 8));
                }
            }
            $cfg['margin'] = max(12, min(25, absint($input['margin'] ?? 18)));
            $cfg['body_font'] = max(9, min(12, absint($input['body_font'] ?? 10)));
            $cfg['table_font'] = max(8, min(10, absint($input['table_font'] ?? 9)));
            foreach (['header_repeat', 'footer_rule', 'page_numbers'] as $field) {
                $cfg[$field] = !empty($input[$field]);
            }
            $cfg['footer_font'] = max(8, min(12, absint($input['footer_font'] ?? 9)));
            $cfg['footer_align'] = in_array($input['footer_align'] ?? '', ['L', 'C', 'R'], true) ? $input['footer_align'] : 'L';
            $cfg['color'] = sanitize_hex_color($input['color'] ?? '') ?: '#192834';
            $cfg['logo'] = absint($input['logo'] ?? 0);
            $cfg['paper'] = in_array($input['paper'] ?? '', ['A4', 'Letter', 'Legal'], true) ? $input['paper'] : 'A4';
            $cfg['logo_width'] = max(10, min(85, absint($input['logo_width'] ?? 50)));
            $cfg['logo_height'] = max(10, min(60, absint($input['logo_height'] ?? 35)));
            $position = $input['logo_position'] ?? 'right';
            $cfg['logo_position'] = in_array($position, ['left', 'right'], true) ? $position : 'right';
            if ($cfg['logo'] && !self::logoPath($cfg['logo'])) {
                echo '<div class="notice notice-error"><p>' . __('Choose a local PNG or JPEG logo up to 5 MB.', 'librerfq') . '</p></div>';
            } else {
                update_option(self::OPTION, $cfg, false);
                echo '<div class="notice notice-success"><p>' . __('Saved.', 'librerfq') . '</p></div>';
            }
        }
        wp_enqueue_media();
        ?>
        <div class="wrap"><h1>LibreRFQ · <?= __('Quote layout', 'librerfq') ?></h1>
        <p><?php foreach (array_keys(I18n::languages()) as $lang): ?>
        <a class="button" target="_blank" rel="noopener" href="<?= esc_url(wp_nonce_url(add_query_arg(['action' => 'librerfq_layout_preview', 'lang' => $lang], admin_url('admin-post.php')), 'librerfq_layout_preview')) ?>"><?= esc_html(strtoupper($lang) . ' · ' . __('View sample PDF', 'librerfq')) ?></a>
        <?php endforeach; ?></p>
        <p class="description"><?= __('Two-page sample using saved settings. Save changes first.', 'librerfq') ?></p>
        <form method="post">
        <?php wp_nonce_field('librerfq_pdf_layout'); ?>
        <h2><?= __('Header · Seller and design', 'librerfq') ?></h2>
        <table class="form-table">
        <tr><th><label for="lp-paper"><?= __('Paper size', 'librerfq') ?></label></th><td><select id="lp-paper" name="layout[paper]">
        <?php foreach (['A4' => 'A4 (210 × 297 mm)', 'Letter' => 'US Letter (8½ × 11 in)', 'Legal' => 'US Legal (8½ × 14 in)'] as $value => $label): ?><option value="<?= $value ?>" <?php selected($cfg['paper'], $value); ?>><?= esc_html($label) ?></option><?php endforeach; ?>
        </select></td></tr>
        <tr><th><?= __('Margins and font sizes', 'librerfq') ?></th><td>
        <label><?= __('Page margin', 'librerfq') ?> <input type="number" min="12" max="25" name="layout[margin]" value="<?= esc_attr($cfg['margin']) ?>" style="width:65px"> mm</label>
        <label><?= __('Body text', 'librerfq') ?> <input type="number" min="9" max="12" name="layout[body_font]" value="<?= esc_attr($cfg['body_font']) ?>" style="width:65px"> pt</label>
        <label><?= __('Table text', 'librerfq') ?> <input type="number" min="8" max="10" name="layout[table_font]" value="<?= esc_attr($cfg['table_font']) ?>" style="width:65px"> pt</label></td></tr>
        <?php foreach (['name' => __('Company name', 'librerfq'), 'address' => __('Company address', 'librerfq'), 'email' => 'E-Mail', 'phone' => __('Phone', 'librerfq'), 'website' => 'Website', 'tax_id' => __('Tax / VAT ID', 'librerfq')] as $key => $label): ?>
        <tr><th><label for="lp-<?= $key ?>"><?= esc_html($label) ?></label></th><td>
        <?php if ($key === 'address'): ?><textarea id="lp-<?= $key ?>" class="regular-text" rows="4" name="layout[<?= $key ?>]"><?= esc_textarea($cfg[$key]) ?></textarea>
        <?php else: ?><input id="lp-<?= $key ?>" class="regular-text" name="layout[<?= $key ?>]" value="<?= esc_attr($cfg[$key]) ?>"><?php endif; ?>
        </td></tr><?php endforeach; ?>
        <tr><th>Logo</th><td><input type="hidden" name="layout[logo]" id="lp-logo" value="<?= (int) $cfg['logo'] ?>">
        <img id="lp-image" src="<?= esc_url(wp_get_attachment_image_url($cfg['logo'], 'thumbnail') ?: '') ?>" style="max-width:160px;max-height:80px;<?= $cfg['logo'] ? '' : 'display:none' ?>">
        <button type="button" class="button" id="lp-select"><?= __('Choose logo', 'librerfq') ?></button>
        <button type="button" class="button" id="lp-remove"><?= __('Remove', 'librerfq') ?></button></td></tr>
        <tr><th><?= __('Logo dimensions', 'librerfq') ?></th><td>
        <label><?= __('Max. width', 'librerfq') ?> <input type="number" min="10" max="85" name="layout[logo_width]" value="<?= esc_attr($cfg['logo_width']) ?>" style="width:75px"> mm</label>
        &nbsp; <label><?= __('Max. height', 'librerfq') ?> <input type="number" min="10" max="60" name="layout[logo_height]" value="<?= esc_attr($cfg['logo_height']) ?>" style="width:75px"> mm</label>
        <p class="description"><?= __('Aspect ratio is preserved. The tighter limit determines the actual size.', 'librerfq') ?></p></td></tr>
        <tr><th><label for="lp-position"><?= __('Logo position', 'librerfq') ?></label></th><td>
        <select id="lp-position" name="layout[logo_position]">
        <option value="right" <?php selected($cfg['logo_position'], 'right'); ?>><?= __('Right', 'librerfq') ?></option>
        <option value="left" <?php selected($cfg['logo_position'], 'left'); ?>><?= __('Left', 'librerfq') ?></option>
        </select></td></tr>
        <tr><th><label for="lp-color"><?= __('Accent color', 'librerfq') ?></label></th><td><input type="color" name="layout[color]" id="lp-color" value="<?= esc_attr($cfg['color']) ?>"></td></tr>
        <tr><th><?= __('Repeat header', 'librerfq') ?></th><td><label><input type="checkbox" name="layout[header_repeat]" value="1" <?php checked($cfg['header_repeat']); ?>> <?= __('Header text on every page', 'librerfq') ?></label><p class="description"><?= __('Company name, address and logo appear on page 1.', 'librerfq') ?></p></td></tr>
        </table>
        <h2><?= __('Page footer', 'librerfq') ?></h2>
        <table class="form-table">
        <tr><th><?= __('Appearance', 'librerfq') ?></th><td>
        <label><input type="checkbox" name="layout[footer_rule]" value="1" <?php checked($cfg['footer_rule']); ?>> <?= __('Horizontal rule', 'librerfq') ?></label> &nbsp;
        <label><input type="checkbox" name="layout[page_numbers]" value="1" <?php checked($cfg['page_numbers']); ?>> <?= __('Page numbers', 'librerfq') ?></label></td></tr>
        <tr><th><?= __('Font and alignment', 'librerfq') ?></th><td>
        <input aria-label="<?= __('Font size', 'librerfq') ?>" type="number" min="8" max="12" name="layout[footer_font]" value="<?= esc_attr($cfg['footer_font']) ?>" style="width:65px"> pt
        <select name="layout[footer_align]" aria-label="<?= __('Alignment', 'librerfq') ?>">
        <?php foreach (['L' => __('Left', 'librerfq'), 'C' => __('Center', 'librerfq'), 'R' => __('Right', 'librerfq')] as $value => $label): ?><option value="<?= $value ?>" <?php selected($cfg['footer_align'], $value); ?>><?= $label ?></option><?php endforeach; ?>
        </select></td></tr>
        </table>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:20px;max-width:1000px">
        <?php foreach (I18n::languages() as $lang => $locale): $label = I18n::label($lang); ?>
        <div><h2><?= esc_html($label) ?></h2>
        <p><label><?= __('Document title', 'librerfq') ?><br><input class="widefat" name="layout[title_<?= $lang ?>]" value="<?= esc_attr($cfg['title_' . $lang] ?? I18n::withLocale($lang, static fn () => __('Quotation', 'librerfq'))) ?>"></label></p>
        <p><label><?= __('Header text (above company details)', 'librerfq') ?><br><textarea class="widefat" rows="3" maxlength="600" name="layout[header_<?= $lang ?>]"><?= esc_textarea($cfg['header_' . $lang] ?? '') ?></textarea></label></p>
        <p><label><?= __('Footer text (e.g. bank details)', 'librerfq') ?><br><textarea class="widefat" rows="4" maxlength="600" name="layout[footer_<?= $lang ?>]"><?= esc_textarea($cfg['footer_' . $lang] ?? '') ?></textarea></label></p></div>
        <?php endforeach; ?></div>
        <?php submit_button(__('Save layout', 'librerfq'), 'primary', 'lrfq_pdf_save'); ?>
        </form></div>
        <script>
        document.getElementById('lp-select').onclick=function(){
            const picker=wp.media({library:{type:'image'},multiple:false});
            picker.on('select',function(){const item=picker.state().get('selection').first().toJSON();document.getElementById('lp-logo').value=item.id;const img=document.getElementById('lp-image');img.src=item.url;img.style.display='';});
            picker.open();
        };
        document.getElementById('lp-remove').onclick=function(){document.getElementById('lp-logo').value='0';document.getElementById('lp-image').style.display='none';};
        </script>
        <?php
    }
}

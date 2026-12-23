<?php

namespace LibreRFQ;

defined('ABSPATH') || exit;
?>
<section style="background:white;padding:20px;margin:16px 0;border:1px solid #dcdcde">
    <h2><?= __('Quote', 'librerfq') ?></h2>
    <?php
    $original = Requests::find($id)['snapshot'];
    $stock = Availability::check($quote ? $quote['snapshot']['items'] : $original['items']);
    ?>
    <details style="margin:12px 0" <?= $stock['all_available'] ? '' : 'open' ?>>
        <summary style="cursor:pointer;font-weight:600"><?= $stock['all_available'] ? __('All items currently available', 'librerfq') : __('Review stock · shortage or unknown availability', 'librerfq') ?></summary>
        <table class="widefat striped" style="margin-top:8px">
            <thead>
                <tr>
                    <th><?= __('Item', 'librerfq') ?></th>
                    <th><?= __('Requested', 'librerfq') ?></th>
                    <th><?= __('Available', 'librerfq') ?></th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach($stock['lines'] as $item): ?>
                <tr>
                    <td><?= esc_html($item['name']) ?></td>
                    <td><?= esc_html($item['quantity']) ?></td>
                    <td><?= esc_html($item['available'] ?? '–') ?></td>
                    <td><?= esc_html([
                        'available' => __('Available', 'librerfq'), 'short' => __('Shortage', 'librerfq'), 'unknown' => __('Review manually', 'librerfq'),
                        ][$item['status']]) ?><?php if (($item['combined'] ?? $item['quantity']) > $item['quantity']): ?> · <?= esc_html(__('Combined demand', 'librerfq') . ': ' . $item['combined']) ?><?php endif; ?></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table>
        <p class="description"><?= __('Current stock minus order holds. Quotes do not reserve stock yet.', 'librerfq') ?></p>
    </details>
    <?php if (!$latest): ?>
    <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
        <?php self::fields($id, null); ?>
        <button class="button button-primary" name="operation" value="draft"><?= __('Create quote', 'librerfq') ?></button>
    </form>
    <?php endif; ?>
    <?php if ($quote):
        $data = $quote['snapshot'];
        $draft = $quote['status'] === 'draft';
        $missing = Quotes::missingFields($quote);
        global $wpdb;
        $versions = $wpdb->get_results($wpdb->prepare("SELECT id,reference FROM {$wpdb->prefix}librerfq_quotes WHERE request_id=%d ORDER BY sequence_no", $id));
        ?>
    <div class="lrfq-revisions"><?php foreach ($versions as $v): ?>
        <a class="button" <?= (int) $v->id === (int) $quote['id'] ? 'aria-current="true"' : '' ?> href="<?= esc_url(add_query_arg('quote', $v->id, self::url($id))) ?>"><?= esc_html($v->reference) ?></a>
        <?php endforeach; ?>
        <?php if ($latest['status'] === 'final'): ?>
        <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
            <?php self::fields($id, $latest); ?>
            <button class="button button-primary" name="operation" value="draft"><?= __('Create revision', 'librerfq') ?></button>
        </form>
        <?php endif; ?>
    </div>
    <h3><?= esc_html($quote['reference']) ?> · <?= $draft ? __('Draft', 'librerfq') : __('Finalized revision', 'librerfq') ?><?php if (!empty($quote['decision'])): ?> · <?= esc_html(QuoteDecision::label($quote['decision'])) ?><?php endif; ?></h3>
    <p>
        <?php foreach (QuoteArchive::languages($quote) as $lang): foreach (['view' => __('View PDF', 'librerfq'), 'download' => __('Download PDF', 'librerfq')] as $mode => $label): ?>
        <a class="button" target="_blank" rel="noopener" href="<?= esc_url(wp_nonce_url(add_query_arg(['action' => 'librerfq_pdf', 'quote_id' => $quote['id'], 'mode' => $mode, 'lang' => $lang], admin_url('admin-post.php')), 'librerfq_pdf_' . $quote['id'])) ?>"><?= esc_html(strtoupper($lang) . ' · ' . $label) ?></a>
        <?php endforeach; endforeach; ?>
    </p>
    <form id="lrfq-draft-form" method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
        <?php self::fields($id, $quote); ?>
        <fieldset <?= $draft ? '' : 'disabled' ?>>
            <div class="lrfq-scroll">
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th><?= __('Item', 'librerfq') ?></th>
                            <th><?= __('Quantity', 'librerfq') ?></th>
                            <th><?= __('Net unit price', 'librerfq') ?> (<?= esc_html($data['currency']) ?>)</th>
                            <th><?= __('Discount %', 'librerfq') ?></th>
                            <th><?= __('VAT %', 'librerfq') ?></th>
                            <th><?= __('Net', 'librerfq') ?></th>
                            <th><?= __('VAT', 'librerfq') ?></th>
                            <th><?= __('Gross', 'librerfq') ?></th><?php if ($draft): ?><th><?= __('Remove', 'librerfq') ?></th><?php endif; ?></tr>
                    </thead>
                    <tbody><?php foreach ($data['items'] as $i => $item): ?>
                        <tr id="q-item-<?= $i ?>" tabindex="-1">
                            <td>
                                <?php if (!empty($item['custom'])): ?>
                                <label><?= __('Custom line', 'librerfq') ?><input class="widefat" id="q-item-<?= $i ?>-name" name="items[<?= $i ?>][name]" value="<?= esc_attr($item['name']) ?>"></label>
                                <label><?= __('Stock keeping unit (SKU)', 'librerfq') ?><br><input class="widefat" name="items[<?= $i ?>][sku]" value="<?= esc_attr($item['sku']) ?>"></label>
                                <label><?= __('Tax class', 'librerfq') ?> <select name="items[<?= $i ?>][tax_class]">
                                        <?php foreach (array_merge(['' => __('Standard', 'librerfq')], array_combine(\WC_Tax::get_tax_class_slugs(), \WC_Tax::get_tax_classes()) ?: []) as $class => $label): ?><option value="<?= esc_attr($class) ?>" <?= selected($item['tax_class'] ?? '', $class, false) ?>><?= esc_html($label) ?></option><?php endforeach; ?>
                                </select></label>
                                <?php else: ?><?= esc_html($item['name'] . ' · ' . $item['sku']) ?><?php endif; ?>
                            </td>
                            <?php foreach (['quantity' => __('Quantity', 'librerfq'), 'unit_price' => __('Net unit price', 'librerfq'), 'discount_percent' => __('Discount %', 'librerfq'), 'tax_percent' => __('VAT %', 'librerfq')] as $key => $label): ?>
                            <td><input id="q-item-<?= $i ?>-<?= esc_attr($key) ?>" aria-label="<?= esc_attr($label) ?>" type="number" step="<?= $key === 'quantity' ? '1' : 'any' ?>" min="<?= $key === 'quantity' ? '1' : '0' ?>" <?= in_array($key, ['discount_percent', 'tax_percent'], true) ? 'max="100"' : '' ?> required name="items[<?= $i ?>][<?= $key ?>]" value="<?= esc_attr($item[$key] ?? '19') ?>" style="width:100%;max-width:95px">
                            </td>
                            <?php endforeach;
                                foreach (QuotePdf::lineAmounts($item, $data['terms']) as $amount): ?>
                            <td><?= wp_kses_post(wc_price($amount, ['currency' => $data['currency']])) ?></td>
                            <?php endforeach;
                                if ($draft): ?><td><input aria-label="<?= esc_attr(__('Remove', 'librerfq')) ?>" type="checkbox" name="items[<?= $i ?>][remove]" value="1">
                    </td><?php endif; ?></tr><?php endforeach; ?></tbody>
                </table>
            </div>
            <?php if ($draft): ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,340px),1fr));gap:16px;margin:12px 0">
                <div class="lrfq-card" style="margin:0">
                    <h3><?= __('Add catalogue product', 'librerfq') ?></h3>
                    <select name="add_product" class="wc-product-search" data-action="woocommerce_json_search_products_and_variations" data-placeholder="<?= esc_attr(__('Search products …', 'librerfq')) ?>" style="width:100%"></select>
                    <p><label><?= __('Quantity', 'librerfq') ?> <input type="number" name="add_quantity" value="1" min="1" max="999999" step="1" style="width:85px"></label>
                    </p>
                    <button class="button" name="operation" value="add_product" formnovalidate><?= __('Add product', 'librerfq') ?></button>
                    <p class="description"><?= __('Check the tax rate before finalizing.', 'librerfq') ?></p>
                </div>
                <div class="lrfq-card" style="margin:0">
                    <h3><?= __('Add custom line', 'librerfq') ?></h3>
                    <p><label><?= __('Description', 'librerfq') ?><input id="q-custom-name" class="widefat" name="custom_name"></label>
                    </p>
                    <p><label><?= __('Stock keeping unit (SKU)', 'librerfq') ?><br><input class="widefat" name="custom_sku"></label>
                    </p>
                    <div style="display:flex;flex-wrap:wrap;gap:12px">
                        <label><?= __('Quantity', 'librerfq') ?><br><input type="number" name="custom_quantity" value="1" min="1" max="999999" step="1" style="width:85px"></label>
                        <label><?= __('Net unit price', 'librerfq') ?><br><input type="number" name="custom_price" min="0" step="any" style="width:105px"></label>
                        <label><?= __('VAT %', 'librerfq') ?><br><input type="number" name="custom_tax" min="0" max="100" step="any" style="width:75px"></label>
                    </div>
                    <p><label><?= __('Tax class', 'librerfq') ?><br><select name="custom_tax_class"><?php foreach (array_merge(['' => __('Standard', 'librerfq')], array_combine(\WC_Tax::get_tax_class_slugs(), \WC_Tax::get_tax_classes()) ?: []) as $class => $label): ?><option value="<?= esc_attr($class) ?>"><?= esc_html($label) ?></option><?php endforeach; ?></select></label>
                    </p>
                    <button class="button" name="operation" value="add_custom" formnovalidate><?= __('Add custom line', 'librerfq') ?></button>
                </div>
            </div>
            <?php endif; ?>
            <?php
            $originalLanguage = I18n::key($data['locale']);
            $languages = [$originalLanguage => I18n::locale($originalLanguage)] + I18n::languages();
            $termLabels = [
                'payment' => __('Payment terms', 'librerfq'),
                'delivery' => _x('Delivery', "quote-editor", 'librerfq'),
                'special_terms' => __('Additional terms (optional)', 'librerfq'),
            ];
            ?>
            <div class="lrfq-quote-conditions">
                <div class="lrfq-conditions-card">
                    <h3><?= __('Pricing and shipping', 'librerfq') ?></h3>
                    <div class="lrfq-conditions-fields">
                        <?php foreach ([
                            'discount_percent' => __('Overall discount %', 'librerfq'),
                            'early_payment_percent' => __('Early payment discount %', 'librerfq'),
                            'early_payment_days' => __('Early payment days', 'librerfq'),
                            'shipping_cost' => __('Shipping cost', 'librerfq'),
                            'shipping_tax_percent' => __('Shipping VAT %', 'librerfq'),
                        ] as $key => $label): ?>
                        <label for="q-<?= $key ?>"><?= esc_html($label) ?><?= $draft && $key === 'shipping_cost' ? ' *' : '' ?><?php if ($draft && in_array($key, $missing, true)): ?> <span class="lrfq-invalid"><?= __('(missing / invalid)', 'librerfq') ?></span><?php endif; ?></label>
                        <input id="q-<?= $key ?>" name="terms[<?= $key ?>]" type="text" value="<?= esc_attr($data['terms'][$key] ?? ($key === 'shipping_tax_percent' ? '19' : '')) ?>">
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="lrfq-conditions-card" data-lrfq-language-tabs>
                    <h3><?= __('Quote terms', 'librerfq') ?></h3>
                    <div class="lrfq-conditions-fields">
                        <label for="q-valid_until"><?= __('Valid until', 'librerfq') ?><?= $draft ? ' *' : '' ?><?php if ($draft && in_array('valid_until', $missing, true)): ?> <span class="lrfq-invalid"><?= __('(missing / invalid)', 'librerfq') ?></span><?php endif; ?></label>
                        <input id="q-valid_until" name="terms[valid_until]" type="date" value="<?= esc_attr($data['terms']['valid_until'] ?? '') ?>">
                    </div>
                    <div class="lrfq-language-tabs" role="tablist" aria-label="<?= esc_attr__('Quote terms', 'librerfq') ?>">
                        <?php foreach ($languages as $lang => $locale): ?>
                        <a role="tab" id="lrfq-tab-<?= esc_attr($lang) ?>" href="#lrfq-language-<?= esc_attr($lang) ?>" aria-controls="lrfq-language-<?= esc_attr($lang) ?>"<?= $lang === $originalLanguage ? ' aria-selected="true"' : '' ?>><?= esc_html(I18n::label($lang)) ?><?= $lang === $originalLanguage ? ' &middot; ' . esc_html(__('Original language', 'librerfq')) : '' ?></a>
                        <?php endforeach; ?>
                    </div>
                    <?php foreach ($languages as $lang => $locale): $isOriginal = $lang === $originalLanguage; ?>
                    <div class="lrfq-language-panel" id="lrfq-language-<?= esc_attr($lang) ?>" role="tabpanel" aria-labelledby="lrfq-tab-<?= esc_attr($lang) ?>">
                        <div class="lrfq-conditions-fields">
                            <?php foreach ($termLabels as $key => $label):
                                $fieldId = 'q-' . $lang . '-' . $key;
                                $name = $isOriginal ? 'terms[' . $key . ']' : 'translations[' . $lang . '][' . $key . ']';
                                $value = $isOriginal ? ($data['terms'][$key] ?? '') : ($data['terms']['translations'][$lang][$key] ?? '');
                                ?>
                            <label for="<?= esc_attr($fieldId) ?>"><?= esc_html($label) ?><?= $draft && $isOriginal && $key !== 'special_terms' ? ' *' : '' ?><?php if ($draft && $isOriginal && in_array($key, $missing, true)): ?> <span class="lrfq-invalid"><?= __('(missing / invalid)', 'librerfq') ?></span><?php endif; ?></label>
                            <textarea rows="<?= $key === 'special_terms' ? 3 : 2 ?>" id="<?= esc_attr($fieldId) ?>" name="<?= esc_attr($name) ?>"><?= esc_textarea($value) ?></textarea>
                            <?php endforeach; ?>
                        </div>
                        <?php if (!$isOriginal): ?>
                        <details class="lrfq-translated-items">
                            <summary><?= __('Items', 'librerfq') ?></summary>
                            <?php foreach ($data['items'] as $i => $item): ?>
                            <p><label><?= esc_html($item['name']) ?><br><input class="widefat" name="translated_names[<?= $i ?>][<?= esc_attr($lang) ?>]" value="<?= esc_attr($item['name_translations'][$lang] ?? '') ?>" placeholder="<?= esc_attr($item['name']) ?>"></label>
                            </p>
                            <?php endforeach; ?>
                        </details>
                        <p class="description"><?= __('Enter translations of negotiated terms and product names. Untranslated terms are marked as original language in the PDF.', 'librerfq') ?></p>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if (!empty($data['terms']['shipping_method'])): ?>
            <p class="description"><?= __('Calculated shipping method', 'librerfq') ?>: <?= esc_html($data['terms']['shipping_method']) ?></p>
            <?php endif; ?>
            <p><label><?= __('Internal change reason', 'librerfq') ?><br><textarea name="reason" class="widefat" rows="2"><?= esc_textarea($quote['reason']) ?></textarea></label>
            </p>
            <?php if ($draft): ?><button class="button lrfq-save-draft" name="operation" value="save" formnovalidate><?= __('Save draft', 'librerfq') ?></button><?php endif; ?>
        </fieldset>
    </form>
    <?php
        $totals = QuotePdf::totals($data);
    ?>
    <p><strong><?= __('Saved totals after discounts', 'librerfq') ?>:</strong>
        <?php foreach (['net' => __('Net', 'librerfq'), 'tax' => __('VAT', 'librerfq'), 'gross' => __('Gross', 'librerfq')] as $key => $label): ?>
        <?= esc_html($label) ?> <?= wp_kses_post(wc_price($totals[$key], ['currency' => $data['currency']])) ?> &nbsp;
        <?php endforeach;
        if ($data['terms']['shipping_cost'] === null) {
            echo esc_html(__('(Shipping pending)', 'librerfq'));
        } ?></p>
    <?php if ($draft): ?>
    <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="margin:12px 0">
        <?php self::fields($id, $quote); ?>
        <button class="button" name="operation" value="calculate"><?= __('Apply shop prices and rates', 'librerfq') ?></button>
        <span class="description"><?= __('Recalculates the saved draft using current WooCommerce prices, tax and shipping.', 'librerfq') ?></span>
    </form>
    <form id="lrfq-finalize-form" method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
        <?php self::fields($id, $quote); ?>
        <p class="description"><?= __('After finalizing, this revision is immutable. Further changes use a new revision with its own quote number. Send it through customer communication.', 'librerfq') ?></p>
        <?php if ($missing):
            $labels = ['shipping_cost' => __('Shipping cost', 'librerfq'), 'valid_until' => __('Valid until (today or later)', 'librerfq'),
                'payment' => __('Payment terms', 'librerfq'), 'delivery' => __('Delivery time', 'librerfq'),
                'email' => __('Valid contact email', 'librerfq'), 'items' => __('Item quantity and price', 'librerfq') . ' / ' . __('VAT %', 'librerfq'),
                'shipping_tax_percent' => __('Shipping VAT %', 'librerfq'), 'discount_percent' => __('Discount %', 'librerfq'),
                'early_payment_percent' => __('Early payment discount %', 'librerfq'), 'early_payment_days' => __('Early payment days', 'librerfq')];
            $itemLabels = ['name' => __('Description', 'librerfq'), 'quantity' => __('Quantity', 'librerfq'), 'unit_price' => __('Net unit price', 'librerfq'), 'discount_percent' => __('Discount %', 'librerfq'), 'tax_percent' => __('VAT %', 'librerfq')];
            $missingLinks = [];
            foreach ($missing as $key) {
                if ($key === 'items' && $data['items']) {
                    foreach ($data['items'] as $i => $item) {
                        foreach (Quotes::missingItemFields($item) as $field) {
                            $target = 'q-item-' . $i . ($field === 'name' && empty($item['custom']) ? '' : '-' . $field);
                            $missingLinks[$target] = ($i + 1) . '. ' . ($item['name'] ?: __('Item', 'librerfq')) . ' — ' . $itemLabels[$field];
                        }
                    }
                    continue;
                }
                $target = match($key) {
                    'email' => 'lrfq-contact-contact-email',
                    'items' => 'q-custom-name',
                    'payment','delivery' => 'q-' . $originalLanguage . '-' . $key,
                    default => 'q-' . $key,
                };
                $missingLinks[$target] = $labels[$key];
            }
            ?>
        <div class="notice notice-warning inline">
            <p><strong><?= __('Finalizing disabled. Complete these fields and save the draft', 'librerfq') ?></strong>
            </p>
            <ul style="list-style:disc;padding-left:22px">
                <?php foreach($missingLinks as $target => $label): ?><li><a class="lrfq-missing-link" href="#<?= esc_attr($target) ?>"><?= esc_html($label) ?></a>
                </li><?php endforeach; ?>
            </ul>
        </div><?php endif; ?>
        <p class="description" data-lrfq-unsaved hidden><?= __('Save your changes before finalizing.', 'librerfq') ?></p>
        <p><label><input type="checkbox" name="confirm" required <?= $missing ? 'disabled' : '' ?>> <?= __('Finalize saved draft', 'librerfq') ?></label>
        </p>
        <button class="button button-primary" name="operation" value="freeze" <?= $missing ? 'disabled' : '' ?>><?= __('Finalize quote', 'librerfq') ?></button>
    </form>
    <?php endif; endif; ?>
    <details style="margin-top:16px">
        <summary style="cursor:pointer;font-weight:600"><?= __('Requested items (original)', 'librerfq') ?></summary>
        <div class="lrfq-scroll">
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?= __('Item', 'librerfq') ?></th>
                        <th>SKU</th>
                        <th><?= __('Cart', 'librerfq') ?></th>
                        <th><?= __('Requested', 'librerfq') ?></th>
                        <th><?= __('Unit price', 'librerfq') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($original['items'] as $item): ?>
                    <tr>
                        <td><?= esc_html($item['name']) ?>
                            <?php foreach ($item['attributes'] as $key => $value): ?>
                            <br><small><?= esc_html(wc_attribute_label(str_replace('attribute_', '', $key)) . ': ' . $value) ?></small>
                        <?php endforeach; ?></td>
                        <td><?= esc_html($item['sku']) ?></td>
                        <td><?= esc_html($item['quantity']) ?></td>
                        <td><strong><?= esc_html($item['requested_quantity'] ?? $item['quantity']) ?></strong>
                        </td>
                        <td><?= $item['unit_price'] === '' ? '–' : wp_kses_post(wc_price($item['unit_price'], ['currency' => $original['currency']])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="description"><?= __('Unit prices at submission. Recheck quantities, shipping and taxes before quoting.', 'librerfq') ?></p>
    </details>
</section>

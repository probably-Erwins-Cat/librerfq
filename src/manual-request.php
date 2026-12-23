<?php

namespace LibreRFQ;

defined('ABSPATH') || exit;
?>
<h1><?= __('Create manual request', 'librerfq') ?></h1>
<p><a href="<?= esc_url(admin_url('admin.php?page=librerfq-requests')) ?>">← <?= __('Back to requests', 'librerfq') ?></a>
</p>
<form action="<?= esc_url(admin_url('admin-post.php')) ?>" method="post">
    <?php wp_nonce_field('librerfq_manual_request'); ?>
    <input type="hidden" name="action" value="librerfq_manual_request">
    <div class="lrfq-columns">
        <div>
            <section>
                <h2><?= __('Contact', 'librerfq') ?></h2>
                <div class="lrfq-manual-fields">
                    <?php self::field('contact', 'first_name', __('First name', 'librerfq'), true);
                    self::field('contact', 'last_name', __('Last name', 'librerfq'), true);
                    self::field('contact', 'email', 'E-Mail', true);
                    self::field('contact', 'phone', __('Phone', 'librerfq'));
                    self::field('contact', 'reference', _x('Reference', "manual-request", 'librerfq')); ?>
                    <label><?= __('Request language', 'librerfq') ?><br><select name="locale"><?php foreach (I18n::languages() as $key => $locale): ?><option value="<?= esc_attr($locale) ?>"><?= esc_html(I18n::label($key)) ?></option><?php endforeach; ?></select></label>
                </div>
            </section>
            <section>
                <h2><?= __('Billing address', 'librerfq') ?></h2>
                <div class="lrfq-manual-fields">
                    <?php
                    $fields = ['company' => __('Company / institution', 'librerfq'), 'first_name' => __('First name', 'librerfq'),
                        'last_name' => __('Last name', 'librerfq'), 'address_1' => __('Street address', 'librerfq'),
                        'address_2' => __('Address line 2', 'librerfq'), 'postcode' => _x('Postal code', "manual-request", 'librerfq'),
                        'city' => __('City', 'librerfq'), 'state' => __('Region', 'librerfq'), 'country' => __('Country', 'librerfq')];
                    foreach($fields as $key => $label) {
                        self::field('billing', $key, $label, in_array($key, ['address_1', 'postcode', 'city', 'country'], true));
                    } ?>
                </div>
                <p><label><input id="lrfq-manual-different" name="different" type="checkbox" value="1"> <?= __('Different shipping address', 'librerfq') ?></label>
                </p>
                <fieldset id="lrfq-manual-delivery" hidden disabled>
                    <h3><?= __('Shipping address', 'librerfq') ?></h3>
                    <div class="lrfq-manual-fields"><?php foreach($fields as $key => $label) {
                        self::field('shipping', $key, $label, in_array($key, ['address_1', 'postcode', 'city', 'country'], true));
                    } ?></div>
                </fieldset>
            </section>
        </div>
        <aside>
            <section>
                <h2><?= __('Items', 'librerfq') ?></h2>
                <div id="lrfq-manual-items">
                </div>
                <template id="lrfq-manual-row">
                    <div class="lrfq-manual-row">
                        <select class="wc-product-search" data-action="woocommerce_json_search_products_and_variations" data-placeholder="<?= __('Search products …', 'librerfq') ?>" style="width:100%"></select>
                        <input type="number" min="1" max="999999" step="1" value="1" required aria-label="<?= __('Quantity', 'librerfq') ?>" style="width:82px">
                        <button type="button" class="button lrfq-manual-remove" aria-label="<?= __('Remove', 'librerfq') ?>">×</button>
                </div></template>
                <p><button class="button" type="button" id="lrfq-manual-add"><?= __('Add item', 'librerfq') ?></button>
                </p>
                <p class="description"><?= __('Out-of-stock items and larger quantities are supported.', 'librerfq') ?></p>
                <h3><?= __('Custom line', 'librerfq') ?></h3>
                <p><label><?= __('Description', 'librerfq') ?><input class="widefat" name="custom_name"></label>
                </p>
                <p><label><?= __('Quantity', 'librerfq') ?> <input type="number" min="1" max="999999" step="1" name="custom_quantity" value="1" style="width:85px"></label>
                </p>
            </section>
            <section>
                <h2><?= __('Customer message', 'librerfq') ?></h2>
                <textarea class="widefat" rows="5" name="message"></textarea>
            </section>
        </aside>
    </div>
    <p class="description"><?= __('The request is saved. You can then create and send a quotation.', 'librerfq') ?></p>
    <?php submit_button(__('Create manual request', 'librerfq')); ?>
</form>
<style>
.lrfq-manual-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:12px}
.lrfq-manual-row{display:grid;grid-template-columns:minmax(0,1fr) 82px 34px;gap:8px;align-items:center;margin:10px 0}
</style>
<script>
(function(){
const rows=document.getElementById('lrfq-manual-items'), template=document.getElementById('lrfq-manual-row');
const different=document.getElementById('lrfq-manual-different'), delivery=document.getElementById('lrfq-manual-delivery');
let index=0;
function add(){
    const row=template.content.firstElementChild.cloneNode(true);
    row.querySelector('select').name='items['+index+'][product]';
    row.querySelector('input').name='items['+index+'][quantity]';
    index++;
    row.querySelector('button').onclick=()=>row.remove();
    rows.append(row);
    jQuery(document.body).trigger('wc-enhanced-select-init');
}
different.onchange=()=>{delivery.hidden=delivery.disabled=!different.checked;};
document.getElementById('lrfq-manual-add').onclick=add;
add();
})();
</script>

<?php

namespace LibreRFQ;

defined('ABSPATH') || exit;
?>
<form class="lrfq"<?= ButtonSettings::style() ?> method="post" action="<?= esc_url(self::formUrl()) ?>">
    <h2><?= __('Request a quote', 'librerfq') ?></h2>
    <p><?= __('Request a quotation. A confirmation will be sent by email.', 'librerfq') ?></p>
    <?php if (self::$error): ?>
    <p role="alert"><?= esc_html(self::$error) ?></p>
    <?php endif; ?>
    <?php wp_nonce_field(self::action(), 'lrfq_nonce', false); ?>
    <div aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden">
        <label>Website<input name="lrfq_website" type="text" tabindex="-1" autocomplete="off"></label>
    </div>
    <?php if ($privacyUrl = get_privacy_policy_url()): ?>
    <p><a href="<?= esc_url($privacyUrl) ?>" target="_blank" rel="noopener"><?= __('Privacy policy', 'librerfq') ?></a>
    </p>
    <?php endif; ?>
    <fieldset>
        <legend><?= _x('Requested items', "form", 'librerfq') ?></legend>
        <p><?= __('You can request larger quantities. Your cart stays unchanged.', 'librerfq') ?></p>
        <?php if (count(self::cartItems()) < count(WC()->cart->get_cart())): ?>
        <p><?= __('Items with quotation disabled are omitted and remain in your cart.', 'librerfq') ?></p>
        <?php endif; ?>
                <?php $listed = self::listItems();
        foreach (self::cartItems() as $key => $line):
            $name = 'qty_' . $key; ?>
        <label class="lrfq-item">
            <span><?= esc_html($line['data']->get_name()) ?>
                <small><?= esc_html($line['data']->get_sku()) ?></small>
            </span>
            <span><?= __('Quantity', 'librerfq') ?>
                <input type="number" min="1" max="999999" step="1" required name="lrfq[<?= esc_attr($name) ?>]" value="<?= esc_attr(self::$values[$name] ?? $listed[$line['data']->get_id()]['quantity'] ?? $line['quantity']) ?>">
            </span>
        </label>
        <?php endforeach; ?>
        <?php foreach (self::extraItems() as $id => $extra): $direct = $extra['product']; ?>
        <label class="lrfq-item">
            <span><?= esc_html($direct->get_name()) ?><small><?= esc_html($direct->get_sku()) ?></small></span>
            <span><?= __('Quantity', 'librerfq') ?><input type="number" min="1" max="999999" step="1" required name="lrfq[qty_extra_<?= $id ?>]" value="<?= esc_attr(self::$values['qty_extra_' . $id] ?? $extra['quantity']) ?>"></span>
        </label>
        <?php endforeach; ?>
    </fieldset>
    <p><?= __('* Required fields', 'librerfq') ?></p>
    <fieldset>
        <legend><?= __('Contact', 'librerfq') ?></legend>
        <div class="lrfq-grid">
                    <?php
                    self::field('first_name', __('First name', 'librerfq'), true);
            self::field('last_name', __('Last name', 'librerfq'), true);
            self::field('email', __('Email', 'librerfq'), true, 'email');
            self::field('phone', __('Phone', 'librerfq'), false, 'tel');
            self::field('reference', _x('Reference', "form", 'librerfq'));
            ?>
        </div>
    </fieldset>
    <fieldset>
        <legend><?= __('Billing address', 'librerfq') ?></legend>
        <div class="lrfq-grid"><?php self::address(''); ?></div>
    </fieldset>
    <label><input id="lrfq-different" name="lrfq[different]" type="checkbox" value="1" <?php checked($different); ?>>
    <?= __('Ship to a different address', 'librerfq') ?></label>
    <fieldset id="lrfq-shipping" <?= $different ? '' : 'hidden disabled' ?>>
        <legend><?= __('Shipping address', 'librerfq') ?></legend>
        <div class="lrfq-grid"><?php self::address('ship_'); ?></div>
    </fieldset>
    <label><?= __('Message', 'librerfq') ?>
        <textarea name="lrfq[message]" maxlength="1500" rows="4"><?= esc_textarea(self::$values['message'] ?? '') ?></textarea>
    </label>
    <div class="lrfq-action">
        <button class="button" type="submit"><?= esc_html(ButtonSettings::text('submit')) ?></button>
        <?= $back ?>
    </div>
</form>

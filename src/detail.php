<?php

namespace LibreRFQ;

defined('ABSPATH') || exit;
$s = $row['snapshot'];
$c = $s['contact'];
$notices = [
    'saved' => __('Changes saved.', 'librerfq'),
    'sent' => __('Email submitted for delivery.', 'librerfq'),
    'failed' => __('Email submission failed.', 'librerfq'),
];
$result = sanitize_key($_GET['result'] ?? '');
?>
<p><a href="<?= esc_url(self::url($filters)) ?>">← <?= __('Back to requests', 'librerfq') ?></a>
</p>
<h1><?= esc_html($row['number']) ?></h1>
<p><?= esc_html(self::date($row['created_utc']) . ' · ' . $s['locale']) ?></p>
<?php if (isset($notices[$result])): ?>
<div class="notice notice-<?= $result === 'failed' ? 'error' : 'success' ?>">
    <p><?= $notices[$result] ?></p>
</div>
<?php endif; ?>
<div class="lrfq-columns">
    <div>
        <section>
            <h2><?= __('Contact', 'librerfq') ?></h2>
            <details style="margin-bottom:14px">
                <summary class="button"><?= __('Edit contact', 'librerfq') ?></summary>
                <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
                    <?php wp_nonce_field('librerfq_review_' . $id); ?>
                    <input type="hidden" name="action" value="librerfq_review">
                    <input type="hidden" name="request_id" value="<?= $id ?>">
                    <input type="hidden" name="revision" value="<?= (int) $row['revision'] ?>">
                    <?php
                    $fields = [
                        'company' => __('Company / institution', 'librerfq'),
                        'first_name' => __('First name', 'librerfq'), 'last_name' => __('Last name', 'librerfq'),
                        'email' => 'E-Mail', 'phone' => __('Phone', 'librerfq'), 'reference' => _x('Reference', "detail", 'librerfq'),
                        'address_1' => __('Street address', 'librerfq'), 'address_2' => __('Address line 2', 'librerfq'),
                        'postcode' => _x('Postal code', "detail", 'librerfq'), 'city' => __('City', 'librerfq'), 'state' => __('Region', 'librerfq'), 'country' => __('Country (ISO code)', 'librerfq'),
                    ];
                    foreach (['contact' => __('Contact person', 'librerfq'), 'billing' => __('Billing address', 'librerfq'), 'shipping' => __('Shipping address', 'librerfq')] as $group => $heading):
                        $values = $s[$group] ?? $s['billing'];
                        ?>
                    <?php if ($group === 'shipping'): ?>
                    <label><input type="checkbox" name="different" value="1" <?= checked($s['shipping'] !== null, true, false) ?>> <?= __('Use a different shipping address', 'librerfq') ?></label>
                    <?php endif; ?>
                    <h3><?= esc_html($heading) ?></h3>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr));gap:10px">
                        <?php foreach($values as $key => $value): if (!isset($fields[$key])) {
                            continue;
                        } ?>
                        <label><?= esc_html($fields[$key]) ?><br>
                            <input class="widefat" id="lrfq-contact-<?= esc_attr($group . '-' . $key) ?>" type="<?= $key === 'email' ? 'email' : 'text' ?>" name="<?= esc_attr($group) ?>[<?= esc_attr($key) ?>]" value="<?= esc_attr($value) ?>"></label>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                    <p class="description"><?= __('The previous version is archived. Finalized quotes retain their original contact details.', 'librerfq') ?></p>
                    <button class="button button-primary" name="operation" value="contact"><?= __('Save contact', 'librerfq') ?></button>
                </form>
            </details>
            <div class="lrfq-contact-grid">
                <div>
                    <h3><?= __('Contact person', 'librerfq') ?></h3>
                    <strong><?= esc_html($c['first_name'] . ' ' . $c['last_name']) ?></strong><br>
                    <a href="mailto:<?= esc_attr($c['email']) ?>"><?= esc_html($c['email']) ?></a><br>
                    <?= esc_html($c['phone']) ?>
                    <?php if ($c['reference'] !== ''): ?>
                    <p><?= _x('Reference', "detail", 'librerfq') ?> · <?= esc_html($c['reference']) ?></p>
                    <?php endif; ?>
                </div>
                <div>
                    <h3><?= __('Billing address', 'librerfq') ?></h3><?= self::address($s['billing']) ?></div>
                <div>
                    <h3><?= __('Shipping address', 'librerfq') ?></h3>
                <?= $s['shipping'] ? self::address($s['shipping']) : __('Same as billing', 'librerfq') ?></div>
            </div>
            <div class="lrfq-contact-meta">
                <div>
                    <h3><?= __('Message', 'librerfq') ?></h3>
                    <?= $s['message'] === '' ? '–' : nl2br(esc_html($s['message'])) ?>
                </div>
                <div>
                    <h3><?= __('Customer account', 'librerfq') ?></h3>
                    <?php $account = get_user_by('email', $c['email']);
                    $accountId = (int) ($row['customer_id'] ?? 0); ?>
                    <?php if ($accountId): ?>
                    <p><?= esc_html(__('Linked account', 'librerfq') . ' #' . $accountId) ?></p>
                    <?php else: ?>
                    <p><?= __('No customer account linked.', 'librerfq') ?></p>
                    <?php endif; ?>
                    <?php if ($account || $accountId): ?>
                    <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
                        <?php wp_nonce_field('librerfq_account_link_' . $id); ?>
                        <input type="hidden" name="action" value="librerfq_account_link">
                        <input type="hidden" name="request_id" value="<?= $id ?>">
                        <?php if ($account && $accountId !== (int) $account->ID): ?>
                        <p><label><input type="checkbox" name="verified" value="1" required> <?= __('Identity verified for this request. The matching email account may view issued offers.', 'librerfq') ?></label>
                        </p>
                        <button class="button" name="operation" value="link"><?= __('Link account', 'librerfq') ?></button>
                        <?php endif; ?>
                        <?php if ($accountId): ?>
                        <button class="button" name="operation" value="unlink" formnovalidate><?= __('Unlink account', 'librerfq') ?></button>
                        <?php endif; ?>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </section>

    </div>
    <aside>
        <section>
            <h2><?= __('Review', 'librerfq') ?></h2>
            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
                <?php wp_nonce_field('librerfq_review_' . $id); ?>
                <input type="hidden" name="action" value="librerfq_review">
                <input type="hidden" name="request_id" value="<?= $id ?>">
                <input type="hidden" name="revision" value="<?= (int) $row['revision'] ?>">
                <label>Status<br><select name="status"><?php self::options($row['status']); ?></select></label>
                <p class="description"><?= __('Changing the status does not send emails.', 'librerfq') ?></p>
                <p><label><?= __('Internal notes', 'librerfq') ?>
                        <textarea class="widefat" rows="3" maxlength="12000" name="notes"><?= esc_textarea($row['internal_notes'] ?? '') ?></textarea></label>
                </p>
                <button class="button button-primary" name="operation" value="save"><?= __('Save', 'librerfq') ?></button>
            </form>
        </section>

    </aside>
</div>
<?php QuoteEditor::render($id); ?>
<div class="lrfq-full">
    <section>
        <h2><?= __('Customer communication', 'librerfq') ?></h2>
        <?php
        $chosen = isset($_GET['quote']) ? Quotes::find(absint($_GET['quote'])) : Quotes::latest($id);
        if ($chosen && (int) $chosen['request_id'] !== $id) {
            $chosen = null;
        }
        ?>
        <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
            <?php wp_nonce_field('librerfq_communicate_' . $id); ?>
            <input type="hidden" name="action" value="librerfq_communicate">
            <input type="hidden" name="request_id" value="<?= $id ?>">
            <?php if ($chosen && $chosen['status'] === 'final'): ?>
            <input type="hidden" name="quote_id" value="<?= (int) $chosen['id'] ?>">
            <p><strong><?= esc_html($chosen['reference']) ?></strong>
            </p>
            <p><?= __('Recipient', 'librerfq') ?>: <?= esc_html($chosen['snapshot']['contact']['email']) ?></p>
            <p><strong><?= __('Quotation language', 'librerfq') ?></strong>
            </p>
            <?php $preferred = I18n::key($chosen['snapshot']['locale'] ?? $s['locale']);
                $languages = QuoteArchive::languages($chosen);
                if (!in_array($preferred, $languages, true)) {
                    $preferred = 'en';
                } ?>
            <p><?php foreach ($languages as $lang): ?><label style="display:inline-block;margin-right:12px"><input type="checkbox" name="languages[]" value="<?= esc_attr($lang) ?>" <?php checked($preferred, $lang); ?>> <?= esc_html(I18n::label($lang)) ?></label><?php endforeach; ?></p>
            <?php if (!empty($chosen['issued_pdf_de']) && !empty($chosen['issued_pdf_en'])): ?>
            <p><?php foreach($languages as $lang): ?><a href="<?= esc_url(wp_nonce_url(add_query_arg(['action' => 'librerfq_pdf', 'quote_id' => $chosen['id'], 'lang' => $lang, 'copy' => 'sent'], admin_url('admin-post.php')), 'librerfq_pdf_' . $chosen['id'])) ?>" target="_blank" rel="noopener"><?= esc_html(strtoupper($lang)) ?> · <?= __('Archived PDF', 'librerfq') ?></a> &nbsp;<?php endforeach; ?></p>
            <?php endif; ?>
            <?php else: ?>
            <p><?= __('Recipient', 'librerfq') ?>: <?= esc_html($c['email']) ?></p>
            <p><?= __('Send an update on the current request status.', 'librerfq') ?></p>
            <?php endif; ?>
            <p><label><input type="checkbox" name="confirm" required> <?= __('Quote details reviewed. Confirm email delivery', 'librerfq') ?></label>
            </p>
            <?php if ($chosen && $chosen['status'] === 'final'): ?>
            <?php if (!Quotes::ready($chosen) && empty($chosen['issued_pdf_de'])): ?>
            <p style="color:#a00"><?= __('Complete validity, shipping cost, payment and delivery terms.', 'librerfq') ?></p>
            <?php endif; ?>
            <button class="button button-primary" name="mode" value="quote" <?= !Quotes::ready($chosen) && empty($chosen['issued_pdf_de']) ? 'disabled' : '' ?>><?= __('Send quotation', 'librerfq') ?></button>
            <?php else: ?>
            <button class="button" name="mode" value="status"><?= __('Send status', 'librerfq') ?></button>
            <?php endif; ?>
        </form>
        <?php
            global $wpdb;
        $messages = $wpdb->get_results($wpdb->prepare("SELECT m.created_utc,m.recipient,m.kind,m.success,q.reference FROM {$wpdb->prefix}librerfq_messages m LEFT JOIN {$wpdb->prefix}librerfq_quotes q ON q.id=m.quote_id WHERE m.request_id=%d ORDER BY m.id DESC LIMIT 20", $id));
        if ($messages): ?>
        <h3><?= __('Delivery history', 'librerfq') ?></h3>
        <?php foreach($messages as $entry): ?>
        <p><strong><?= esc_html(self::date($entry->created_utc)) ?></strong><br>
            <?= esc_html($entry->recipient) ?><br>
            <?= esc_html($entry->reference ?: __('Status update', 'librerfq')) ?>
            <?php if (str_starts_with($entry->kind, 'quote_') && $entry->kind !== 'quote_preview'): ?> · <?= esc_html(strtoupper(str_replace('_', ' / ', substr($entry->kind, 6)))) ?><?php elseif ($entry->kind === 'reminder'): ?> · <?= __('Expiry reminder', 'librerfq') ?><?php endif; ?> · <?= $entry->success ? __('Submitted for delivery', 'librerfq') : __('Failed', 'librerfq') ?></p>
        <?php endforeach; endif; ?>
    </section>
    <section>
        <h2><?= __('Quote acceptance and order', 'librerfq') ?></h2>
        <?php $linked = OrderTransfer::linked($id); ?>
        <?php $externalOrder = $wpdb->get_var($wpdb->prepare("SELECT source_order_id FROM {$wpdb->prefix}librerfq_quotes WHERE request_id=%d AND source_order_id>0 LIMIT 1", $id)); ?>
        <?php if ($linked): $order = wc_get_order((int) $linked['order_id']); ?>
        <p><?= esc_html($linked['reference']) ?> · <?= __('WooCommerce order', 'librerfq') ?>
            <?php if ($order): ?><a href="<?= esc_url($order->get_edit_order_url()) ?>">#<?= esc_html($order->get_order_number()) ?></a> · <?= esc_html(wc_get_order_status_name($order->get_status())) ?>
            <?php else: ?>#<?= (int) $linked['order_id'] ?> · <?= __('Order unavailable', 'librerfq') ?><?php endif; ?></p>
        <?php elseif ($externalOrder): ?>
        <p><?= __('Imported case with an order in its source system', 'librerfq') ?> #<?= esc_html($externalOrder) ?>.</p>
        <?php elseif ($chosen && ($chosen['decision'] ?? '') === 'declined'): ?>
        <p><strong><?= esc_html(QuoteDecision::label('declined')) ?></strong> · <?= esc_html(self::date($chosen['decision_utc'])) ?></p>
        <p><?= __('Create a new revision if the customer requests another offer.', 'librerfq') ?></p>
        <?php elseif ($chosen && $chosen['status'] === 'final' && Quotes::readyForOrder($chosen)): ?>
        <p><?= __('Quote', 'librerfq') ?>: <strong><?= esc_html($chosen['reference']) ?></strong>
        </p>
        <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
            <?php wp_nonce_field('librerfq_order_' . $id); ?>
            <input type="hidden" name="action" value="librerfq_order">
            <input type="hidden" name="request_id" value="<?= $id ?>">
            <input type="hidden" name="quote_id" value="<?= (int) $chosen['id'] ?>">
            <?php if (($chosen['decision'] ?? '') === 'accepted'): ?><p><strong><?= esc_html(__('Accepted online', 'librerfq')) ?></strong> · <?= esc_html(self::date($chosen['decision_utc'])) ?></p><?php endif; ?>
            <p><label><input type="checkbox" name="accepted" required <?= checked($chosen['decision'] ?? '', 'accepted', false) ?>> <?= __('The customer accepted this quote revision.', 'librerfq') ?></label>
            </p>
            <?php $availability = Availability::check($chosen['snapshot']['items']);
            if (!$availability['all_available']): ?>
            <p><strong><?= __('Stock is insufficient or unknown.', 'librerfq') ?></strong>
            </p>
            <p><label><input type="checkbox" name="confirm_availability" required> <?= __('Availability manually checked and agreed.', 'librerfq') ?></label>
            </p>
            <?php endif; ?>
            <button class="button button-primary"><?= __('Create WooCommerce order', 'librerfq') ?></button>
            <p class="description"><?= __('The new order is pending payment. Manage payment, invoicing and fulfillment in WooCommerce.', 'librerfq') ?></p>
        </form>
        <?php else: ?>
        <p><?= __('Select a valid, finalized quote for order creation.', 'librerfq') ?></p>
        <?php endif; ?>
    </section>
    <section>
        <h2>Export</h2>
        <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
            <?php wp_nonce_field('librerfq_transfer'); ?>
            <input type="hidden" name="action" value="librerfq_transfer">
            <input type="hidden" name="ids[]" value="<?= $id ?>">
            <label><input type="checkbox" name="redact" value="1"> <?= __('Exclude contacts, identifiers and free text', 'librerfq') ?></label>
            <p class="description"><?= __('Full export includes internal notes.', 'librerfq') ?></p>
            <p><button class="button" name="format" value="json">JSON ↓</button>
                <button class="button" name="format" value="csv">CSV ↓</button>
            </p>
        </form>
    </section>
    <?php
    global $wpdb;
    $history = $wpdb->get_results($wpdb->prepare("SELECT revision,saved_utc FROM {$wpdb->prefix}librerfq_requests_history WHERE request_id=%d ORDER BY saved_utc,revision ASC", $id));
    if ($history): ?>
    <section>
        <h2><?= __('Before each correction', 'librerfq') ?></h2>
        <p><?= __('Full JSON including personal data and internal notes.', 'librerfq') ?></p>
        <?php foreach ($history as $i => $entry): ?>
        <form action="<?= esc_url(admin_url('admin-post.php')) ?>" method="post">
            <?php wp_nonce_field('librerfq_transfer'); ?>
            <input type="hidden" name="action" value="librerfq_transfer">
            <input type="hidden" name="request_id" value="<?= $id ?>">
            <input type="hidden" name="revision" value="<?= (int) $entry->revision ?>">
            <p><?= $i === 0 ? 'Original' : '#' . ($i + 1) ?> · <?= esc_html(self::date($entry->saved_utc)) ?>
                <button class="button" name="format" value="previous">JSON ↓</button>
            </p>
        </form>
    <?php endforeach; ?></section>
    <?php endif; ?>
</div>

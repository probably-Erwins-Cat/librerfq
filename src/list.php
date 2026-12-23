<?php

namespace LibreRFQ;

defined('ABSPATH') || exit;
?>
<h1>LibreRFQ · <?= __('Requests', 'librerfq') ?></h1>
<p><a class="button button-primary" href="<?= esc_url(self::url(['manual' => 1])) ?>"><?= __('Create manual request', 'librerfq') ?></a>
</p>
<form method="get" class="lrfq-filter">
    <input type="hidden" name="page" value="<?= self::PAGE ?>">
    <input type="search" class="regular-text" name="s" aria-label="<?= __('Search', 'librerfq') ?>" placeholder="<?= __('Number, name, company, email, item …', 'librerfq') ?>" value="<?= esc_attr($query) ?>">
    <select name="status" aria-label="Status">
        <option value=""><?= __('All statuses', 'librerfq') ?></option>
        <?php self::options($status); ?>
    </select>
    <button class="button button-primary"><?= __('Filter', 'librerfq') ?></button>
    <a href="<?= esc_url(self::url()) ?>"><?= __('Reset', 'librerfq') ?></a>
    <strong><?= (int) $list['total'] ?> <?= __('results', 'librerfq') ?></strong>
</form>
<?php if (isset($_GET['rfq_added'],$_GET['rfq_skipped'])): ?>
<div class="notice notice-success">
    <p><?= __('Imported', 'librerfq') ?>: <?= absint($_GET['rfq_added']) ?> · <?= __('Quote revisions imported', 'librerfq') ?>: <?= absint($_GET['rfq_quotes'] ?? 0) ?> · <?= __('Identical requests', 'librerfq') ?>: <?= absint($_GET['rfq_skipped']) ?></p>
</div>
<?php endif; ?>
<?php if (!empty($_GET['rfq_conflicts'])): ?>
<div class="notice notice-warning">
    <p><?= absint($_GET['rfq_conflicts']) ?> · <?= __('Same reference, different data. Changes were not applied.', 'librerfq') ?></p>
</div>
<?php endif; ?>
<?php if (!empty($_GET['rfq_corrected'])): ?>
<div class="notice notice-success">
    <p><?= __('Corrections with prior version saved', 'librerfq') ?>: <?= absint($_GET['rfq_corrected']) ?></p>
</div>
<?php endif; ?>
<form action="<?= esc_url(admin_url('admin-post.php')) ?>" method="post">
    <?php wp_nonce_field('librerfq_transfer'); ?>
    <input type="hidden" name="action" value="librerfq_transfer">
    <input type="hidden" name="query" value="<?= esc_attr($query) ?>">
    <input type="hidden" name="status" value="<?= esc_attr($status) ?>">
    <div class="lrfq-filter">
        <select name="scope" aria-label="Export">
            <option value="selected"><?= __('Selected requests', 'librerfq') ?></option>
            <option value="filtered"><?= __('All results (all pages)', 'librerfq') ?></option>
        </select>
        <label><input type="checkbox" name="redact" value="1"> <?= __('Exclude contacts, identifiers and free text', 'librerfq') ?></label>
        <button class="button" name="format" value="json">JSON ↓</button>
        <button class="button" name="format" value="csv">CSV ↓</button>
    </div>
    <p class="description"><?= __('Choose full JSON for reimport. Full exports include personal data and internal notes.', 'librerfq') ?></p>
    <div class="lrfq-scroll">
        <table class="widefat striped">
            <thead>
                <tr>
                    <th class="check-column"><input type="checkbox" aria-label="<?= __('Select page', 'librerfq') ?>">
                    </th>
                    <th><?= __('Request number', 'librerfq') ?></th>
                    <th><?= _x('Received', "list", 'librerfq') ?></th>
                    <th><?= __('Contact', 'librerfq') ?></th>
                    <th><?= __('Institution / company', 'librerfq') ?></th>
                    <th><?= __('Language', 'librerfq') ?></th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$list['rows']): ?>
                <tr>
                    <td colspan="7"><?= __('No requests found.', 'librerfq') ?></td>
                </tr>
                <?php endif; ?>
                <?php foreach ($list['rows'] as $entry):
                    $s = $entry['snapshot'];
                    $c = $s['contact'];
                    $link = self::url(['request' => $entry['id']] + $filters); ?>
                <tr>
                    <th scope="row" class="check-column"><input type="checkbox" name="ids[]" value="<?= (int) $entry['id'] ?>" aria-label="<?= esc_attr($entry['reference']) ?>">
                    </th>
                    <td><strong><a href="<?= esc_url($link) ?>"><?= esc_html($entry['reference']) ?></a></strong>
                    </td>
                    <td><?= esc_html(self::date($entry['created_utc'])) ?></td>
                    <td><?= esc_html($c['first_name'] . ' ' . $c['last_name']) ?><br><?= esc_html($c['email']) ?></td>
                    <td><?= esc_html($s['billing']['company'] ?: '–') ?></td>
                    <td><?= esc_html(strtoupper(substr($s['locale'], 0, 2))) ?></td>
                    <td><span class="lrfq-tag <?= esc_attr($entry['status']) ?>"><?= esc_html(self::statuses()[$entry['status']] ?? $entry['status']) ?></span>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</form>
<details style="margin-top:20px">
    <summary style="cursor:pointer"><strong><?= __('Import JSON', 'librerfq') ?></strong>
    </summary>
    <p><?= __('Full LibreRFQ files only. Existing references are checked for changes. No emails are sent.', 'librerfq') ?></p>
    <form action="<?= esc_url(admin_url('admin-post.php')) ?>" method="post" enctype="multipart/form-data">
        <?php wp_nonce_field('librerfq_transfer'); ?>
        <input type="hidden" name="action" value="librerfq_transfer">
        <input type="file" name="document" accept=".json,application/json" required>
        <p><label><input type="checkbox" name="correct" value="1"> <?= __('Apply changes as corrections and save previous versions (including status and internal notes).', 'librerfq') ?></label>
        </p>
        <button class="button" name="format" value="import"><?= __('Import', 'librerfq') ?></button>
    </form>
</details>
<?php if ($list['pages'] > 1): ?>
<nav class="lrfq-filter">
    <?php foreach ([-1 => __('Previous', 'librerfq'), 1 => __('Next', 'librerfq')] as $step => $label):
        $next = $list['page'] + $step;
        if ($next >= 1 && $next <= $list['pages']): ?>
    <a class="button" href="<?= esc_url(self::url(['paged' => $next] + $filters)) ?>"><?= $label ?></a>
    <?php endif; endforeach; ?>
    <span><?= $list['page'] . ' / ' . $list['pages'] ?></span>
</nav>
<?php endif; ?>

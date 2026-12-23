<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class Reminders
{
    private const OPTION = 'librerfq_reminders';
    private const HOOK = 'librerfq_quote_reminders';

    public static function settings(): array
    {
        return array_replace(['enabled' => false, 'days' => 3], (array) get_option(self::OPTION, []));
    }

    public static function register(): void
    {
        add_action(self::HOOK, [self::class, 'run']);
        add_action('init', static function () {
            if (self::settings()['enabled'] && !wp_next_scheduled(self::HOOK)) {
                wp_schedule_event(time() + 300, 'hourly', self::HOOK);
            }
        });
    }

    public static function stop(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    public static function settingsForm(): void
    {

        if (isset($_POST['lrfq_reminder_save'])) {
            check_admin_referer('librerfq_reminders');
            $enabled = !empty($_POST['reminder_enabled']);
            $days = max(1, min(30, absint($_POST['reminder_days'] ?? 3)));
            update_option(self::OPTION, ['enabled' => $enabled, 'days' => $days], false);
            if (!$enabled) {
                self::stop();
            } elseif (!wp_next_scheduled(self::HOOK)) {
                wp_schedule_event(time() + 300, 'hourly', self::HOOK);
            }
            echo '<div class="notice notice-success"><p>' . (__('Reminder settings saved.', 'librerfq')) . '</p></div>';
        }
        $cfg = self::settings();
        ?>
        <hr><h2><?= __('Automatic expiry reminders', 'librerfq') ?></h2>
        <form method="post"><?php wp_nonce_field('librerfq_reminders'); ?>
        <p><label><input type="checkbox" name="reminder_enabled" value="1" <?= checked($cfg['enabled'], true, false) ?>> <?= __('Enable reminder emails', 'librerfq') ?></label></p>
        <p><label><?= __('Days before expiry', 'librerfq') ?> <input type="number" min="1" max="30" name="reminder_days" value="<?= esc_attr($cfg['days']) ?>" style="width:5em"></label></p>
        <p class="description"><?= __('Once per latest sent revision, at least one day after sending. Expired, closed, converted or superseded quotes are skipped. Edit the text under Email templates.', 'librerfq') ?></p>
        <?php submit_button(__('Save reminders', 'librerfq'), 'primary', 'lrfq_reminder_save'); ?>
        </form>
        <?php
    }

    /** Atomic claim: at most one automatic attempt per revision, even on overlapping cron runs. */
    public static function sendDue(int $id, int $days): bool
    {
        global $wpdb;
        $p = $wpdb->prefix . 'librerfq_';
        $quote = Quotes::find($id);
        if (!$quote || $quote['status'] !== 'final' || !empty($quote['decision']) || !empty($quote['reminder_attempted_utc']) || empty($quote['issued_pdf_de']) || empty($quote['issued_pdf_en'])) {
            return false;
        }
        $request = Requests::find((int) $quote['request_id']);
        if (!$request || $request['status'] !== 'quoted') {
            return false;
        }
        $s = $quote['snapshot'];
        $recipient = $s['contact']['email'] ?? '';
        if (!is_email($recipient) || strcasecmp($recipient, $request['snapshot']['contact']['email'] ?? '') !== 0) {
            return false;
        }
        $today = current_datetime()->format('Y-m-d');
        $until = $s['terms']['valid_until'] ?? '';
        if ($until < $today || $until > current_datetime()->modify('+' . $days . ' days')->format('Y-m-d')) {
            return false;
        }
        $sent = $wpdb->get_var($wpdb->prepare("SELECT MAX(created_utc) FROM {$p}messages WHERE quote_id=%d AND LOWER(recipient)=%s AND success=1 AND kind IN ('quote_de','quote_en','quote_de_en','quote_en_de','quote_languages')", $id, strtolower($recipient)));
        if (!$sent || $sent > gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)) {
            return false;
        }
        $claimed = $wpdb->query($wpdb->prepare("UPDATE {$p}quotes q
            JOIN {$p}requests r ON r.id=q.request_id
            LEFT JOIN {$p}quotes newer ON newer.request_id=q.request_id AND newer.sequence_no>q.sequence_no
            LEFT JOIN {$p}quotes ordered ON ordered.request_id=q.request_id AND (ordered.order_id>0 OR ordered.source_order_id>0)
            SET q.reminder_attempted_utc=%s
            WHERE q.id=%d AND q.reminder_attempted_utc IS NULL AND q.decision IS NULL AND q.status='final' AND r.status='quoted'
            AND r.revision=%d AND newer.id IS NULL AND ordered.id IS NULL", current_time('mysql', true), $id, (int) $request['revision']));
        if ($claimed !== 1) {
            return false;
        }
        [$subject,$body] = MailTemplates::render('reminder', $s['locale'], [
            'shop' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            'name' => trim(($s['contact']['first_name'] ?? '') . ' ' . ($s['contact']['last_name'] ?? '')),
            'reference' => $quote['reference'], 'valid_until' => $until,
        ]);
        $body .= "\n\n" . $quote['reference'] . ' · ' . $until;
        $reply = get_option('librerfq_shop_email') ?: get_option('admin_email');
        $headers = ['Content-Type: text/plain; charset=UTF-8'];
        if (is_email($reply)) {
            $headers[] = 'Reply-To: ' . $reply;
        }
        $ok = false;
        try {
            $ok = (bool) wp_mail($recipient, $subject, $body, $headers);
        } catch (\Throwable $error) {
        }
        $wpdb->insert($p . 'messages', ['request_id' => $request['id'], 'quote_id' => $id, 'created_utc' => current_time('mysql', true), 'recipient' => $recipient, 'kind' => 'reminder', 'success' => (int) $ok]);
        return $ok;
    }

    public static function run(): void
    {
        $cfg = self::settings();
        if (!$cfg['enabled']) {
            return;
        }
        global $wpdb;
        $p = $wpdb->prefix . 'librerfq_';
        $after = 0;
        do {
            $ids = $wpdb->get_col($wpdb->prepare("SELECT q.id FROM {$p}quotes q JOIN {$p}requests r ON r.id=q.request_id
                WHERE q.id>%d AND q.status='final' AND q.reminder_attempted_utc IS NULL AND q.decision IS NULL AND r.status='quoted'
                AND NOT EXISTS (SELECT 1 FROM {$p}quotes newer WHERE newer.request_id=q.request_id AND newer.sequence_no>q.sequence_no)
                AND NOT EXISTS (SELECT 1 FROM {$p}quotes ordered WHERE ordered.request_id=q.request_id AND (ordered.order_id>0 OR ordered.source_order_id>0))
                ORDER BY q.id LIMIT 100", $after));
            foreach ($ids as $id) {
                try {
                    self::sendDue((int) $id, (int) $cfg['days']);
                } catch (\Throwable $error) {
                    error_log('LibreRFQ: reminder check failed for quote ' . (int) $id);
                }
                $after = (int) $id;
            }
        } while (count($ids) === 100);
    }
}

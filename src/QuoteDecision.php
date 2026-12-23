<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class QuoteDecision
{
    public static function register(): void
    {
        add_action('admin_post_librerfq_decision', [self::class, 'handle']);
        add_action('admin_post_nopriv_librerfq_decision', [self::class, 'handle']);
    }

    private static function token(array $quote): string
    {
        $s = $quote['snapshot'];
        return hash_hmac('sha256', wp_json_encode([(int) $quote['id'], $quote['reference'], strtolower($s['contact']['email']), $s['terms']['valid_until']]), wp_salt('auth'));
    }

    public static function url(array $quote): string
    {
        return add_query_arg(['action' => 'librerfq_decision', 'quote' => $quote['reference'], 'token' => self::token($quote)], admin_url('admin-post.php'));
    }

    private static function authorized(int $id, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }
        $quote = Quotes::find($id);
        if (!$quote || $quote['status'] !== 'final' || !hash_equals(self::token($quote), $token)) {
            return null;
        }
        $request = Requests::find((int) $quote['request_id']);
        if (!$request || strcasecmp($request['snapshot']['contact']['email'], $quote['snapshot']['contact']['email']) !== 0 ||
            !CustomerAccount::sentLanguages($id, $quote['snapshot']['contact']['email'])) {
            return null;
        }
        return $quote;
    }

    public static function available(array $quote, array $request): bool
    {
        if (!empty($quote['decision']) || $request['status'] !== 'quoted' || $quote['status'] !== 'final' || !Quotes::ready($quote)) {
            return false;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'librerfq_quotes';
        $latest = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE request_id=%d ORDER BY sequence_no DESC LIMIT 1", $request['id']));
        $ordered = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE request_id=%d AND (order_id>0 OR source_order_id>0) LIMIT 1", $request['id']));
        return $latest === (int) $quote['id'] && !$ordered;
    }

    public static function label(string $decision): string
    {
        return match($decision) {
            'accepted' => __('Accepted', 'librerfq'),
            'declined' => __('Declined', 'librerfq'),
            default => __('Awaiting decision', 'librerfq'),
        };
    }

    /** Serialize with order creation. Repeated submissions never change the recorded decision. */
    public static function decide(int $id, string $token, string $decision): bool
    {
        if (!in_array($decision, ['accepted', 'declined'], true)) {
            throw new \InvalidArgumentException('decision');
        }
        $quote = self::authorized($id, $token);
        if (!$quote) {
            throw new \InvalidArgumentException('authorization');
        }
        global $wpdb;
        $p = $wpdb->prefix . 'librerfq_';
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('transaction');
        }
        try {
            $locked = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}requests WHERE id=%d FOR UPDATE", $quote['request_id']));
            $quote = $locked ? self::authorized($id, $token) : null;
            if (!$quote) {
                throw new \InvalidArgumentException('authorization');
            }
            $request = Requests::find((int) $quote['request_id']);
            if (!empty($quote['decision'])) {
                if ($quote['decision'] !== $decision) {
                    throw new \InvalidArgumentException('decision already recorded');
                }
                $wpdb->query('COMMIT');
                return false;
            }
            if (!self::available($quote, $request)) {
                throw new \InvalidArgumentException('offer unavailable');
            }
            $changed = $wpdb->query($wpdb->prepare("UPDATE {$p}quotes q
                LEFT JOIN {$p}quotes newer ON newer.request_id=q.request_id AND newer.sequence_no>q.sequence_no
                SET q.decision=%s,q.decision_utc=%s WHERE q.id=%d AND q.decision IS NULL AND newer.id IS NULL", $decision, current_time('mysql', true), $id));
            if ($changed !== 1) {
                throw new \RuntimeException('decision update');
            }
            if ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('commit');
            }
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
        try {
            self::notify($request, $quote, $decision);
        } catch (\Throwable $error) {
            error_log('LibreRFQ: decision notification failed / ' . $quote['reference']);
        }
        Integration::notify('librerfq_quote_decided', (int) $request['id'], $id, $decision);
        return true;
    }

    private static function notify(array $request, array $quote, string $decision): void
    {
        global $wpdb;
        $s = $quote['snapshot'];
        $customer = $s['contact']['email'];
        $shop = get_option('librerfq_shop_email') ?: get_option('admin_email');
        foreach (['customer' => $customer, 'shop' => $shop] as $role => $recipient) {
            $locale = $role === 'customer' ? $s['locale'] : (get_option('WPLANG') ?: 'en_US');
            $label = I18n::withLocale($locale, static fn () => self::label($decision));
            [$subject,$body] = MailTemplates::render('decision_' . $role, $locale, [
                'name' => trim(($s['contact']['first_name'] ?? '') . ' ' . ($s['contact']['last_name'] ?? '')),
                'reference' => $quote['reference'], 'shop' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), 'decision' => $label,
            ]);
            $body .= "\n\n" . $quote['reference'] . ' · ' . $label;
            $ok = false;
            try {
                if (is_email($recipient)) {
                    $ok = (bool) wp_mail($recipient, $subject, $body, ['Content-Type: text/plain; charset=UTF-8']);
                }
            } catch (\Throwable $error) {
            }
            $wpdb->insert($wpdb->prefix . 'librerfq_messages', ['request_id' => $request['id'], 'quote_id' => $quote['id'], 'created_utc' => current_time('mysql', true),
                'recipient' => $recipient, 'kind' => 'decision_' . $role, 'success' => (int) $ok]);
        }
    }

    public static function handle(): void
    {
        $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
        $input = $post ? $_POST : $_GET;
        $reference = is_string($input['quote'] ?? null) ? wp_unslash($input['quote']) : '';
        if (!preg_match('~^[A-Za-z0-9_/-]{1,128}$~D', $reference)) {
            wp_die('403', '', 403);
        }
        global $wpdb;
        $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}librerfq_quotes WHERE reference=%s", $reference));
        $token = is_string($input['token'] ?? null) ? wp_unslash($input['token']) : '';
        $quote = self::authorized($id, $token);
        if (!$quote) {
            wp_die(esc_html(__('This quotation link is unavailable.', 'librerfq')), '', 403);
        }
        $locale = $quote['snapshot']['locale'];
        $error = false;
        if ($post) {
            if (!wp_verify_nonce((string) ($_POST['lrfq_nonce'] ?? ''), 'librerfq_decision_' . $token) || empty($_POST['confirm'])) {
                $error = true;
            } else {
                try {
                    self::decide($id, $token, is_string($_POST['decision'] ?? null) ? $_POST['decision'] : '');
                } catch (\Throwable $failure) {
                    $error = true;
                }
            }
            $quote = self::authorized($id, $token);
            if (!$quote) {
                wp_die('403', '', 403);
            }
        }
        I18n::withLocale($locale, static function () use ($quote, $token, $error) {
            self::page($quote, $token, $error);
        });
        exit;
    }

    private static function page(array $quote, string $token, bool $error): void
    {
        $s = $quote['snapshot'];
        $request = Requests::find((int) $quote['request_id']);
        $available = self::available($quote, $request);
        nocache_headers();
        header('Content-Type: text/html; charset=UTF-8');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        header("X-Content-Type-Options: nosniff");
        $title = __('Quotation decision', 'librerfq');
        ?>
        <!doctype html><html lang="<?= esc_attr(str_replace('_', '-', $s['locale'])) ?>"><head>
        <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
        <title><?= esc_html($title) ?></title>
        <style>body{font:16px/1.6 system-ui,sans-serif;background:#f6f7f7;color:#1d2327;margin:0;padding:24px}main{max-width:650px;margin:6vh auto;background:white;border:1px solid #dcdcde;border-radius:8px;padding:clamp(18px,4vw,36px)}h1{font-size:clamp(22px,4vw,30px)}button{font:inherit;padding:.75em 1.1em;background:#1d2327;color:white;border:0;border-radius:4px;cursor:pointer}button[value=declined]{color:#1d2327;background:white;border:1px solid #777}.actions{display:flex;flex-wrap:wrap;gap:12px}label{display:block;margin:20px 0}input{margin-right:8px}</style>
        </head><body><main>
        <p><?= esc_html(get_bloginfo('name')) ?></p><h1><?= esc_html($title) ?></h1>
        <p><strong><?= esc_html($quote['reference']) ?></strong></p>
        <p><?= esc_html(__('Gross', 'librerfq')) ?>: <?= wp_kses_post(wc_price(QuotePdf::totals($s)['gross'], ['currency' => $s['currency'], 'decimals' => QuotePdf::precision($s['terms'])])) ?></p>
        <p><?= esc_html(__('Valid until', 'librerfq') . ': ' . $s['terms']['valid_until']) ?></p>
        <?php if ($error): ?><p role="alert"><?= esc_html(__('The decision could not be recorded. Reload and check the offer status.', 'librerfq')) ?></p><?php endif; ?>
        <?php if (!empty($quote['decision'])): ?><h2><?= esc_html(self::label($quote['decision'])) ?></h2>
        <p><?= esc_html(__('Your decision has been recorded.', 'librerfq')) ?></p>
        <?php elseif ($available): ?>
        <p><?= esc_html(__('Review the PDF offer you received before making your decision.', 'librerfq')) ?></p>
        <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
        <?php wp_nonce_field('librerfq_decision_' . $token, 'lrfq_nonce', false); ?>
        <input type="hidden" name="action" value="librerfq_decision"><input type="hidden" name="quote" value="<?= esc_attr($quote['reference']) ?>"><input type="hidden" name="token" value="<?= esc_attr($token) ?>">
        <label><input type="checkbox" name="confirm" required value="1"><?= esc_html(__('I confirm my decision on this quotation.', 'librerfq')) ?></label>
        <div class="actions"><button name="decision" value="accepted"><?= esc_html(__('Accept quotation', 'librerfq')) ?></button><button name="decision" value="declined"><?= esc_html(__('Decline quotation', 'librerfq')) ?></button></div>
        </form>
        <?php else: ?><p><?= esc_html(__('This quotation is no longer available for a decision.', 'librerfq')) ?></p><?php endif; ?>
        </main></body></html>
        <?php
    }
}

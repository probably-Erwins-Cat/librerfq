<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class Communication
{
    public static function register(): void
    {
        add_action('admin_post_librerfq_communicate', [self::class, 'handle']);
    }

    public static function send(array $request, ?array $quote = null, array $languages = ['de', 'en']): bool
    {
        global $wpdb;
        if ($quote && ($quote['status'] !== 'final' || (int) $quote['request_id'] !== (int) $request['id'])) {
            throw new \InvalidArgumentException('Invalid quote');
        }
        if ($quote && empty($quote['issued_pdf_de']) && !Quotes::ready($quote)) {
            throw new \InvalidArgumentException('Incomplete offer');
        }
        $languages = array_values(array_intersect($quote ? QuoteArchive::languages($quote) : [], $languages));
        if ($quote && !$languages) {
            throw new \InvalidArgumentException('Select a language');
        }
        $snapshot = $quote ? $quote['snapshot'] : $request['snapshot'];
        $recipient = $snapshot['contact']['email'];
        if (!is_email($recipient)) {
            throw new \InvalidArgumentException('Invalid recipient');
        }

        $number = $quote ? $quote['reference'] : $request['number'];
        $kind = $quote ? (array_diff($languages, ['de', 'en']) ? 'quote_languages' : 'quote_' . implode('_', $languages)) : 'status';
        $statuses = I18n::withLocale($snapshot['locale'], static fn () => [
            'received' => __('Received', 'librerfq'), 'review' => __('In review', 'librerfq'),
            'quoted' => __('Quote sent', 'librerfq'), 'closed' => __('Closed', 'librerfq'),
        ]);
        [$subject,$body] = MailTemplates::render($quote ? 'quote' : 'status', $snapshot['locale'], [
            'reference' => $number,
            'name' => trim(($snapshot['contact']['first_name'] ?? '') . ' ' . ($snapshot['contact']['last_name'] ?? '')),
            'shop' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            'status' => $statuses[$request['status']] ?? $request['status'],
        ]);
        $body .= "\n\n" . $number;
        if ($quote && empty($quote['decision']) && strcasecmp($recipient, $request['snapshot']['contact']['email']) === 0 && in_array($request['status'], ['received', 'review', 'quoted'], true) &&
            Quotes::ready($quote) && (int) (Quotes::latest((int) $request['id'])['id'] ?? 0) === (int) $quote['id']) {
            $body .= "\n\n" . I18n::withLocale($snapshot['locale'], static fn () => __('Accept or decline the quotation online:', 'librerfq')) . "\n" . QuoteDecision::url($quote);
        }
        $reply = get_option('librerfq_shop_email') ?: get_option('admin_email');
        $headers = ['Content-Type: text/plain; charset=UTF-8'];
        if (is_email($reply)) {
            $headers[] = 'Reply-To: ' . $reply;
        }
        $directory = null;
        $attachments = [];
        $success = false;
        try {
            if ($quote) {
                $files = QuoteArchive::prepare($quote, $languages);
                if (array_diff($languages, array_keys($files))) {
                    throw new \RuntimeException('Requested language archive is unavailable');
                }
                $base = get_temp_dir();
                if (!is_dir($base) || !is_writable($base)) {
                    $base = getenv('TEMP') ?: sys_get_temp_dir();
                }
                if (!is_dir($base) || !is_writable($base)) {
                    throw new \RuntimeException('Temporary directory unavailable');
                }
                $directory = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'librerfq-' . bin2hex(random_bytes(16));
                if (!mkdir($directory, 0700)) {
                    throw new \RuntimeException('Temporary directory failed');
                }
                foreach ($files as $lang => $bytes) {
                    if (!in_array($lang, $languages, true)) {
                        continue;
                    }
                    $file = $directory . DIRECTORY_SEPARATOR . sanitize_file_name($number) . '-' . $lang . '.pdf';
                    $attachments[] = $file;
                    if (file_put_contents($file, $bytes) !== strlen($bytes)) {
                        throw new \RuntimeException('Temporary PDF failed');
                    }
                }
            }
            $success = (bool) wp_mail($recipient, $subject, $body, $headers, $attachments);
        } catch (\Throwable $error) {
            $success = false;
        } finally {
            foreach ($attachments as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if ($directory && is_dir($directory)) {
                rmdir($directory);
            }
        }
        $wpdb->insert($wpdb->prefix . 'librerfq_messages', [
            'request_id' => $request['id'], 'quote_id' => $quote['id'] ?? 0, 'created_utc' => current_time('mysql', true),
            'recipient' => $recipient, 'kind' => $kind, 'languages' => $quote ? wp_json_encode($languages) : null, 'success' => (int) $success,
        ]);
        if ($success && $quote && (int) (Quotes::latest((int) $request['id'])['id'] ?? 0) === (int) $quote['id']) {
            $table = $wpdb->prefix . 'librerfq_requests';
            $wpdb->query($wpdb->prepare("UPDATE {$table} SET status='quoted',revision=revision+1 WHERE id=%d AND status IN ('received','review')", $request['id']));
        }
        Integration::notify('librerfq_message_sent', (int) $request['id'], (int) ($quote['id'] ?? 0), $kind, $success);
        return $success;
    }

    public static function handle(): void
    {
        if (!current_user_can('manage_woocommerce') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('403', '', 403);
        }
        $id = absint($_POST['request_id'] ?? 0);
        check_admin_referer('librerfq_communicate_' . $id);
        $request = Requests::find($id);
        $mode = $_POST['mode'] ?? '';
        $quote = $mode === 'quote' ? Quotes::find(absint($_POST['quote_id'] ?? 0)) : null;
        if (!$request || !isset($_POST['confirm']) || !in_array($mode, ['quote', 'status'], true) || ($mode === 'quote' && !$quote)) {
            wp_die('400', '', 400);
        }
        $languages = is_array($_POST['languages'] ?? null) ? array_filter(wp_unslash($_POST['languages']), 'is_string') : [];
        try {
            $ok = self::send($request, $quote, $languages);
        } catch (\InvalidArgumentException $error) {
            wp_die('400', '', 400);
        }
        wp_safe_redirect(add_query_arg(['page' => 'librerfq-requests', 'request' => $id, 'result' => $ok ? 'sent' : 'failed'], admin_url('admin.php')), 303);
        exit;
    }
}

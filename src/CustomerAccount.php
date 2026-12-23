<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class CustomerAccount
{
    private const ENDPOINT = 'librerfq-quotes';

    public static function register(): void
    {
        add_filter('woocommerce_get_query_vars', static function ($vars) {
            $vars[self::ENDPOINT] = self::ENDPOINT;
            return $vars;
        });
        add_filter('woocommerce_account_menu_items', static function ($items) {
            $logout = $items['customer-logout'] ?? null;
            unset($items['customer-logout']);
            $items[self::ENDPOINT] = __('My quotations', 'librerfq');
            if ($logout !== null) {
                $items['customer-logout'] = $logout;
            }
            return $items;
        });
        add_action('woocommerce_account_' . self::ENDPOINT . '_endpoint', [self::class, 'page']);
        add_action('init', static function () {
            if (function_exists('WC') && !get_option('librerfq_account_rewrite')) {
                flush_rewrite_rules(false);
                update_option('librerfq_account_rewrite', true, false);
            }
        }, 99);
        add_action('admin_post_librerfq_customer_pdf', [self::class, 'download']);
        add_action('admin_post_librerfq_account_link', [self::class, 'link']);
    }

    public static function currentOwner(string $email): int
    {
        $user = wp_get_current_user();
        return $user->exists() && strcasecmp($user->user_email, $email) === 0 ? (int) $user->ID : 0;
    }

    public static function owns(array $request): bool
    {
        return (int) ($request['customer_id'] ?? 0) > 0 &&
            self::currentOwner($request['snapshot']['contact']['email'] ?? '') === (int) $request['customer_id'];
    }

    /** Only languages actually sent to this address are visible in the account. */
    public static function sentLanguages(int $quoteId, string $email): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT kind,languages FROM {$wpdb->prefix}librerfq_messages WHERE quote_id=%d AND LOWER(recipient)=%s AND success=1 AND kind IN ('quote_de','quote_en','quote_de_en','quote_en_de','quote_languages')", $quoteId, strtolower($email)), ARRAY_A);
        $languages = [];
        foreach ($rows as $row) {
            $stored = json_decode($row['languages'] ?? 'null', true);
            $languages = array_merge($languages, is_array($stored) ? $stored : explode('_', substr($row['kind'], 6)));
        }
        return array_values(array_unique(array_filter($languages, static fn ($lang) => is_string($lang) && preg_match('/^[a-z]{2,3}(?:_[a-z0-9]+)*$/D', $lang))));
    }

    public static function allowedQuote(int $id, string $lang): ?array
    {
        if (!preg_match('/^[a-z]{2,3}(?:_[a-z0-9]+)*$/D', $lang) || !is_user_logged_in()) {
            return null;
        }
        $quote = Quotes::find($id);
        if (!$quote || $quote['status'] !== 'final') {
            return null;
        }
        $request = Requests::find((int) $quote['request_id']);
        if (!$request || !self::owns($request)) {
            return null;
        }
        $email = $quote['snapshot']['contact']['email'] ?? '';
        if (self::currentOwner($email) !== (int) $request['customer_id'] ||
            !in_array($lang, self::sentLanguages($id, $email), true) || empty(QuoteArchive::encoded($quote)[$lang])) {
            return null;
        }
        return $quote;
    }

    public static function download(): void
    {
        $id = absint($_GET['quote'] ?? 0);
        $lang = sanitize_key($_GET['lang'] ?? '');
        check_admin_referer('librerfq_customer_pdf_' . $id . '_' . $lang);
        $quote = self::allowedQuote($id, $lang);
        if (!$quote) {
            wp_die('403', '', 403);
        }
        $pdf = base64_decode(QuoteArchive::encoded($quote)[$lang], true);
        if (!$pdf || !str_starts_with($pdf, '%PDF-')) {
            wp_die('404', '', 404);
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($quote['reference']) . '-' . $lang . '.pdf"');
        header('X-Content-Type-Options: nosniff');
        echo $pdf;
        exit;
    }

    public static function page(): void
    {
        if (!is_user_logged_in()) {
            return;
        }
        global $wpdb;
        $user = wp_get_current_user();
        $page = max(1, absint($_GET['lrfq_page'] ?? 1));
        $offset = ($page - 1) * 20;
        $rows = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$wpdb->prefix}librerfq_requests WHERE customer_id=%d ORDER BY id DESC LIMIT 21 OFFSET %d", $user->ID, $offset));
        echo '<h2>' . esc_html(__('My quotations', 'librerfq')) . '</h2>';
        $found = false;
        foreach (array_slice($rows, 0, 20) as $id) {
            $request = Requests::find((int) $id);
            if (!$request || !self::owns($request)) {
                continue;
            }
            $found = true;
            $status = ['received' => _x('Received', "CustomerAccount", 'librerfq'), 'review' => __('In review', 'librerfq'), 'quoted' => __('Quote sent', 'librerfq'), 'closed' => __('Closed', 'librerfq')];
            echo '<h3>' . esc_html($request['number']) . '</h3><p>' . esc_html($status[$request['status']] ?? $request['status']) . '</p>';
            $quotes = $wpdb->get_results($wpdb->prepare("SELECT id,reference,snapshot,status,decision,decision_utc,order_id,source_order_id FROM {$wpdb->prefix}librerfq_quotes WHERE request_id=%d AND status='final' AND issued_pdf_de IS NOT NULL AND issued_pdf_en IS NOT NULL ORDER BY sequence_no DESC", $id), ARRAY_A);
            $older = false;
            foreach ($quotes as $quote) {
                $snapshot = json_decode($quote['snapshot'], true);
                if (strcasecmp($snapshot['contact']['email'] ?? '', $user->user_email) !== 0) {
                    continue;
                }
                $langs = self::sentLanguages((int) $quote['id'], $user->user_email);
                if (!$langs) {
                    continue;
                }
                $date = $snapshot['terms']['valid_until'] ?? '';
                $expired = $date !== '' && $date < current_datetime()->format('Y-m-d');
                echo '<p><strong>' . esc_html($quote['reference']) . '</strong> · ' . esc_html(html_entity_decode(wp_strip_all_tags(wc_price(QuotePdf::totals($snapshot)['gross'], ['currency' => $snapshot['currency']])), ENT_QUOTES, 'UTF-8')) . ' · ' . esc_html(__('Valid until', 'librerfq') . ' ' . $date);
                if ($quote['order_id'] || $quote['source_order_id']) {
                    echo ' · ' . esc_html(__('Order created', 'librerfq'));
                } elseif ($older) {
                    echo ' · ' . esc_html(__('Earlier revision', 'librerfq'));
                } elseif ($expired) {
                    echo ' · ' . esc_html(__('Expired', 'librerfq'));
                }
                if (!empty($quote['decision'])) {
                    echo ' · ' . esc_html(QuoteDecision::label($quote['decision']));
                }
                $older = true;
                echo '<br>';
                foreach ($langs as $lang) {
                    $url = wp_nonce_url(add_query_arg(['action' => 'librerfq_customer_pdf', 'quote' => $quote['id'], 'lang' => $lang], admin_url('admin-post.php')), 'librerfq_customer_pdf_' . $quote['id'] . '_' . $lang);
                    echo '<a class="button" href="' . esc_url($url) . '">' . esc_html(strtoupper($lang) . ' · PDF') . '</a> ';
                }
                $quote['snapshot'] = $snapshot;
                if (QuoteDecision::available($quote, $request)) {
                    echo '<a class="button" href="' . esc_url(QuoteDecision::url($quote)) . '">' . esc_html(__('Accept or decline', 'librerfq')) . '</a>';
                }
                echo '</p>';
            }
        }
        if (!$found) {
            echo '<p>' . esc_html(__('No linked requests found.', 'librerfq')) . '</p>';
        }
        $url = wc_get_account_endpoint_url(self::ENDPOINT);
        if ($page > 1) {
            echo '<a class="button" href="' . esc_url(add_query_arg('lrfq_page', $page - 1, $url)) . '">' . esc_html(__('Previous', 'librerfq')) . '</a> ';
        }
        if (count($rows) > 20) {
            echo '<a class="button" href="' . esc_url(add_query_arg('lrfq_page', $page + 1, $url)) . '">' . esc_html(__('Next', 'librerfq')) . '</a>';
        }
    }

    public static function link(): void
    {
        if (!current_user_can('manage_woocommerce') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('403', '', 403);
        }
        $id = absint($_POST['request_id'] ?? 0);
        check_admin_referer('librerfq_account_link_' . $id);
        $request = Requests::find($id);
        if (!$request) {
            wp_die('404', '', 404);
        }
        $owner = 0;
        if (($_POST['operation'] ?? '') === 'link') {
            $user = get_user_by('email', $request['snapshot']['contact']['email']);
            if (!$user || !isset($_POST['verified'])) {
                wp_die('400', '', 400);
            }
            $owner = (int) $user->ID;
        }
        global $wpdb;
        $updated = $wpdb->update($wpdb->prefix . 'librerfq_requests', ['customer_id' => $owner], ['id' => $id, 'revision' => (int) $request['revision']]);
        if ($updated === false) {
            wp_die('500', '', 500);
        }
        wp_safe_redirect(add_query_arg(['page' => 'librerfq-requests', 'request' => $id], admin_url('admin.php')));
        exit;
    }
}

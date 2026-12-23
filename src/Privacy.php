<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class Privacy
{
    private const PAGE_SIZE = 20;

    public static function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', static function ($exporters) {
            $exporters['librerfq'] = ['exporter_friendly_name' => 'LibreRFQ', 'callback' => [self::class, 'export']];
            return $exporters;
        });
        add_filter('wp_privacy_personal_data_erasers', static function ($erasers) {
            $erasers['librerfq'] = ['eraser_friendly_name' => 'LibreRFQ', 'callback' => [self::class, 'erase']];
            return $erasers;
        });
        add_action('admin_init', static function () {
            if (function_exists('wp_add_privacy_policy_content')) {
                wp_add_privacy_policy_content(
                    'LibreRFQ',
                    '<p>' . esc_html__('Quote requests store contact and address data, requested products, messages, quote documents and communication records. The data is used to prepare and process quotations. Short-lived hashed identifiers limit automated submissions. Quote and order records may require separate retention review.', 'librerfq') . '</p>'
                );
            }
        });
    }

    private static function ids(string $email, int $after = 0, int $offset = 0): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'librerfq_';
        $query = $wpdb->prepare(
            "SELECT DISTINCT id FROM (
            SELECT id FROM {$p}requests WHERE LOWER(JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.contact.email')))=%s
            UNION SELECT request_id AS id FROM {$p}quotes WHERE LOWER(JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.contact.email')))=%s
            UNION SELECT request_id AS id FROM {$p}requests_history WHERE LOWER(JSON_UNQUOTE(JSON_EXTRACT(previous,'$.snapshot.contact.email')))=%s
            UNION SELECT request_id AS id FROM {$p}messages WHERE LOWER(recipient)=%s
        ) matches WHERE id>%d ORDER BY id LIMIT %d OFFSET %d",
            strtolower($email),
            strtolower($email),
            strtolower($email),
            strtolower($email),
            $after,
            self::PAGE_SIZE,
            $offset
        );
        $ids = $wpdb->get_col($query);
        if ($wpdb->last_error) {
            throw new \RuntimeException('Privacy lookup failed');
        }
        return array_map('intval', $ids);
    }

    private static function matches(array $snapshot, string $email): bool
    {
        return strcasecmp((string) ($snapshot['contact']['email'] ?? ''), $email) === 0;
    }

    public static function export(string $email, int $page = 1): array
    {
        global $wpdb;
        $page = max(1, $page);
        $ids = self::ids($email, 0, ($page - 1) * self::PAGE_SIZE);
        $data = [];
        foreach ($ids as $id) {
            $r = Requests::find($id);
            if (!$r) {
                continue;
            }
            $values = [];
            if (self::matches($r['snapshot'], $email)) {
                $values[] = ['name' => __('Request', 'librerfq'), 'value' => $r['number']];
                $values[] = ['name' => __('Request data', 'librerfq'), 'value' => wp_json_encode($r['snapshot'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
                $values[] = ['name' => __('Status', 'librerfq'), 'value' => $r['status']];
            }
            $quotes = $wpdb->get_results($wpdb->prepare("SELECT reference,snapshot,created_utc,decision,decision_utc FROM {$wpdb->prefix}librerfq_quotes WHERE request_id=%d", $id), ARRAY_A);
            foreach ($quotes as $quote) {
                $s = json_decode($quote['snapshot'], true);
                if (is_array($s) && self::matches($s, $email)) {
                    $values[] = ['name' => __('Quotation', 'librerfq') . ' ' . $quote['reference'], 'value' => wp_json_encode($s, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
                    if (!empty($quote['decision'])) {
                        $values[] = ['name' => __('Quotation decision', 'librerfq') . ' ' . $quote['reference'], 'value' => QuoteDecision::label($quote['decision']) . ' · ' . $quote['decision_utc']];
                    }
                }
            }
            $history = $wpdb->get_results($wpdb->prepare("SELECT saved_utc,previous FROM {$wpdb->prefix}librerfq_requests_history WHERE request_id=%d ORDER BY revision", $id), ARRAY_A);
            foreach ($history as $entry) {
                $s = json_decode($entry['previous'], true)['snapshot'] ?? [];
                if (self::matches($s, $email)) {
                    $values[] = ['name' => __('Previous request data', 'librerfq') . ' ' . $entry['saved_utc'], 'value' => wp_json_encode($s, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
                }
            }
            $messages = $wpdb->get_results($wpdb->prepare("SELECT created_utc,kind,success FROM {$wpdb->prefix}librerfq_messages WHERE request_id=%d AND LOWER(recipient)=%s", $id, strtolower($email)), ARRAY_A);
            foreach ($messages as $m) {
                $values[] = ['name' => __('Communication', 'librerfq') . ' ' . $m['created_utc'], 'value' => $m['kind'] . ' / ' . ($m['success'] ? __('Submitted', 'librerfq') : __('Failed', 'librerfq'))];
            }
            if ($values) {
                $data[] = ['group_id' => 'librerfq', 'group_label' => 'LibreRFQ', 'item_id' => 'librerfq-' . $id, 'data' => $values];
            }
        }
        return ['data' => $data, 'done' => count($ids) < self::PAGE_SIZE];
    }

    private static function eraseRequest(int $id, string $email): bool
    {
        global $wpdb;
        $p = $wpdb->prefix . 'librerfq_';
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('Privacy transaction failed');
        }
        try {
            $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}requests WHERE id=%d FOR UPDATE", $id));
            $r = Requests::find($id);
            $protected = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}quotes WHERE request_id=%d AND (status='final' OR order_id>0 OR source_order_id>0)", $id));
            $history = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}requests_history WHERE request_id=%d", $id));
            if (!$r || !self::matches($r['snapshot'], $email) || $protected || $history || !in_array($r['status'], ['received', 'review'], true)) {
                $wpdb->query('ROLLBACK');
                return false;
            }
            foreach (['messages', 'quotes', 'requests_history'] as $table) {
                if ($wpdb->delete($p . $table, ['request_id' => $id]) === false) {
                    throw new \RuntimeException('Privacy deletion failed');
                }
            }
            if ($wpdb->delete($p . 'requests', ['id' => $id]) !== 1) {
                throw new \RuntimeException('Request deletion failed');
            }
            if ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('Privacy commit failed');
            }
            return true;
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }

    public static function erase(string $email, int $page = 1): array
    {
        $key = 'lrfq_erase_' . hash_hmac('sha256', strtolower($email), wp_salt('nonce'));
        $after = $page <= 1 ? 0 : (int) get_transient($key);
        $ids = self::ids($email, $after);
        $removed = $retained = false;
        foreach ($ids as $id) {
            if (self::eraseRequest($id, $email)) {
                $removed = true;
            } else {
                $retained = true;
            }
        }
        $done = count($ids) < self::PAGE_SIZE;
        if ($done) {
            delete_transient($key);
        } else {
            set_transient($key, max($ids), HOUR_IN_SECONDS);
        }
        return ['items_removed' => $removed, 'items_retained' => $retained, 'messages' => $retained ?
            [__('Some LibreRFQ records involve a finalized quote, an order, a corrected request or a different contact. Review them individually before deletion.', 'librerfq')] : [],
            'done' => $done];
    }
}

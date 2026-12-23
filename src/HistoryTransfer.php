<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class HistoryTransfer
{
    public static function export(int $id): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'librerfq_';
        $result = [];
        $rows = $wpdb->get_results($wpdb->prepare("SELECT saved_utc,previous FROM {$p}requests_history WHERE request_id=%d ORDER BY saved_utc,revision", $id), ARRAY_A);
        if ($wpdb->last_error) {
            throw new \RuntimeException('Correction export failed');
        }
        foreach ($rows as $row) {
            $result['corrections'][] = ['saved_utc' => $row['saved_utc'], 'previous' => json_decode($row['previous'], true, 64, JSON_THROW_ON_ERROR)];
        }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT m.created_utc,m.recipient,m.kind,m.success,m.languages,q.reference AS quote_reference FROM {$p}messages m LEFT JOIN {$p}quotes q ON q.id=m.quote_id WHERE m.request_id=%d ORDER BY m.created_utc,m.id", $id), ARRAY_A);
        if ($wpdb->last_error) {
            throw new \RuntimeException('Communication export failed');
        }
        foreach ($rows as $row) {
            $row['success'] = (int) $row['success'];
            $row['languages'] = json_decode($row['languages'] ?? 'null', true);
            $result['communication'][] = $row;
        }
        return $result;
    }

    private static function date(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
        return $date && $date->format('Y-m-d H:i:s') === $value;
    }

    public static function validate(array $record, callable $validatePrevious): void
    {
        foreach (['corrections', 'communication'] as $kind) {
            $rows = $record[$kind] ?? [];
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new \InvalidArgumentException(__('Invalid history', 'librerfq'));
            }
        }
        foreach ($record['corrections'] ?? [] as $entry) {
            $previous = $entry['previous'] ?? null;
            if (!is_array($entry) || !self::date($entry['saved_utc'] ?? null) || !is_array($previous) ||
                array_key_exists('corrections', $previous) || array_key_exists('communication', $previous) ||
                ($previous['request_id'] ?? null) !== $record['request_id'] || ($previous['created_utc'] ?? null) !== $record['created_utc'] ||
                ($previous['quote_revisions'] ?? null) !== []) {
                throw new \InvalidArgumentException(__('Invalid correction history', 'librerfq'));
            }
            $validatePrevious($previous);
        }
        $references = array_column($record['quote_revisions'], 'reference');
        foreach ($record['communication'] ?? [] as $entry) {
            if (!is_array($entry) || !self::date($entry['created_utc'] ?? null) || !is_string($entry['recipient'] ?? null) || !is_email($entry['recipient']) ||
                !is_string($entry['kind'] ?? null) || !preg_match('/^[a-z0-9_]{1,24}$/D', $entry['kind']) || !in_array($entry['success'] ?? null, [0, 1], true) ||
                (isset($entry['quote_reference']) && !in_array($entry['quote_reference'], $references, true))) {
                throw new \InvalidArgumentException(__('Invalid communication history', 'librerfq'));
            }
            if (isset($entry['languages'])) {
                if (!is_array($entry['languages']) || !array_is_list($entry['languages'])) {
                    throw new \InvalidArgumentException(__('Invalid communication language', 'librerfq'));
                }
                foreach ($entry['languages'] as $lang) {
                    if (!is_string($lang) || !preg_match('/^[a-z]{2,3}(?:_[a-z0-9]+)*$/D', $lang)) {
                        throw new \InvalidArgumentException(__('Invalid communication language', 'librerfq'));
                    }
                }
            }
        }
    }

    public static function restore(int $id, array $record): void
    {
        if (empty($record['corrections']) && empty($record['communication'])) {
            return;
        }
        global $wpdb;
        $p = $wpdb->prefix . 'librerfq_';
        $existing = self::export($id);
        $fingerprint = static fn (array $entry) => hash('sha256', wp_json_encode(Transfer::canonical($entry)));
        $revision = (int) $wpdb->get_var($wpdb->prepare("SELECT revision FROM {$p}requests WHERE id=%d", $id));
        $corrections = array_count_values(array_map($fingerprint, $existing['corrections'] ?? []));
        foreach ($record['corrections'] ?? [] as $entry) {
            $hash = $fingerprint($entry);
            if (!empty($corrections[$hash])) {
                --$corrections[$hash];
                continue;
            }
            if ($wpdb->insert($p . 'requests_history', ['request_id' => $id, 'revision' => $revision++, 'saved_utc' => $entry['saved_utc'], 'user_id' => 0, 'previous' => wp_json_encode($entry['previous'])]) !== 1) {
                throw new \RuntimeException('Correction import failed');
            }
        }
        if ($wpdb->update($p . 'requests', ['revision' => $revision], ['id' => $id]) === false) {
            throw new \RuntimeException('History revision update failed');
        }
        $messages = array_count_values(array_map($fingerprint, $existing['communication'] ?? []));
        foreach ($record['communication'] ?? [] as $entry) {
            $hash = $fingerprint($entry);
            if (!empty($messages[$hash])) {
                --$messages[$hash];
                continue;
            }
            $quoteId = empty($entry['quote_reference']) ? 0 : (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}quotes WHERE request_id=%d AND reference=%s", $id, $entry['quote_reference']));
            $row = array_intersect_key($entry, array_flip(['created_utc', 'recipient', 'kind', 'success']));
            $row['request_id'] = $id;
            $row['quote_id'] = $quoteId;
            $row['languages'] = isset($entry['languages']) ? wp_json_encode($entry['languages']) : null;
            if ($wpdb->insert($p . 'messages', $row) !== 1) {
                throw new \RuntimeException('Communication import failed');
            }
            if ($entry['kind'] === 'reminder' && $quoteId) {
                $wpdb->query($wpdb->prepare("UPDATE {$p}quotes SET reminder_attempted_utc=COALESCE(reminder_attempted_utc,%s) WHERE id=%d", $entry['created_utc'], $quoteId));
            }
        }
    }
}

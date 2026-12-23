<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class QuoteArchive
{
    public static function encoded(array $quote): array
    {
        $files = [];
        foreach (['de', 'en'] as $lang) {
            if (!empty($quote['issued_pdf_' . $lang])) {
                $files[$lang] = $quote['issued_pdf_' . $lang];
            }
        }
        $extra = json_decode($quote['issued_pdf_extra'] ?? '{}', true);
        return $files + (is_array($extra) ? $extra : []);
    }

    public static function languages(array $quote): array
    {
        $archived = self::encoded($quote);
        return $archived ? array_keys($archived) : array_keys(I18n::languages());
    }

    public static function prepare(array $quote, array $selectedLanguages = []): array
    {
        global $wpdb;
        $id = (int) $quote['id'];
        $table = $wpdb->prefix . 'librerfq_quotes';
        if (!self::encoded($quote)) {
            $files = [];
            $languages = array_unique(array_merge(['de', 'en'], array_intersect(self::languages($quote), $selectedLanguages)));
            foreach ($languages as $lang) {
                $files[$lang] = base64_encode(QuotePdf::render($quote, $lang));
            }
            $extra = array_diff_key($files, ['de' => true, 'en' => true]);
            $ok = $wpdb->query($wpdb->prepare("UPDATE {$table} SET issued_pdf_de=%s,issued_pdf_en=%s,issued_pdf_extra=%s WHERE id=%d AND issued_pdf_de IS NULL AND issued_pdf_en IS NULL AND status='final'", $files['de'], $files['en'], wp_json_encode($extra), $id));
            if ($ok === false) {
                throw new \RuntimeException('Archive error');
            }
        }
        $stored = Quotes::find($id);
        $files = [];
        foreach (self::encoded($stored) as $lang => $encoded) {
            $pdf = base64_decode((string) $encoded, true);
            if (!$pdf || !str_starts_with($pdf, '%PDF-')) {
                throw new \RuntimeException('Missing PDF');
            }
            $files[$lang] = $pdf;
        }
        if (!isset($files['de'],$files['en'])) {
            throw new \RuntimeException('Incomplete PDF archive');
        }
        return $files;
    }
}

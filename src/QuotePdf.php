<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class QuotePdf
{
    public static function register(): void
    {
        add_action('admin_post_librerfq_pdf', [self::class, 'handle']);
        add_action('admin_post_librerfq_layout_preview', [self::class, 'layoutPreview']);
    }

    private static function encode(string $text): string
    {
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8');
        if (preg_match('/[\p{Arabic}\p{Hebrew}\p{Devanagari}\p{Bengali}\p{Thai}]/u', $text)) {
            throw new \RuntimeException('PDF script requires text shaping');
        }
        return $text;
    }

    public static function lineAmounts(array $item, array $terms): array
    {
        $precision = self::precision($terms);
        $net = round((float) $item['quantity'] * (float) $item['unit_price'] * (1 - (float) $item['discount_percent'] / 100) * (1 - (float) $terms['discount_percent'] / 100), $precision);
        $tax = round($net * (float) ($item['tax_percent'] ?? 19) / 100, $precision);
        return ['net' => $net, 'tax' => $tax, 'gross' => round($net + $tax, $precision)];
    }

    public static function precision(array $terms): int
    {
        return max(0, min(6, (int) ($terms['decimals'] ?? 2)));
    }

    public static function totals(array $data): array
    {
        $net = 0;
        $tax = 0;
        foreach ($data['items'] as $item) {
            $amount = self::lineAmounts($item, $data['terms']);
            $net += $amount['net'];
            $tax += $amount['tax'];
        }
        $precision = self::precision($data['terms']);
        $shipping = round((float) $data['terms']['shipping_cost'], $precision);
        $net += $shipping;
        $tax += round($shipping * (float) ($data['terms']['shipping_tax_percent'] ?? 19) / 100, $precision);
        return ['net' => round($net, $precision), 'tax' => round($tax, $precision), 'gross' => round($net + $tax, $precision)];
    }

    public static function render(array $quote, ?string $lang = null, bool $layoutPreview = false): string
    {
        $lang = I18n::key($lang ?? $quote['snapshot']['locale']);
        return I18n::withLocale($lang, static fn () => self::renderLocalized($quote, $lang, $layoutPreview));
    }

    private static function renderLocalized(array $quote, string $lang, bool $layoutPreview): string
    {
        require_once __DIR__ . '/PdfDocument.php';
        $s = $quote['snapshot'];
        $t = $s['terms'];
        $de = $lang === 'de';
        $layout = PdfSettings::get();
        $color = sscanf($layout['color'], '#%02x%02x%02x');
        $paper = in_array($layout['paper'], ['A4', 'Letter', 'Legal'], true) ? $layout['paper'] : 'A4';
        $pdf = new PdfDocument($paper);
        $margin = (float) $layout['margin'];
        $pdf->SetMargins($margin, $margin, $margin);
        $pageWidth = $pdf->GetPageWidth();
        $pageHeight = $pdf->GetPageHeight();
        $contentWidth = $pageWidth - 2 * $margin;
        $right = $pageWidth - $margin;
        $pdf->AliasNbPages();
        $pdf->SetFont('LibreSans', '', (int) $layout['footer_font']);
        $footerText = self::encode($layout['footer_' . $lang] ?? '');
        $footerLines = $pdf->wrap($footerText, $contentWidth - 4);
        $footerHeight = ($footerText !== '' ? count($footerLines) * 5 : 0) + ($layout['page_numbers'] ? 5 : 0) + ($layout['footer_rule'] ? 3 : 0);
        $footerMargin = $margin + $footerHeight + 5;
        $pdf->SetAutoPageBreak(true, $footerMargin);
        $pdf->footerContent = static function ($pdf) use ($layout, $color, $footerLines, $footerText, $footerHeight, $contentWidth, $right, $margin) {
            $pdf->SetXY($margin, -$margin - $footerHeight);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('LibreSans', '', (int) $layout['footer_font']);
            if ($layout['footer_rule']) {
                $pdf->SetDrawColor(...$color);
                $pdf->Line($margin, $pdf->GetY(), $right, $pdf->GetY());
                $pdf->Ln(3);
            }
            if ($footerText !== '') {
                foreach ($footerLines as $text) {
                    $pdf->Cell($contentWidth, 5, $text, 0, 1, $layout['footer_align']);
                }
            }
            if ($layout['page_numbers']) {
                $pdf->Cell($contentWidth, 5, self::encode((__('Page ', 'librerfq')) . $pdf->PageNo() . ' / {nb}'), 0, 1, 'R');
            }
        };
        $pdf->headerContent = static function ($pdf) use ($layout, $color, $lang, $contentWidth, $right, $margin) {
            if ($pdf->PageNo() > 1 && !$layout['header_repeat']) {
                return;
            }
            $extra = $layout['header_' . $lang] ?? '';
            if ($extra !== '') {
                $pdf->SetFont('LibreSans', '', (int) $layout['body_font']);
                $pdf->SetTextColor(0, 0, 0);
                $pdf->MultiCell($contentWidth, 5, self::encode($extra));
                $pdf->SetDrawColor(...$color);
                $pdf->Line($margin, $pdf->GetY() + 1, $right, $pdf->GetY() + 1);
                $pdf->Ln(5);
            }
            if ($pdf->PageNo() > 1) {
                return;
            }
            $companyTop = $pdf->GetY();
            $pdf->SetFont('LibreSans', 'B', 24);
            $pdf->SetTextColor(...$color);
            $logo = PdfSettings::logoPath((int) $layout['logo']);
            $textX = $margin;
            $textWidth = $contentWidth;
            $logoBottom = $companyTop;
            if ($logo) {
                $size = getimagesize($logo);
                $width = min((float) $layout['logo_width'], (float) $layout['logo_height'] * $size[0] / $size[1]);
                $height = $width * $size[1] / $size[0];
                $left = $layout['logo_position'] === 'left';
                $pdf->Image($logo, $left ? $margin : $right - $width, $companyTop, $width);
                $textX = $left ? $margin + $width + 8 : $margin;
                $textWidth = $contentWidth - $width - 8;
                $logoBottom = $companyTop + $height;
            }
            $pdf->SetX($textX);
            $pdf->MultiCell($textWidth, 12, self::encode($layout['name']));
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('LibreSans', '', (int) $layout['body_font']);
            $seller = implode("\n", array_filter([$layout['address'], $layout['email'], $layout['phone'], $layout['website'], $layout['tax_id']]));
            $pdf->SetX($textX);
            $pdf->MultiCell($textWidth, 5, self::encode($seller));
            $pdf->SetXY($margin, max($pdf->GetY(), $logoBottom));
            $pdf->Ln(5);
        };
        $pdf->AddPage();
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('LibreSans', 'B', 16);
        $pdf->MultiCell(0, 9, self::encode($layout['title_' . $lang] ?? __('Quotation', 'librerfq')));
        $pdf->SetFont('LibreSans', '', 11);
        $line = static function (string $value) use ($pdf) {$pdf->MultiCell(0, 6, self::encode($value));};
        $pdf->SetFont('LibreSans', '', (int) $layout['body_font']);
        $line(__('Quote no.', 'librerfq') . ': ' . $quote['reference'] . '  |  ' . __('Request', 'librerfq') . ': ' . $s['request_reference'] . '  |  ' . _x('Date', "QuotePdf", 'librerfq') . ': ' . substr($quote['finalized_utc'] ?? $quote['created_utc'], 0, 10));
        if (!empty($s['contact']['reference'])) {
            $line(__('Your reference', 'librerfq') . ': ' . $s['contact']['reference']);
        }
        $pdf->SetTextColor(0, 0, 0);
        if ($layoutPreview || ($quote['status'] ?? 'draft') !== 'final' || !Quotes::ready($quote)) {
            $line($layoutPreview ? __('Sample quotation', 'librerfq') : __('Draft / not ready to send', 'librerfq'));
        }
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Ln(3);
        $addressTop = $pdf->GetY();
        $addressBottom = $addressTop;
        foreach (['billing' => __('Billing address', 'librerfq'), 'shipping' => __('Shipping address', 'librerfq')] as $key => $title) {
            $a = $s[$key] ?? $s['billing'];
            $addressWidth = ($contentWidth - 10) / 2;
            $x = $key === 'billing' ? $margin : $margin + $addressWidth + 10;
            $pdf->SetXY($x, $addressTop);
            $pdf->SetFont('LibreSans', 'B', 11);
            $pdf->Cell($addressWidth, 6, self::encode($title), 0, 1);
            $pdf->SetFont('LibreSans', '', (int) $layout['body_font']);
            $pdf->SetX($x);
            $pdf->MultiCell($addressWidth, 5, self::encode(implode("\n", array_filter([$a['company'], trim($a['first_name'] . ' ' . $a['last_name']), $a['address_1'], $a['address_2'],
                trim($a['postcode'] . ' ' . $a['city']), $a['state'], $a['country']]))));
            $addressBottom = max($addressBottom, $pdf->GetY());
        }
        $pdf->SetXY($margin, $addressBottom);
        $pdf->Ln(5);
        $line(__('Overall discount (included in line totals)', 'librerfq') . ': ' . $t['discount_percent'] . '%');
        $line(__('All amounts in ', 'librerfq') . $s['currency']);
        $precision = self::precision($t);
        $fmt = static fn ($amount) => $de ? number_format((float) $amount, $precision, ',', '.') : ($lang === 'en' ? number_format((float) $amount, $precision, '.', ',') : number_format_i18n((float) $amount, $precision));
        $tableFont = (float) $layout['table_font'];
        $pdf->SetFont('LibreSans', '', $tableFont);
        $numericWidths = [10, 18, 11, 18, 9, 18, 21];
        $displayRows = [];
        foreach ($s['items'] as $item) {
            $amount = self::lineAmounts($item, $t);
            $displayRows[] = [$item['quantity'], $fmt($item['unit_price']), $item['discount_percent'] . '%', $fmt($amount['net']), ($item['tax_percent'] ?? 19) . '%', $fmt($amount['tax']), $fmt($amount['gross'])];
        }
        $totalAmounts = self::totals($s);
        $displayRows[] = ['', '', '', $fmt($totalAmounts['net']), '', $fmt($totalAmounts['tax']), $fmt($totalAmounts['gross'])];
        $shippingAmount = (float) $t['shipping_cost'];
        $shippingTaxAmount = round($shippingAmount * (float) ($t['shipping_tax_percent'] ?? 19) / 100, $precision);
        $displayRows[] = ['1', $fmt($shippingAmount), '', $fmt($shippingAmount), ($t['shipping_tax_percent'] ?? 19) . '%', $fmt($shippingTaxAmount), $fmt($shippingAmount + $shippingTaxAmount)];
        foreach ($displayRows as $values) {
            foreach ($values as $i => $value) {
                $numericWidths[$i] = max($numericWidths[$i], $pdf->GetStringWidth((string) $value) + 2);
            }
        }
        $available = $contentWidth - 38;
        if (array_sum($numericWidths) > $available) {
            $ratio = $available / array_sum($numericWidths);
            $numericWidths = array_map(static fn ($width) => $width * $ratio, $numericWidths);
        }
        $widths = array_merge([$contentWidth - array_sum($numericWidths)], $numericWidths);
        $header = static function () use ($pdf, $widths, $tableFont) {
            $pdf->SetFont('LibreSans', 'B', min(8, $tableFont));
            $pdf->SetFillColor(232, 237, 240);
            $labels = [__('Item', 'librerfq'), __('Qty', 'librerfq'), __('Unit net', 'librerfq'), __('Disc.', 'librerfq'), __('Net', 'librerfq'), '%', __('VAT', 'librerfq'), __('Gross', 'librerfq')];
            $lines = [];
            foreach ($labels as $i => $label) {
                $lines[$i] = $pdf->wrap(self::encode($label), $widths[$i] - 2);
            }
            $height = max(7, max(array_map('count', $lines)) * 4 + 2);
            $x = $pdf->GetX();
            $y = $pdf->GetY();
            $left = $x;
            $pdf->Rect($x, $y, array_sum($widths), $height, 'F');
            foreach ($lines as $i => $part) {
                $pdf->SetXY($left, $y + 1);
                $pdf->MultiCell($widths[$i], 4, implode("\n", $part), 0, $i ? 'R' : 'L');
                $left += $widths[$i];
            }
            $pdf->SetXY($x, $y + $height);
        };
        $row = static function (string $label, array $values, bool $bold = false) use ($pdf, $widths, $header, $footerMargin, $pageHeight, $tableFont) {
            $pdf->SetFont('LibreSans', $bold ? 'B' : '', $tableFont);
            $wrapped = $pdf->wrap(self::encode($label), $widths[0] - 3);
            $first = true;
            while ($wrapped) {
                $remaining = (int) floor(($pageHeight - $footerMargin - $pdf->GetY() - 3) / 4);
                if ($remaining < 1) {
                    $pdf->AddPage();
                    $header();
                    $pdf->SetFont('LibreSans', $bold ? 'B' : '', $tableFont);
                    $remaining = (int) floor(($pageHeight - $footerMargin - $pdf->GetY() - 3) / 4);
                    if ($remaining < 1) {
                        throw new \RuntimeException('PDF header and footer leave no room for items');
                    }
                }
                $chunk = array_splice($wrapped, 0, $remaining);
                $height = max(7, count($chunk) * 4 + 3);
                $x = $pdf->GetX();
                $y = $pdf->GetY();
                $pdf->SetFillColor(232, 237, 240);
                if ($bold) {
                    $pdf->Rect($x, $y, array_sum($widths), $height, 'F');
                }
                $pdf->SetXY($x, $y + 1.5);
                $pdf->MultiCell($widths[0], 4, implode("\n", $chunk), 0, 'L');
                $pdf->SetXY($x + $widths[0], $y);
                foreach ($values as $i => $value) {
                    $pdf->fitCell($widths[$i + 1], $height, $first ? self::encode((string) $value) : '');
                }
                $pdf->SetDrawColor(220, 225, 230);
                $pdf->Line($x, $y + $height, $x + array_sum($widths), $y + $height);
                $pdf->SetXY($x, $y + $height);
                $first = false;
                if ($wrapped) {
                    $pdf->AddPage();
                    $header();
                    $pdf->SetFont('LibreSans', $bold ? 'B' : '', $tableFont);
                }
            }
        };
        if ($pdf->GetY() > $pageHeight - 24 - $footerMargin) {
            $pdf->AddPage();
        }
        $header();
        foreach ($s['items'] as $index => $item) {
            if ($layoutPreview && $index === 2) {
                if ($pdf->PageNo() === 1) {
                    $pdf->AddPage();
                }
                $header();
            }
            $amount = self::lineAmounts($item, $t);
            $label = ($index + 1) . '. ' . ($item['name_translations'][$lang] ?? $item['name']);
            if ($item['sku'] !== '') {
                $label .= "\n" . __('SKU', 'librerfq') . ': ' . $item['sku'];
            }
            $row($label, [$item['quantity'], $fmt($item['unit_price']), $item['discount_percent'] . '%', $fmt($amount['net']), ($item['tax_percent'] ?? 19) . '%', $fmt($amount['tax']), $fmt($amount['gross'])]);
        }
        $shipping = round((float) $t['shipping_cost'], $precision);
        $shippingRate = (float) ($t['shipping_tax_percent'] ?? 19);
        $shippingTax = round($shipping * $shippingRate / 100, $precision);
        $row(__('Shipping', 'librerfq'), $t['shipping_cost'] === null ? ['', '', '', __('Pending', 'librerfq'), '', '', ''] : ['1', $fmt($shipping), '', $fmt($shipping), $shippingRate . '%', $fmt($shippingTax), $fmt($shipping + $shippingTax)]);
        $totals = self::totals($s);
        $row(__('Total', 'librerfq') . ($t['shipping_cost'] === null ? __(' (excluding shipping)', 'librerfq') : ''), ['', '', '', $fmt($totals['net']), '', $fmt($totals['tax']), $fmt($totals['gross'])], true);
        $pdf->Ln(5);
        $pdf->SetFont('LibreSans', '', (int) $layout['body_font']);
        foreach (['valid_until' => __('Valid until', 'librerfq'), 'payment' => __('Payment terms', 'librerfq'), 'delivery' => _x('Delivery', "QuotePdf", 'librerfq'), 'special_terms' => __('Special terms', 'librerfq')] as $key => $label) {
            $value = $t[$key] ?? '';
            if ($key !== 'valid_until' && $lang !== I18n::key($s['locale']) && $value !== '') {
                $translation = $t['translations'][$lang][$key] ?? '';
                if ($translation !== '') {
                    $value = $translation;
                } else {
                    $label .= ' (' . __('Original language', 'librerfq') . ')';
                }
            }
            if ($value !== '') {
                $line($label . ': ' . $value);
            }
        }
        if ((float) $t['early_payment_percent'] > 0) {
            $line(__('Early payment discount', 'librerfq') . ': ' . $t['early_payment_percent'] . '% / ' . $t['early_payment_days'] . ' ' . __('days', 'librerfq'));
        }

        $pdf->SetTitle(self::encode($quote['reference']), true);
        return $pdf->Output('S');
    }

    public static function layoutPreview(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('403', '', 403);
        }
        check_admin_referer('librerfq_layout_preview');
        $lang = sanitize_key($_GET['lang'] ?? 'de');
        if (!isset(I18n::languages()[$lang])) {
            wp_die('400', '', 400);
        }
        $address = ['company' => 'Sample Institution', 'first_name' => 'Alex', 'last_name' => 'Sample', 'address_1' => 'Example Street 1',
            'address_2' => '', 'postcode' => '12345', 'city' => 'Example City', 'state' => '', 'country' => 'DE'];
        $items = [];
        for ($i = 1;$i <= 4;++$i) {
            $items[] = ['name' => I18n::withLocale($lang, static fn () => __('Sample item', 'librerfq')) . ' ' . $i, 'sku' => 'DEMO-' . $i,
                'quantity' => $i, 'unit_price' => '12.50', 'discount_percent' => '5', 'tax_percent' => '19'];
        }
        $quote = ['reference' => 'QUO-DEMO-01', 'created_utc' => gmdate('Y-m-d H:i:s'), 'snapshot' => [
            'locale' => I18n::locale($lang), 'currency' => 'EUR', 'request_reference' => 'RFQ-DEMO',
            'billing' => $address, 'shipping' => array_replace($address, ['address_1' => 'Example Street 2']),
            'items' => $items, 'terms' => ['discount_percent' => '2', 'shipping_cost' => '6.90', 'shipping_tax_percent' => '19',
                'early_payment_percent' => '0', 'early_payment_days' => null, 'valid_until' => gmdate('Y-m-d', time() + 14 * DAY_IN_SECONDS),
                'payment' => I18n::withLocale($lang, static fn () => __('14 days', 'librerfq')), 'delivery' => I18n::withLocale($lang, static fn () => __('5 working days', 'librerfq')), 'special_terms' => ''],
        ]];
        try {
            $pdf = self::render($quote, $lang, true);
        } catch (\Throwable $error) {
            wp_die(esc_html(__('PDF generation failed. Check the layout and supported characters.', 'librerfq')), '', 500);
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="librerfq-layout-' . $lang . '.pdf"');
        echo $pdf;
        exit;
    }

    public static function handle(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('403', '', 403);
        }
        $id = absint($_GET['quote_id'] ?? 0);
        check_admin_referer('librerfq_pdf_' . $id);
        $quote = Quotes::find($id);
        if (!$quote) {
            wp_die('404', '', 404);
        }
        global $wpdb;
        $table = $wpdb->prefix . 'librerfq_quotes';
        $lang = sanitize_key($_GET['lang'] ?? 'de');
        if (!in_array($lang, QuoteArchive::languages($quote), true)) {
            wp_die('400', '', 400);
        }
        $archived = QuoteArchive::encoded($quote)[$lang] ?? null;
        try {
            $pdf = $archived ? base64_decode($archived, true) : self::render($quote, $lang);
        } catch (\Throwable $error) {
            wp_die(esc_html(__('PDF generation failed. Check the layout and supported characters.', 'librerfq')), '', 500);
        }
        if (!$pdf || !str_starts_with($pdf, '%PDF-')) {
            wp_die(esc_html(__('PDF generation failed.', 'librerfq')), '', 500);
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        $mode = ($_GET['mode'] ?? '') === 'download' ? 'attachment' : 'inline';
        header('Content-Disposition: ' . $mode . '; filename="' . sanitize_file_name($quote['reference']) . '-' . $lang . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }
}

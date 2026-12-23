<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

require_once dirname(__DIR__) . '/vendor/tfpdf/font/unifont/ttfonts.php';
require_once dirname(__DIR__) . '/vendor/tfpdf/tfpdf.php';

final class PdfDocument extends Vendor\UnicodePdf\tFPDF
{
    public $headerContent;
    public $footerContent;
    private bool $fallbackLoaded = false;

    public function __construct(string $paper)
    {
        parent::__construct('P', 'mm', $paper);
        $this->fontpath = dirname(__DIR__) . '/vendor/tfpdf/font/';
        $this->AddFont('LibreSans', '', 'DejaVuSansCondensed.ttf', true);
        $this->AddFont('LibreSans', 'B', 'DejaVuSansCondensed-Bold.ttf', true);
    }

    public function Header()
    {
        if ($this->headerContent) {
            ($this->headerContent)($this);
        }
    }
    public function Footer()
    {
        if ($this->footerContent) {
            ($this->footerContent)($this);
        }
    }

    private function loadFallback(): void
    {
        if ($this->fallbackLoaded) {
            return;
        }
        $this->AddFont('LibreCJK', '', 'NotoSansSC-Regular.ttf', true);
        $this->fallbackLoaded = true;
    }

    private function glyphWidth(string $font, int $code): ?int
    {
        if ($code <= 32 && $code !== 32) {
            return 0;
        }
        $widths = $this->fonts[$font]['cw'];
        $offset = 2 * $code;
        if ($code > 65535 || !isset($widths[$offset + 1])) {
            return null;
        }
        $width = (ord($widths[$offset]) << 8) + ord($widths[$offset + 1]);
        if ($width === 0) {
            return null;
        }
        return $width === 65535 ? 0 : $width;
    }

    /** Group adjacent glyphs into font runs to retain mixed Latin and CJK text. */
    private function runs(string $text): array
    {
        $primary = 'libresans' . ($this->FontStyle === 'B' ? 'B' : '');
        $runs = [];
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $code = mb_ord($char, 'UTF-8');
            $font = $primary;
            $width = $this->glyphWidth($font, $code);
            if ($width === null) {
                $this->loadFallback();
                $font = 'librecjk';
                $width = $this->glyphWidth($font, $code);
            }
            if ($width === null) {
                throw new \RuntimeException(sprintf('Unsupported PDF character U+%04X', $code));
            }
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last]['font'] === $font) {
                $runs[$last]['text'] .= $char;
                $runs[$last]['width'] += $width;
            } else {
                $runs[] = ['font' => $font, 'text' => $char, 'width' => $width];
            }
        }
        return $runs;
    }

    public function GetStringWidth($s)
    {
        return array_sum(array_column($this->runs((string) $s), 'width')) * $this->FontSize / 1000;
    }

    public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '')
    {
        if ($txt === '') {
            return parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link);
        }
        $runs = $this->runs((string) $txt);
        $family = $this->FontFamily;
        $style = $this->FontStyle;
        $size = $this->FontSizePt;
        if (count($runs) <= 1 && $runs && $runs[0]['font'] === $family . $style) {
            return parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link);
        }
        if ($w == 0) {
            $w = $this->w - $this->rMargin - $this->x;
        }
        parent::Cell($w, $h, '', $border, 0, $align, $fill);
        $x = $this->GetX() - $w;
        $y = $this->GetY();
        $width = array_sum(array_column($runs, 'width')) * $this->FontSize / 1000;
        $start = $x + ($align === 'R' ? $w - $this->cMargin - $width : ($align === 'C' ? ($w - $width) / 2 : $this->cMargin));
        foreach ($runs as $run) {
            if ($run['font'] === 'librecjk') {
                $this->SetFont('LibreCJK', '', $size);
            } else {
                $this->SetFont('LibreSans', str_ends_with($run['font'], 'B') ? 'B' : '', $size);
            }
            parent::Text($start, $y + $h / 2 + 0.3 * $this->FontSize, $run['text']);
            $start += $run['width'] * $this->FontSize / 1000;
        }
        $this->SetFont($family, $style, $size);
        if ($ln > 0) {
            $this->SetXY($ln === 1 ? $this->lMargin : $x, $y + $h);
        }
    }

    public function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false)
    {
        if ($w == 0) {
            $w = $this->w - $this->rMargin - $this->x;
        }
        $x = $this->GetX();
        foreach ($this->wrap((string) $txt, $w - 2 * $this->cMargin) as $line) {
            $this->SetX($x);
            $this->Cell($w, $h, $line, $border, 2, $align === 'J' ? 'L' : $align, $fill);
        }
        $this->SetX($this->lMargin);
    }

    /** Wrap by complete Unicode characters, including languages without spaces. */
    public function wrap(string $text, float $width): array
    {
        $lines = [];
        foreach (explode("\n", $text) as $paragraph) {
            $line = '';
            foreach (explode(' ', $paragraph) as $word) {
                if ($line !== '' && $this->GetStringWidth($line . ' ' . $word) > $width) {
                    $lines[] = $line;
                    $line = '';
                }
                $line .= ($line === '' ? '' : ' ') . $word;
                while ($this->GetStringWidth($line) > $width) {
                    $cut = 1;
                    $length = mb_strlen($line, 'UTF-8');
                    while ($cut < $length && $this->GetStringWidth(mb_substr($line, 0, $cut + 1, 'UTF-8')) <= $width) {
                        ++$cut;
                    }
                    $lines[] = mb_substr($line, 0, $cut, 'UTF-8');
                    $line = mb_substr($line, $cut, null, 'UTF-8');
                }
            }
            $lines[] = $line;
        }
        return $lines;
    }

    public function fitCell(float $width, float $height, string $text, string $align = 'R', bool $fill = false): void
    {
        $size = $this->FontSizePt;
        $actual = $this->GetStringWidth($text);
        if ($actual > $width - 2) {
            $fit = $size * ($width - 2) / $actual;
            if ($fit < 5.5) {
                throw new \RuntimeException('PDF value exceeds column width');
            }
            $this->SetFontSize($fit);
        }
        $this->Cell($width, $height, $text, 0, 0, $align, $fill);
        $this->SetFontSize($size);
    }
}

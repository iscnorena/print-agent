<?php

namespace App\Services\Raffles;

use App\Services\Documents\RoundedPdf;
use App\Services\Documents\ShopLegend;

/**
 * Raffle lists as the shop makes them by hand: each sheet repeats the title,
 * the prize's photos (whole, never cropped), who it helps and the ticket's
 * price, and its numbers fill the rest with room to write names and phones.
 */
class RaffleSheet
{
    private const PAGE_WIDTH = 215.9;

    private const PAGE_HEIGHT = 279.4;

    private const MARGIN = 14.1;

    private const TOP = 11.5;

    private const NAVY = [31, 58, 138];

    private const GOLD = [201, 162, 39];

    private const LIGHT = [238, 242, 251];

    private const LINE = [154, 165, 196];

    private const PHOTO_GAP = 3.0;

    /** Height of the photos: one alone may be bigger. */
    private const ONE_PHOTO = 47.0;

    private const PHOTOS = 42.0;

    private const HEADER = 7.4;

    /** Rows grow to fill the sheet up to this. */
    private const MAX_ROW = 11.0;

    private const TABLES_GAP = 4.2;

    private RoundedPdf $pdf;

    /**
     * All the sheets in one PDF.
     *
     * @param  list<string>  $photos  JPEG contents
     */
    public function render(RaffleList $raffle, array $photos = [], ?ShopLegend $legend = null): string
    {
        $this->pdf = new RoundedPdf('P', 'mm', [self::PAGE_WIDTH, self::PAGE_HEIGHT]);
        $this->pdf->SetMargins(self::MARGIN, self::MARGIN);
        $this->pdf->SetAutoPageBreak(false);
        $this->pdf->SetTitle(self::text($raffle->title()));

        $files = [];
        try {
            foreach ($photos as $photo) {
                $path = (string) tempnam(sys_get_temp_dir(), 'raffle-');
                file_put_contents($path, $photo);
                [$width, $height] = (array) getimagesizefromstring($photo);
                $files[] = ['path' => $path, 'ratio' => $width / $height];
            }

            $first = 1;
            $sheets = $raffle->sheets();
            // The last sheet may have fewer numbers: its rows are as tall as the others'.
            foreach ($sheets as $count) {
                $this->pdf->AddPage();
                $legend?->draw($this->pdf);
                $bottom = $legend !== null ? ShopLegend::TOP - 3 : self::PAGE_HEIGHT - self::MARGIN;
                $this->tables($this->heading($raffle, $files), $bottom, $first, $count, $sheets[0]);
                $first += $count;
            }

            return $this->pdf->Output('S');
        } finally {
            foreach ($files as $file) {
                @unlink($file['path']);
            }
        }
    }

    /**
     * Title, photos, cause and price. Returns where the table starts.
     *
     * @param  list<array{path: string, ratio: float}>  $photos
     */
    private function heading(RaffleList $raffle, array $photos): float
    {
        $y = self::TOP;
        $this->fill(self::NAVY);
        $this->pdf->roundedRect(self::MARGIN, $y, self::width(), 14.5, 2.8);
        $this->pdf->SetTextColor(255, 255, 255);
        $this->centered($raffle->title(), $y + 10.0, 24, self::width() - 10);
        $y += 14.5 + 3.5;

        if ($photos !== []) {
            $y = $this->photos($photos, $y) + 1.5;
        }

        if ($raffle->cause !== null) {
            $this->pdf->SetTextColor(...self::NAVY);
            $this->centered("Ayudemos a {$raffle->cause}", $y + 6.2, 17, self::width());
            $y += 9.0;
        }

        $price = $raffle->priceText();
        if ($price !== null) {
            $this->pdf->SetFont('Helvetica', 'B', 15);
            $pill = max(81.0, $this->pdf->GetStringWidth(self::text($price)) + 14);
            $this->fill(self::GOLD);
            $this->pdf->roundedRect((self::PAGE_WIDTH - $pill) / 2, $y, $pill, 9.0, 4.5);
            $this->pdf->SetTextColor(255, 255, 255);
            $this->centered($price, $y + 6.4, 15, self::width());
            $y += 9.0;
        }

        return $y + 3.5;
    }

    /**
     * In a row, all the same height, whole.
     *
     * @param  list<array{path: string, ratio: float}>  $photos
     */
    private function photos(array $photos, float $y): float
    {
        $gaps = (count($photos) - 1) * self::PHOTO_GAP;
        $ratios = array_sum(array_column($photos, 'ratio'));
        $height = min(count($photos) === 1 ? self::ONE_PHOTO : self::PHOTOS, (self::width() - $gaps) / $ratios);

        $x = (self::PAGE_WIDTH - $ratios * $height - $gaps) / 2;
        $this->pdf->SetDrawColor(...self::GOLD);
        $this->pdf->SetLineWidth(0.7);
        foreach ($photos as $photo) {
            $width = $photo['ratio'] * $height;
            $this->pdf->Image($photo['path'], $x, $y, $width, $height, 'JPG');
            $this->pdf->Rect($x, $y, $width, $height);
            $x += $width + self::PHOTO_GAP;
        }

        return $y + $height;
    }

    private function tables(float $y, float $bottom, int $first, int $count, int $fullCount): void
    {
        $double = $fullCount > RaffleList::ONE_TABLE;
        $rows = $double ? (int) ceil($fullCount / 2) : $fullCount;
        $row = min(self::MAX_ROW, ($bottom - $y - self::HEADER) / $rows);

        if (! $double) {
            $width = self::width();
            $this->table(self::MARGIN, $y, [24.7, 91.7, $width - 116.4], ['Número', 'Nombre', 'Número telefónico'], $first, $count, $row);

            return;
        }

        $width = (self::width() - self::TABLES_GAP) / 2;
        $widths = [13.0, $width - 47.0, 34.0];
        $heads = ['No.', 'Nombre', 'Teléfono'];
        $left = min($count, $rows);
        $this->table(self::MARGIN, $y, $widths, $heads, $first, $left, $row);
        if ($count > $left) {
            $this->table(self::MARGIN + $width + self::TABLES_GAP, $y, $widths, $heads, $first + $left, $count - $left, $row);
        }
    }

    /**
     * @param  list<float>  $widths
     * @param  list<string>  $heads
     */
    private function table(float $x, float $y, array $widths, array $heads, int $first, int $count, float $row): void
    {
        $total = array_sum($widths);
        $this->fill(self::NAVY);
        $this->pdf->Rect($x, $y, $total, self::HEADER, 'F');
        $this->pdf->SetTextColor(255, 255, 255);
        $this->pdf->SetFont('Helvetica', 'B', 11.5);
        $left = $x;
        foreach ($widths as $i => $width) {
            $this->pdf->SetXY($left, $y);
            $this->pdf->Cell($width, self::HEADER, self::text($heads[$i]), 0, 0, 'C');
            $left += $width;
        }

        $top = $y + self::HEADER;
        $this->pdf->SetDrawColor(...self::LINE);
        $this->pdf->SetLineWidth(0.2);
        $this->pdf->SetTextColor(...self::NAVY);
        $this->pdf->SetFont('Helvetica', 'B', 11);
        for ($i = 0; $i < $count; $i++) {
            $rowTop = $top + $i * $row;
            if ($i % 2 === 1) {
                $this->fill(self::LIGHT);
                $this->pdf->Rect($x, $rowTop, $total, $row, 'F');
            }
            $this->pdf->SetXY($x, $rowTop);
            $this->pdf->Cell($widths[0], $row, sprintf('%02d', $first + $i), 0, 0, 'C');
        }
        for ($i = 1; $i < $count; $i++) {
            $this->pdf->Line($x, $top + $i * $row, $x + $total, $top + $i * $row);
        }

        $end = $top + $count * $row;
        $this->pdf->Rect($x, $y, $total, $end - $y);
        $this->pdf->Line($x + $widths[0], $y, $x + $widths[0], $end);
        $this->pdf->Line($x + $widths[0] + $widths[1], $y, $x + $widths[0] + $widths[1], $end);
    }

    /**
     * One centered line, smaller when it does not fit.
     */
    private function centered(string $text, float $baseline, float $size, float $maxWidth): void
    {
        $text = self::text($text);
        $this->pdf->SetFont('Helvetica', 'B', $size);
        $width = $this->pdf->GetStringWidth($text);
        if ($width > $maxWidth) {
            $size *= $maxWidth / $width;
            $this->pdf->SetFont('Helvetica', 'B', $size);
            $width = $this->pdf->GetStringWidth($text);
        }
        $this->pdf->Text((self::PAGE_WIDTH - $width) / 2, $baseline, $text);
    }

    /**
     * @param  array{int, int, int}  $color
     */
    private function fill(array $color): void
    {
        $this->pdf->SetFillColor(...$color);
    }

    private static function width(): float
    {
        return self::PAGE_WIDTH - 2 * self::MARGIN;
    }

    /** FPDF's built-in fonts read Windows-1252. */
    private static function text(string $text): string
    {
        return (string) iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
    }
}

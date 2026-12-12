<?php

namespace App\Services\Topics;

use App\Services\Documents\ShopLegend;
use FPDF;
use GdImage;

/**
 * Lays out a Wikipedia article on one letter sheet, like the monographs sold
 * in stationery shops: the title, the main image (whole, never cropped) and as
 * much text as fits, ending on a full sentence, with the credits at the foot.
 */
class TopicSheet
{
    private const PAGE_WIDTH = 215.9;

    private const PAGE_HEIGHT = 279.4;

    private const MARGIN = 16.0;

    /** Room for the credit line, above the margin or the legend. */
    private const FOOTER = 13.0;

    private const BODY_SIZE = 11.0;

    private const LINE = 5.3;

    private const PARAGRAPH_GAP = 2.2;

    /** Pictures wider than this go across the page, the rest to the right of the text. */
    private const WIDE = 1.25;

    private const SIDE_IMAGE_WIDTH = 72.0;

    private const SIDE_IMAGE_HEIGHT = 100.0;

    private const WIDE_IMAGE_HEIGHT = 85.0;

    private FPDF $pdf;

    /** Where the page's content ends. */
    private float $bottom;

    /** Where the picture beside the text ends, and how wide the text is next to it. */
    private ?float $sideBottom = null;

    private float $sideWidth = 0.0;

    /**
     * The sheet as a PDF.
     *
     * @param  string|null  $image  the article's picture, in any format GD reads
     */
    public function render(TopicArticle $article, ?string $image = null, ?ShopLegend $legend = null): string
    {
        $this->pdf = new FPDF('P', 'mm', [self::PAGE_WIDTH, self::PAGE_HEIGHT]);
        $this->pdf->SetMargins(self::MARGIN, self::MARGIN);
        $this->pdf->SetAutoPageBreak(false);
        $this->pdf->SetTitle(self::text($article->title));
        $this->pdf->AddPage();
        $this->sideBottom = null;
        $this->bottom = $legend !== null ? ShopLegend::TOP : self::PAGE_HEIGHT - self::MARGIN;
        $legend?->draw($this->pdf);

        $this->pdf->SetTextColor(20, 20, 20);
        $this->pdf->SetFont('Helvetica', 'B', 22);
        $this->pdf->MultiCell(self::fullWidth(), 9.5, self::text($article->title), 0, 'L');
        $y = $this->pdf->GetY() + 2;
        $this->pdf->SetDrawColor(170, 170, 170);
        $this->pdf->SetLineWidth(0.3);
        $this->pdf->Line(self::MARGIN, $y, self::PAGE_WIDTH - self::MARGIN, $y);
        $y += 5;

        $picture = $image !== null ? self::picture($image) : null;
        if ($picture !== null) {
            try {
                $y = $this->placePicture($picture, $y);
            } finally {
                @unlink($picture['path']);
            }
        }

        $this->body($article->blocks, $y);
        $this->footer($article->credits());

        return $this->pdf->Output('S');
    }

    /**
     * @param  array{path: string, width: int, height: int}  $picture
     */
    private function placePicture(array $picture, float $y): float
    {
        $ratio = $picture['width'] / $picture['height'];
        if ($ratio >= self::WIDE) {
            [$width, $height] = self::fit($ratio, self::fullWidth(), self::WIDE_IMAGE_HEIGHT);
            $this->pdf->Image($picture['path'], (self::PAGE_WIDTH - $width) / 2, $y, $width, $height, 'JPG');

            return $y + $height + 6;
        }

        [$width, $height] = self::fit($ratio, self::SIDE_IMAGE_WIDTH, self::SIDE_IMAGE_HEIGHT);
        $this->pdf->Image($picture['path'], self::PAGE_WIDTH - self::MARGIN - $width, $y, $width, $height, 'JPG');
        $this->sideBottom = $y + $height + 2;
        $this->sideWidth = self::fullWidth() - $width - 6;

        return $y;
    }

    /**
     * Paragraphs while they fit; the last one cut at a full sentence.
     *
     * @param  list<array{0: string, 1: string}>  $blocks
     */
    private function body(array $blocks, float $y): void
    {
        $bottom = $this->bottom - self::FOOTER;
        $heading = null;

        foreach ($blocks as [$kind, $text]) {
            if ($kind !== 'p') {
                $heading = [$kind, $text];

                continue;
            }

            $top = $y;
            if ($heading !== null) {
                $top += $heading[0] === 'h2' ? 3.0 : 1.5;
                $headingY = $top;
                $top += $heading[0] === 'h2' ? 7.0 : 6.0;
            }

            $sentences = self::sentences($text);
            $lines = null;
            for ($count = count($sentences); $count > 0; $count--) {
                $lines = $this->wrap(implode(' ', array_slice($sentences, 0, $count)), $top);
                if ($top + count($lines) * self::LINE <= $bottom) {
                    break;
                }
                $lines = null;
            }
            if ($lines === null) {
                return;
            }

            if ($heading !== null) {
                $this->pdf->SetFont('Helvetica', 'B', $heading[0] === 'h2' ? 13 : 11.5);
                $this->pdf->Text(self::MARGIN, $headingY + 4.8, self::text($heading[1]));
                $heading = null;
            }
            $this->draw($lines);
            $y = $top + count($lines) * self::LINE + self::PARAGRAPH_GAP;

            if ($count < count($sentences)) {
                return;
            }
        }
    }

    /**
     * Words split into lines, narrower beside the picture.
     *
     * @return list<array{y: float, width: float, words: list<string>, last: bool}>
     */
    private function wrap(string $text, float $y): array
    {
        $this->pdf->SetFont('Helvetica', '', self::BODY_SIZE);
        $lines = [];
        $words = [];
        foreach (explode(' ', self::text($text)) as $word) {
            $width = $this->widthAt($y);
            if ($words !== [] && $this->pdf->GetStringWidth(implode(' ', [...$words, $word])) > $width) {
                $lines[] = ['y' => $y, 'width' => $width, 'words' => $words, 'last' => false];
                $y += self::LINE;
                $words = [];
            }
            $words[] = $word;
        }
        $lines[] = ['y' => $y, 'width' => $this->widthAt($y), 'words' => $words, 'last' => true];

        return $lines;
    }

    /**
     * Justified, except the last line of each paragraph.
     *
     * @param  list<array{y: float, width: float, words: list<string>, last: bool}>  $lines
     */
    private function draw(array $lines): void
    {
        $this->pdf->SetFont('Helvetica', '', self::BODY_SIZE);
        $space = $this->pdf->GetStringWidth(' ');
        foreach ($lines as $line) {
            $baseline = $line['y'] + self::LINE * 0.75;
            $widths = array_map(fn (string $word): float => $this->pdf->GetStringWidth($word), $line['words']);
            $gaps = count($line['words']) - 1;
            $gap = $gaps > 0 ? ($line['width'] - array_sum($widths)) / $gaps : $space;
            if ($line['last'] || $gap > $space * 3) {
                $gap = $space;
            }

            $x = self::MARGIN;
            foreach ($line['words'] as $i => $word) {
                $this->pdf->Text($x, $baseline, $word);
                $x += $widths[$i] + $gap;
            }
        }
    }

    private function footer(string $credits): void
    {
        $this->pdf->SetFont('Helvetica', '', 7.5);
        $this->pdf->SetTextColor(110, 110, 110);
        $this->pdf->SetXY(self::MARGIN, $this->bottom - self::FOOTER + 2);
        $this->pdf->MultiCell(self::fullWidth(), 3.4, self::text($credits), 0, 'L');
    }

    private function widthAt(float $y): float
    {
        return $this->sideBottom !== null && $y < $this->sideBottom ? $this->sideWidth : self::fullWidth();
    }

    private static function fullWidth(): float
    {
        return self::PAGE_WIDTH - 2 * self::MARGIN;
    }

    /**
     * @return list<string>
     */
    public static function sentences(string $text): array
    {
        return preg_split('/(?<=[.!?…])\s+(?=[\p{Lu}¿¡«"(0-9])/u', $text) ?: [$text];
    }

    /**
     * @return array{float, float}
     */
    private static function fit(float $ratio, float $maxWidth, float $maxHeight): array
    {
        $width = min($maxWidth, $maxHeight * $ratio);

        return [$width, $width / $ratio];
    }

    /**
     * The picture as a JPEG file FPDF can place, on white (no transparency).
     *
     * @return array{path: string, width: int, height: int}|null
     */
    private static function picture(string $contents): ?array
    {
        $source = @imagecreatefromstring($contents);
        if (! $source instanceof GdImage) {
            return null;
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);

        $path = (string) tempnam(sys_get_temp_dir(), 'topic-');
        imagejpeg($canvas, $path, 90);

        return ['path' => $path, 'width' => $width, 'height' => $height];
    }

    /** FPDF's built-in fonts read Windows-1252. */
    private static function text(string $text): string
    {
        return (string) iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
    }
}

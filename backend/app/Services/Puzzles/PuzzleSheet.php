<?php

namespace App\Services\Puzzles;

use App\Services\Documents\ShopLegend;
use FPDF;

/**
 * Word searches and crosswords on a letter sheet, ready for school: title,
 * name and date lines, the puzzle, and the words or clues. The answer sheet is
 * the same puzzle solved. Black and white only, so it costs like any B/N page.
 */
class PuzzleSheet
{
    private const PAGE_WIDTH = 215.9;

    private const PAGE_HEIGHT = 279.4;

    private const MARGIN = 16.0;

    private FPDF $pdf;

    private float $fontSize = 12.0;

    public function wordSearch(WordSearchPuzzle $puzzle, string $topic, ShopLegend $legend, bool $answers = false): string
    {
        $y = $this->start('Sopa de letras', $topic, $legend, $answers);

        $cell = min(self::fullWidth() / $puzzle->size, $puzzle->size > 12 ? 10.2 : 13.0);
        $width = $cell * $puzzle->size;
        $left = (self::PAGE_WIDTH - $width) / 2;
        $solution = $answers ? $puzzle->answerCells() : [];

        if ($answers) {
            $this->pdf->SetFillColor(215, 215, 215);
            foreach (array_keys($solution) as $key) {
                [$row, $col] = array_map(intval(...), explode(':', $key));
                $this->pdf->Rect($left + $col * $cell + 0.4, $y + $row * $cell + 0.4, $cell - 0.8, $cell - 0.8, 'F');
            }
        }

        $this->pdf->SetDrawColor(30, 30, 30);
        $this->pdf->SetLineWidth(0.5);
        $this->pdf->Rect($left - 2, $y - 2, $width + 4, $width + 4);
        foreach ($puzzle->grid as $row => $letters) {
            foreach ($letters as $col => $letter) {
                $found = isset($solution["{$row}:{$col}"]);
                $this->font($found ? 'B' : '', $cell * 1.55);
                $this->pdf->SetTextColor(...($answers && ! $found ? [165, 165, 165] : [20, 20, 20]));
                $this->centered(self::text($letter), $left + $col * $cell, $y + $row * $cell, $cell);
            }
        }

        $y += $width + 9;
        $this->pdf->SetTextColor(20, 20, 20);
        $this->font('B', 12);
        $this->pdf->Text(self::MARGIN, $y, self::text($answers ? 'Palabras escondidas' : 'Encuentra estas palabras'));
        $y += 4;

        $columns = count($puzzle->placements) > 9 ? 4 : 3;
        $columnWidth = self::fullWidth() / $columns;
        $perColumn = (int) ceil(count($puzzle->placements) / $columns);
        $this->font('', 11);
        $this->pdf->SetLineWidth(0.3);
        foreach ($puzzle->placements as $i => $placement) {
            $x = self::MARGIN + intdiv($i, $perColumn) * $columnWidth;
            $rowY = $y + ($i % $perColumn) * 6.5;
            $this->pdf->Rect($x, $rowY + 1.2, 3.4, 3.4);
            $this->pdf->Text($x + 5.5, $rowY + 4.4, self::text($placement->word));
        }

        return $this->pdf->Output('S');
    }

    /**
     * @param  bool  $wordBank  list the words to place, for children who are learning to read
     */
    public function crossword(CrosswordPuzzle $puzzle, string $topic, ShopLegend $legend, bool $answers = false, bool $wordBank = false): string
    {
        $cell = min(self::fullWidth() / max(1, $puzzle->cols), ($wordBank ? 130 : 145) / max(1, $puzzle->rows), $wordBank ? 18.0 : 13.0);
        $bottom = $this->drawCrossword($puzzle, $topic, $legend, $answers, $wordBank, $cell);

        // Long clues: a smaller grid, so they end above the legend.
        $over = $bottom - (ShopLegend::TOP - 2);
        if ($over > 0) {
            $this->drawCrossword($puzzle, $topic, $legend, $answers, $wordBank, $cell - $over / max(1, $puzzle->rows));
        }

        return $this->pdf->Output('S');
    }

    /**
     * A new sheet with the crossword, its squares this many mm wide. Returns where the last text ends.
     */
    private function drawCrossword(CrosswordPuzzle $puzzle, string $topic, ShopLegend $legend, bool $answers, bool $wordBank, float $cell): float
    {
        $y = $this->start('Crucigrama', $topic, $legend, $answers);
        $left = (self::PAGE_WIDTH - $cell * $puzzle->cols) / 2;
        $numbers = $puzzle->numbers();

        $this->pdf->SetDrawColor(30, 30, 30);
        $this->pdf->SetLineWidth(0.4);
        foreach ($puzzle->grid as $row => $letters) {
            foreach ($letters as $col => $letter) {
                if ($letter === null) {
                    continue;
                }
                $x = $left + $col * $cell;
                $top = $y + $row * $cell;
                $this->pdf->Rect($x, $top, $cell, $cell);
                if (isset($numbers["{$row}:{$col}"])) {
                    $this->font('', max(6.0, $cell * 0.7));
                    $this->pdf->SetTextColor(60, 60, 60);
                    $this->pdf->Text($x + 0.7, $top + max(2.2, $cell * 0.26), (string) $numbers["{$row}:{$col}"]);
                }
                if ($answers) {
                    $this->font('B', $cell * 1.45);
                    $this->pdf->SetTextColor(20, 20, 20);
                    $this->centered(self::text($letter), $x, $top + $cell * 0.06, $cell);
                }
            }
        }

        $y += $cell * $puzzle->rows + 9;
        $half = (self::fullWidth() - 8) / 2;
        $bottom = max(
            $this->clues('Horizontales', $puzzle->across(), self::MARGIN, $y, $half, $answers),
            $this->clues('Verticales', $puzzle->down(), self::MARGIN + $half + 8, $y, $half, $answers),
        );

        if ($wordBank && ! $answers) {
            return $this->bank($puzzle, $bottom + 6);
        }

        return $bottom;
    }

    /**
     * The words to place, in boxes, in alphabetical order. Returns where they end.
     */
    private function bank(CrosswordPuzzle $puzzle, float $y): float
    {
        $words = array_map(fn (CrosswordEntry $entry): string => $entry->word, $puzzle->entries);
        sort($words);

        $this->pdf->SetTextColor(20, 20, 20);
        $this->font('B', 12);
        $this->pdf->Text(self::MARGIN, $y, self::text('Palabras para acomodar'));
        $this->font('B', 15);
        $this->pdf->SetDrawColor(120, 120, 120);
        $this->pdf->SetLineWidth(0.3);
        $x = self::MARGIN;
        $y += 4;
        foreach ($words as $word) {
            $width = $this->pdf->GetStringWidth(self::text($word)) + 10;
            if ($x + $width > self::PAGE_WIDTH - self::MARGIN) {
                $x = self::MARGIN;
                $y += 13;
            }
            $this->pdf->Rect($x, $y, $width, 10);
            $this->centered(self::text($word), $x, $y, $width, 10);
            $x += $width + 5;
        }

        return $y + 10;
    }

    /**
     * Returns where the list ends.
     *
     * @param  list<CrosswordEntry>  $entries
     */
    private function clues(string $title, array $entries, float $x, float $y, float $width, bool $answers): float
    {
        $this->pdf->SetTextColor(20, 20, 20);
        $this->font('B', 12);
        $this->pdf->Text($x, $y, self::text($title));
        $this->font('', 10.5);
        $this->pdf->SetXY($x, $y + 2.5);
        foreach ($entries as $entry) {
            $this->pdf->SetX($x);
            $text = "{$entry->number}. {$entry->clue}".($answers ? " ({$entry->word})" : '');
            $this->pdf->MultiCell($width, 4.9, self::text($text), 0, 'L');
            $this->pdf->SetY($this->pdf->GetY() + 1.3);
        }

        return $this->pdf->GetY();
    }

    /**
     * A new sheet with the heading and the name and date lines. Returns where the puzzle starts.
     */
    private function start(string $kind, string $topic, ShopLegend $legend, bool $answers): float
    {
        $this->pdf = new FPDF('P', 'mm', [self::PAGE_WIDTH, self::PAGE_HEIGHT]);
        $this->pdf->SetMargins(self::MARGIN, self::MARGIN);
        $this->pdf->SetAutoPageBreak(false);
        $this->pdf->SetTitle(self::text("{$kind}: {$topic}".($answers ? ' (respuestas)' : '')));
        $this->pdf->AddPage();

        $this->pdf->SetTextColor(20, 20, 20);
        $this->font('B', 24);
        $this->pdf->Text(self::MARGIN, self::MARGIN + 8, self::text($answers ? "{$kind}: respuestas" : $kind));
        $this->font('', 15);
        $this->pdf->SetTextColor(70, 70, 70);
        $this->pdf->Text(self::MARGIN, self::MARGIN + 16, self::text($topic));

        $y = self::MARGIN + 27;
        if (! $answers) {
            $this->font('', 11);
            $this->pdf->SetTextColor(20, 20, 20);
            $this->pdf->SetDrawColor(120, 120, 120);
            $this->pdf->SetLineWidth(0.3);
            $this->pdf->Text(self::MARGIN, $y, 'Nombre:');
            $this->pdf->Line(self::MARGIN + 16, $y + 0.8, self::MARGIN + 120, $y + 0.8);
            $this->pdf->Text(self::MARGIN + 126, $y, 'Fecha:');
            $this->pdf->Line(self::MARGIN + 140, $y + 0.8, self::PAGE_WIDTH - self::MARGIN, $y + 0.8);
        }

        $legend->draw($this->pdf);

        return $y + 12;
    }

    /**
     * Text centered in a square (or, with a height of 0, on a baseline).
     */
    private function centered(string $text, float $x, float $top, float $width, ?float $height = null): void
    {
        $height ??= $width;
        $baseline = $height > 0 ? $top + $height / 2 + $this->fontSize * 0.3528 * 0.36 : $top;
        $this->pdf->Text($x + ($width - $this->pdf->GetStringWidth($text)) / 2, $baseline, $text);
    }

    private function font(string $style, float $size): void
    {
        $this->pdf->SetFont('Helvetica', $style, $size);
        $this->fontSize = $size;
    }

    private static function fullWidth(): float
    {
        return self::PAGE_WIDTH - 2 * self::MARGIN;
    }

    /** FPDF's built-in fonts read Windows-1252. */
    private static function text(string $text): string
    {
        return (string) iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
    }
}

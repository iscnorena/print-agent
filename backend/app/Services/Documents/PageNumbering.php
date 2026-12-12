<?php

namespace App\Services\Documents;

use FPDF;

/**
 * Where and how the counter's "Números de página" tool writes the page numbers.
 */
final readonly class PageNumbering
{
    public const POSITIONS = ['bottom-center' => 'Abajo al centro', 'bottom-right' => 'Abajo a la derecha', 'top-right' => 'Arriba a la derecha'];

    public const FORMATS = ['number' => '1, 2, 3…', 'total' => 'Página 1 de 10'];

    /** Letter paper's short side, in points: sizes below are for it and grow with the page. */
    private const LETTER_WIDTH = 612.0;

    private const FONT_SIZE = 11.0;

    private const SIDE = 45.0;

    private const EDGE = 32.0;

    /**
     * @param  int  $first  the number on the first numbered page
     * @param  bool  $skipCover  leave page 1 without a number
     */
    public function __construct(
        private string $position = 'bottom-center',
        private string $format = 'number',
        private int $first = 1,
        private bool $skipCover = false,
    ) {}

    /**
     * Transparent pages of the given sizes with only the numbers, to put over the document.
     *
     * @param  non-empty-list<array{float, float}>  $sizes  in points
     */
    public function overlay(array $sizes): string
    {
        $pdf = new FPDF('P', 'pt');
        $pdf->SetAutoPageBreak(false);
        $last = $this->first + count($sizes) - 1 - ($this->skipCover ? 1 : 0);

        foreach ($sizes as $index => [$width, $height]) {
            $pdf->AddPage($width > $height ? 'L' : 'P', [$width, $height]);
            if ($this->skipCover && $index === 0) {
                continue;
            }

            $number = $this->first + $index - ($this->skipCover ? 1 : 0);
            $text = (string) iconv('UTF-8', 'windows-1252', $this->format === 'total' ? "Página {$number} de {$last}" : (string) $number);
            $scale = min($width, $height) / self::LETTER_WIDTH;
            $pdf->SetFont('Helvetica', '', self::FONT_SIZE * $scale);
            $textWidth = $pdf->GetStringWidth($text);
            $pdf->Text(
                $this->position === 'bottom-center' ? ($width - $textWidth) / 2 : $width - self::SIDE * $scale - $textWidth,
                $this->position === 'top-right' ? (self::EDGE + self::FONT_SIZE / 2) * $scale : $height - self::EDGE * $scale,
                $text,
            );
        }

        return $pdf->Output('S');
    }
}

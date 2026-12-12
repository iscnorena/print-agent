<?php

namespace App\Services\Documents;

use App\Enums\QrSource;
use App\Models\Business;
use FPDF;

/**
 * A letter-size poster for the counter: the bot's QR inside a chat bubble in the
 * shop's color, readable from the other side of the counter, and the three steps.
 */
class CounterPoster
{
    private const PAGE_WIDTH = 215.9;

    private const MARGIN = 18.0;

    private const STEPS = ['Escanea el código', 'Manda tu archivo o tus fotos', 'Pasa por tus impresiones'];

    private FPDF $pdf;

    public function render(Business $business): string
    {
        $this->pdf = new FPDF('P', 'mm', [self::PAGE_WIDTH, 279.4]);
        $this->pdf->SetAutoPageBreak(false);
        $this->pdf->SetTitle(self::text("Cartel de WhatsApp de {$business->name}"));
        $this->pdf->AddPage();
        [$red, $green, $blue] = sscanf($business->primary_color, '#%02x%02x%02x');

        $this->pdf->SetTextColor(20, 24, 33);
        $this->line('Imprime desde', 'B', 50, 36);
        $this->line('tu WhatsApp', 'B', 50, 55);

        // The bubble: a thick outline, so it costs little ink, with its tail at the left.
        $top = 67.0;
        $side = 124.0;
        $this->pdf->SetFillColor($red, $green, $blue);
        $this->bubble(self::MARGIN, $top, $side, $side, 12.0);
        $this->pdf->SetFillColor(255, 255, 255);
        $this->rounded(self::MARGIN + 5, $top + 5, $side - 10, $side - 10, 8.0);
        QrDrawing::draw($this->pdf, (string) $business->qrLink(QrSource::Counter), self::MARGIN + 14, $top + 14, $side - 28);

        // The steps, beside the bubble.
        $x = self::MARGIN + $side + 9;
        $y = $top + 12;
        foreach (self::STEPS as $index => $step) {
            $this->pdf->SetTextColor($red, $green, $blue);
            $this->pdf->SetFont('Helvetica', 'B', 34);
            $this->pdf->Text($x, $y + 6, (string) ($index + 1));
            $this->pdf->SetTextColor(20, 24, 33);
            $this->pdf->SetFont('Helvetica', 'B', 15);
            $this->pdf->SetXY($x - 1, $y + 10);
            $this->pdf->MultiCell(self::PAGE_WIDTH - $x - 10, 6.6, self::text($step), 0, 'L');
            $y += 42;
        }

        $phone = (string) $business->bot_whatsapp;
        $this->pdf->SetTextColor(74, 82, 97);
        $this->line('O escríbenos al', '', 17, 220);
        $this->pdf->SetTextColor(20, 24, 33);
        $this->line(substr($phone, 0, 3).' '.substr($phone, 3, 3).' '.substr($phone, 6), 'B', 44, 236);
        $this->pdf->SetTextColor($red, $green, $blue);
        $this->line($business->name, 'B', 20, 257);

        return $this->pdf->Output('S');
    }

    /**
     * One line at the left margin, smaller when it would not fit.
     */
    private function line(string $text, string $style, float $size, float $y): void
    {
        $text = self::text($text);
        $this->pdf->SetFont('Helvetica', $style, $size);
        $width = $this->pdf->GetStringWidth($text);
        $room = self::PAGE_WIDTH - 2 * self::MARGIN;
        if ($width > $room) {
            $this->pdf->SetFont('Helvetica', $style, $size * $room / $width);
        }
        $this->pdf->Text(self::MARGIN, $y, $text);
    }

    /**
     * A filled rounded square with a tail at the bottom left, like a chat message.
     */
    private function bubble(float $x, float $y, float $width, float $height, float $radius): void
    {
        $this->rounded($x, $y, $width, $height, $radius);
        // FPDF has no polygons: the tail is a stack of thin, shorter and shorter strips.
        for ($drop = 0.0; $drop < 15.0; $drop += 0.15) {
            $this->pdf->Rect($x + 16, $y + $height + $drop - 0.1, 20 * (1 - $drop / 15), 0.27, 'F');
        }
    }

    /**
     * A filled rectangle with round corners, as thin strips at the corners.
     */
    private function rounded(float $x, float $y, float $width, float $height, float $radius): void
    {
        $this->pdf->Rect($x, $y + $radius, $width, $height - 2 * $radius, 'F');
        for ($step = 0.0; $step < $radius; $step += 0.1) {
            $inset = $radius - sqrt($radius ** 2 - ($radius - $step) ** 2);
            $this->pdf->Rect($x + $inset, $y + $step, $width - 2 * $inset, 0.2, 'F');
            $this->pdf->Rect($x + $inset, $y + $height - $step - 0.2, $width - 2 * $inset, 0.2, 'F');
        }
    }

    /** FPDF's built-in fonts read Windows-1252. */
    private static function text(string $text): string
    {
        return (string) iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
    }
}

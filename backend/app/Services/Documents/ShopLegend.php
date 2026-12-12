<?php

namespace App\Services\Documents;

use App\Models\Business;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use FPDF;

/**
 * The strip at the foot of the sheets the bot makes: who made it, and a QR and
 * number to open the bot's chat. Only for what the bot makes, never on a
 * customer's own file. Black and gray, so it never turns a sheet into color.
 */
final readonly class ShopLegend
{
    /** Where the strip starts on a letter sheet, in mm: nothing else goes below. */
    public const TOP = 259.5;

    private const LEFT = 16.0;

    private const RIGHT = 199.9;

    private const QR_SIZE = 14.0;

    public function __construct(private string $shop, private ?string $phone = null, private ?string $link = null) {}

    public static function for(Business $business): self
    {
        return new self($business->name, $business->bot_whatsapp, $business->botChatLink());
    }

    /**
     * Draw it on the current page of a letter-size document in millimeters.
     */
    public function draw(FPDF $pdf): void
    {
        $pdf->SetDrawColor(190, 190, 190);
        $pdf->SetLineWidth(0.25);
        $pdf->Line(self::LEFT, self::TOP, self::RIGHT, self::TOP);

        $top = self::TOP + 2;
        $x = self::LEFT;
        if ($this->link !== null) {
            // A greeting already written: the customer only taps send.
            $this->qr($pdf, $this->link.'?text=Hola', $x, $top);
            $x += self::QR_SIZE + 4;
        }

        $pdf->SetTextColor(60, 60, 60);
        $pdf->SetFont('Helvetica', 'B', 9.5);
        $pdf->Text($x, $top + 4.2, self::text("Hecho en {$this->shop}"));
        if ($this->phone !== null && $this->link !== null) {
            $pdf->SetFont('Helvetica', '', 9);
            $pdf->Text($x, $top + 8.6, self::text('Pide la tuya por WhatsApp: '.implode(' ', [substr($this->phone, 0, 3), substr($this->phone, 3, 3), substr($this->phone, 6)])));
            $pdf->SetTextColor(115, 115, 115);
            $pdf->SetFont('Helvetica', '', 8);
            $pdf->Text($x, $top + 12.7, self::text('Escanea el código para abrir el chat'));
        }
    }

    private function qr(FPDF $pdf, string $content, float $x, float $y): void
    {
        $matrix = Encoder::encode($content, ErrorCorrectionLevel::M())->getMatrix();
        $modules = $matrix->getWidth();
        $size = self::QR_SIZE / $modules;

        $pdf->SetFillColor(0, 0, 0);
        for ($row = 0; $row < $modules; $row++) {
            for ($col = 0; $col < $modules; $col++) {
                if ($matrix->get($col, $row) === 1) {
                    // A hair wider, so no white lines show between squares.
                    $pdf->Rect($x + $col * $size, $y + $row * $size, $size + 0.01, $size + 0.01, 'F');
                }
            }
        }
    }

    /** FPDF's built-in fonts read Windows-1252. */
    private static function text(string $text): string
    {
        return (string) iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
    }
}

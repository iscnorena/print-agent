<?php

namespace App\Services\Documents;

use App\Enums\QrSource;
use App\Models\Business;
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

    /** Height of the strip, also at the foot of a landscape sheet. */
    public const HEIGHT = 279.4 - self::TOP;

    private const LEFT = 16.0;

    private const QR_SIZE = 14.0;

    public function __construct(private string $shop, private ?string $phone = null, private ?string $link = null) {}

    /**
     * @param  QrSource  $source  what the sheet is, so the reports tell where customers come from
     */
    public static function for(Business $business, QrSource $source): self
    {
        // "Apoyo" shops stay anonymous: only the word, no QR or number.
        if ($business->isSupport()) {
            return new self('Papelería');
        }

        return new self($business->name, $business->botNumber(), $business->qrLink($source));
    }

    /**
     * Draw it at the foot of the current page, portrait or landscape, of a letter-size document in millimeters.
     */
    public function draw(FPDF $pdf): void
    {
        $pdf->SetDrawColor(190, 190, 190);
        $pdf->SetLineWidth(0.25);
        $top = $pdf->GetPageHeight() - self::HEIGHT;
        $pdf->Line(self::LEFT, $top, $pdf->GetPageWidth() - self::LEFT, $top);

        $top += 2;
        $x = self::LEFT;
        if ($this->link !== null) {
            QrDrawing::draw($pdf, $this->link, $x, $top, self::QR_SIZE);
            $x += self::QR_SIZE + 4;
        }

        $pdf->SetTextColor(60, 60, 60);
        $pdf->SetFont('Helvetica', 'B', 9.5);
        $pdf->Text($x, $top + 4.2, self::text($this->link === null && $this->phone === null && $this->shop === 'Papelería' ? 'Papelería' : "Hecho en {$this->shop}"));
        if ($this->phone !== null && $this->link !== null) {
            $pdf->SetFont('Helvetica', '', 9);
            $pdf->Text($x, $top + 8.6, self::text('Pide la tuya por WhatsApp: '.implode(' ', [substr($this->phone, 0, 3), substr($this->phone, 3, 3), substr($this->phone, 6)])));
            $pdf->SetTextColor(115, 115, 115);
            $pdf->SetFont('Helvetica', '', 8);
            $pdf->Text($x, $top + 12.7, self::text('Escanea el código para abrir el chat'));
        }
    }

    /** FPDF's built-in fonts read Windows-1252. */
    private static function text(string $text): string
    {
        return (string) iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
    }
}

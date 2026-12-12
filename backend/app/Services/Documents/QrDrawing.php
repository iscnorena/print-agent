<?php

namespace App\Services\Documents;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use FPDF;

/**
 * Draws a QR code as vector squares on a PDF page.
 */
final class QrDrawing
{
    /**
     * @param  float  $size  side of the code, in the document's unit, without the white margin around
     */
    public static function draw(FPDF $pdf, string $content, float $x, float $y, float $size): void
    {
        // The lowest correction level gives fewer, bigger squares: easier to read small on paper.
        $matrix = Encoder::encode($content, ErrorCorrectionLevel::L())->getMatrix();
        $modules = $matrix->getWidth();
        $side = $size / $modules;

        $pdf->SetFillColor(0, 0, 0);
        for ($row = 0; $row < $modules; $row++) {
            for ($col = 0; $col < $modules; $col++) {
                if ($matrix->get($col, $row) === 1) {
                    // A hair wider, so no white lines show between squares.
                    $pdf->Rect($x + $col * $side, $y + $row * $side, $side + 0.01, $side + 0.01, 'F');
                }
            }
        }
    }
}

<?php

namespace App\Services\Documents;

use App\Enums\OrderFileKind;
use App\Enums\PaperSize;
use App\Exceptions\MediaRejected;

/**
 * The one way a file gets in, whatever the channel: check that it is what it
 * says, turn it into something printable, count its pages and measure their color.
 */
class FilePreparer
{
    public function __construct(private PdfTools $pdfTools, private DocumentConverter $converter, private ImageNormalizer $images) {}

    /**
     * @param  ?int  $convertTimeout  seconds LibreOffice may take, or null for the configured limit
     *
     * @throws MediaRejected when it cannot be printed (the message is for the customer)
     */
    public function prepare(string $contents, string $mime, ?string $filename, ?int $convertTimeout = null): PreparedFile
    {
        $kind = OrderFileKind::fromMime($mime, $filename) ?? throw MediaRejected::unsupported();
        $extension = $kind->extension($mime, $filename);

        if (! self::looksLike($kind, $extension, $contents)) {
            throw MediaRejected::damaged();
        }

        if ($kind === OrderFileKind::Image) {
            $photo = $this->images->normalize($contents);

            return new PreparedFile($kind, $photo['contents'], $photo['extension'], $photo['mime'], null, 1, null, $photo['width'], $photo['height']);
        }

        $pdf = $kind === OrderFileKind::Document ? $this->converter->toPdf($contents, $extension, $convertTimeout) : $contents;
        [$pdf, $pageSize] = $this->fitToLetter($pdf);
        [$pages, $areas] = $this->measure($pdf);

        return new PreparedFile($kind, $contents, $extension, $mime, $pdf, $pages, $areas, pageSize: $pageSize);
    }

    /**
     * Letter documents stay exactly as they came, and so do oficio ones: their paper
     * is chosen when they print. Any other size is fitted whole to letter, so the
     * price, the preview and the print are all of the real sheet.
     *
     * @return array{string, ?PaperSize}
     *
     * @throws MediaRejected when it is damaged or has a password
     */
    private function fitToLetter(string $pdf): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'print-pdf-');
        file_put_contents($path, $pdf);

        try {
            $size = PaperSize::ofPages($this->pdfTools->pageSizes($path, $this->pdfTools->pageCount($path)));
            if ($size === null || $size === PaperSize::Oficio) {
                return [$pdf, $size];
            }
            $fitted = $this->pdfTools->toLetter($path);

            return $fitted === null ? [$pdf, null] : [$fitted, $size];
        } finally {
            @unlink($path);
        }
    }

    /**
     * Page count and color share of each page of a PDF.
     *
     * @return array{int, list<float>}
     *
     * @throws MediaRejected when it is damaged or has a password
     */
    public function measure(string $pdf): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'print-pdf-');
        file_put_contents($path, $pdf);

        try {
            return [$this->pdfTools->pageCount($path), $this->pdfTools->colorAreas($path)];
        } finally {
            @unlink($path);
        }
    }

    /**
     * Cheap check that the bytes really are what the MIME type claims.
     */
    private static function looksLike(OrderFileKind $kind, string $extension, string $contents): bool
    {
        return match ($kind) {
            OrderFileKind::Pdf => str_starts_with($contents, '%PDF-'),
            OrderFileKind::Image => ImageNormalizer::detect($contents) !== null,
            OrderFileKind::Document => DocumentConverter::looksLike($extension, $contents),
        };
    }
}

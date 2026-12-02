<?php

namespace App\Services\Documents;

use App\Enums\OrderFileKind;
use App\Enums\PaperSize;

/**
 * A received file, recognised and ready to print: PDFs and documents carry the
 * PDF with its pages measured; photos are JPEG or PNG and go on sheets later.
 */
final readonly class PreparedFile
{
    /**
     * @param  string  $contents  the file to keep (photos already as JPEG or PNG)
     * @param  ?string  $pdf  what prints (letter or oficio pages), or null for photos
     * @param  ?list<float>  $areas  share of each page in color, or null for photos
     * @param  ?PaperSize  $pageSize  size of its pages when not letter; all but oficio were fitted to letter
     */
    public function __construct(
        public OrderFileKind $kind,
        public string $contents,
        public string $extension,
        public string $mime,
        public ?string $pdf,
        public int $pages,
        public ?array $areas,
        public ?int $width = null,
        public ?int $height = null,
        public ?PaperSize $pageSize = null,
    ) {}

    /**
     * Whether what prints is not the file as received, so both are kept.
     */
    public function isConverted(): bool
    {
        return $this->kind === OrderFileKind::Document || ! in_array($this->pageSize, [null, PaperSize::Oficio], true);
    }
}

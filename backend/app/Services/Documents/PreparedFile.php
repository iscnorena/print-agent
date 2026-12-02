<?php

namespace App\Services\Documents;

use App\Enums\OrderFileKind;

/**
 * A received file, recognised and ready to print: PDFs and documents carry the
 * PDF with its pages measured; photos are JPEG or PNG and go on sheets later.
 */
final readonly class PreparedFile
{
    /**
     * @param  string  $contents  the file to keep (photos already as JPEG or PNG)
     * @param  ?string  $pdf  what prints, or null for photos
     * @param  ?list<float>  $areas  share of each page in color, or null for photos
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
    ) {}
}

<?php

namespace App\Services\Documents;

use App\Enums\PaperSize;

/**
 * What one submission of the customer page or the counter prints: a document,
 * or several photos already placed on sheets.
 */
final readonly class PreparedUpload
{
    /**
     * @param  list<float>  $areas  share of each page in color
     * @param  ?array{contents: string, extension: string}  $original  the file as received, when what prints is a conversion of it
     * @param  int  $blurry  photos too small for their size on the sheet
     */
    public function __construct(
        public string $name,
        public string $pdf,
        public array $areas,
        public ?array $original = null,
        public int $photos = 0,
        public int $blurry = 0,
        public ?PaperSize $resizedFrom = null,
    ) {}

    public function pages(): int
    {
        return count($this->areas);
    }
}

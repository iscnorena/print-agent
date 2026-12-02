<?php

namespace App\Services\Documents;

/**
 * What one submission of the customer page or the counter prints: a document,
 * or several photos already placed on sheets.
 */
final readonly class PreparedUpload
{
    /**
     * @param  list<float>  $areas  share of each page in color
     * @param  ?array{contents: string, extension: string}  $original  Word and the like, kept as received
     * @param  int  $blurry  photos too small for their size on the sheet
     */
    public function __construct(
        public string $name,
        public string $pdf,
        public array $areas,
        public ?array $original = null,
        public int $photos = 0,
        public int $blurry = 0,
    ) {}

    public function pages(): int
    {
        return count($this->areas);
    }
}

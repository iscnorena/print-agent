<?php

namespace App\Services\Orders;

use App\Enums\PaperSize;

/**
 * A PDF of an order as it will print: one of the customer's PDFs, or the
 * sheets made from their photos.
 */
final readonly class Printable
{
    /**
     * @param  string  $path  on the printing disk
     * @param  list<float>  $areas  color share of each page, 0 to 1
     */
    public function __construct(
        public string $name,
        public string $path,
        public array $areas,
        public ?PaperSize $pageSize = null,
    ) {}

    public function pages(): int
    {
        return count($this->areas);
    }
}

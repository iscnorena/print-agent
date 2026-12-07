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
        public ?int $copies = null,
    ) {}

    /**
     * Copies the printer makes of it: its own when the copies are already on
     * its pages (photo sheets), else the order's.
     */
    public function copiesFor(int $orderCopies): int
    {
        return $this->copies ?? max(1, $orderCopies);
    }

    public function pages(): int
    {
        return count($this->areas);
    }
}

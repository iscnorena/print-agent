<?php

namespace App\Services\Orders;

/**
 * What an order costs: one line per printable, times the copies.
 */
final readonly class OrderQuote
{
    /**
     * @param  list<QuoteLine>  $lines
     */
    public function __construct(
        public array $lines,
        public int $copies,
        public int $sides,
    ) {}

    public function perCopy(): float
    {
        return round(array_sum(array_map(fn (QuoteLine $line): float => $line->amount, $this->lines)), 2);
    }

    public function total(): float
    {
        return round($this->perCopy() * $this->copies, 2);
    }

    /**
     * Pesos without decimals when they are whole: "$24", "$24.50".
     */
    public static function money(float $amount): string
    {
        return '$'.(fmod($amount, 1.0) === 0.0 ? number_format($amount, 0) : number_format($amount, 2));
    }
}

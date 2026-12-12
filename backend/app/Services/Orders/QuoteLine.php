<?php

namespace App\Services\Orders;

use App\Enums\PageClass;

/**
 * Price of one printable: for one copy ($amount) and as many as print ($copies).
 */
final readonly class QuoteLine
{
    /**
     * @param  array<string, int>  $counts  pages per PageClass value
     */
    public function __construct(
        public string $name,
        public int $pages,
        public array $counts,
        public float $amount,
        public int $copies = 1,
    ) {}

    public function total(): float
    {
        return round($this->amount * $this->copies, 2);
    }

    /**
     * E.g. "tarea.pdf · 3 págs. (1 color, 2 media hoja color)".
     */
    public function describe(): string
    {
        $pages = $this->pages === 1 ? '1 pág.' : "{$this->pages} págs.";

        $parts = array_filter([
            ($n = $this->counts[PageClass::ColorFull->value] ?? 0) > 0 ? "{$n} color" : null,
            ($n = $this->counts[PageClass::ColorHalf->value] ?? 0) > 0 ? "{$n} media hoja color" : null,
            ($n = $this->counts[PageClass::Gray->value] ?? 0) > 0 ? "{$n} sin color" : null,
        ]);

        $detail = count($parts) > 1 || ! isset($this->counts[PageClass::Gray->value]) ? ' ('.implode(', ', $parts).')' : '';

        return "{$this->name} · {$pages}{$detail}";
    }
}

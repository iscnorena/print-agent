<?php

namespace App\Services\Raffles;

/**
 * What a raffle's number list says: the prize, who it helps, the ticket's price
 * and how many numbers, split into sheets.
 */
final readonly class RaffleList
{
    public const MIN_NUMBERS = 5;

    public const MAX_NUMBERS = 1000;

    /** Up to this many go in one table; more, in two side by side. */
    public const ONE_TABLE = 30;

    /** The most that fit a sheet and can still be written by hand. */
    public const PER_SHEET = 50;

    /** Up to this many, sheets of 30 are used when the numbers split evenly. */
    private const ROOMY = 150;

    public function __construct(
        public string $prize,
        public ?string $cause,
        public ?float $price,
        public int $numbers,
    ) {}

    public function title(): string
    {
        return ($this->cause !== null ? 'Rifa con causa' : 'Rifa')." \"{$this->prize}\"";
    }

    public function priceText(): ?string
    {
        if ($this->price === null) {
            return null;
        }
        $amount = number_format($this->price, fmod($this->price, 1.0) === 0.0 ? 0 : 2);

        return "Costo del boleto \${$amount} ".($this->price === 1.0 ? 'peso' : 'pesos');
    }

    /**
     * How many numbers each sheet has: 150 are 5 sheets of 30, 100 are 2 of 50, 80 are 2 of 40.
     *
     * @return list<int>
     */
    public function sheets(): array
    {
        $size = $this->numbers <= self::ROOMY && $this->numbers % self::ONE_TABLE === 0
            ? self::ONE_TABLE
            : (int) ceil($this->numbers / ceil($this->numbers / self::PER_SHEET));

        $sheets = array_fill(0, intdiv($this->numbers, $size), $size);
        if ($this->numbers % $size > 0) {
            $sheets[] = $this->numbers % $size;
        }

        return $sheets;
    }
}

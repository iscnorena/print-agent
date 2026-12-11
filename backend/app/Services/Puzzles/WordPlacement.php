<?php

namespace App\Services\Puzzles;

/**
 * Where a word sits in a word search: its first letter and the step to the next one.
 */
final readonly class WordPlacement
{
    public function __construct(
        public string $word,
        public int $row,
        public int $col,
        public int $dr,
        public int $dc,
    ) {}

    /**
     * @return list<array{int, int}>
     */
    public function cells(): array
    {
        $cells = [];
        for ($i = 0, $length = mb_strlen($this->word); $i < $length; $i++) {
            $cells[] = [$this->row + $this->dr * $i, $this->col + $this->dc * $i];
        }

        return $cells;
    }
}

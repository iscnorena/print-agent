<?php

namespace App\Services\Puzzles;

/**
 * One word of a crossword, with its number, direction and clue.
 */
final readonly class CrosswordEntry
{
    public function __construct(
        public int $number,
        public bool $across,
        public string $word,
        public string $clue,
        public int $row,
        public int $col,
    ) {}
}

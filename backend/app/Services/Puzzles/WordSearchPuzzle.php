<?php

namespace App\Services\Puzzles;

/**
 * A finished word search: the square of letters and where each word is.
 */
final readonly class WordSearchPuzzle
{
    /**
     * @param  list<list<string>>  $grid  rows of letters
     * @param  list<WordPlacement>  $placements  sorted alphabetically
     */
    public function __construct(
        public int $size,
        public array $grid,
        public array $placements,
    ) {}

    /**
     * The squares that belong to a hidden word, as "row:col" keys.
     *
     * @return array<string, true>
     */
    public function answerCells(): array
    {
        $cells = [];
        foreach ($this->placements as $placement) {
            foreach ($placement->cells() as [$row, $col]) {
                $cells["{$row}:{$col}"] = true;
            }
        }

        return $cells;
    }
}

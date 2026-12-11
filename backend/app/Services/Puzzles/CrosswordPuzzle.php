<?php

namespace App\Services\Puzzles;

/**
 * A finished crossword: which squares hold a letter, and the numbered clues.
 */
final readonly class CrosswordPuzzle
{
    /**
     * @param  list<list<string|null>>  $grid  rows; null where there is no square
     * @param  list<CrosswordEntry>  $entries
     */
    public function __construct(
        public int $rows,
        public int $cols,
        public array $grid,
        public array $entries,
    ) {}

    /**
     * @return list<CrosswordEntry>
     */
    public function across(): array
    {
        return self::sorted(array_filter($this->entries, fn (CrosswordEntry $entry): bool => $entry->across));
    }

    /**
     * @return list<CrosswordEntry>
     */
    public function down(): array
    {
        return self::sorted(array_filter($this->entries, fn (CrosswordEntry $entry): bool => ! $entry->across));
    }

    /**
     * The number printed in each square where a word starts, by "row:col".
     *
     * @return array<string, int>
     */
    public function numbers(): array
    {
        $numbers = [];
        foreach ($this->entries as $entry) {
            $numbers["{$entry->row}:{$entry->col}"] = $entry->number;
        }

        return $numbers;
    }

    /**
     * @param  array<int, CrosswordEntry>  $entries
     * @return list<CrosswordEntry>
     */
    private static function sorted(array $entries): array
    {
        usort($entries, fn (CrosswordEntry $a, CrosswordEntry $b): int => $a->number <=> $b->number);

        return $entries;
    }
}

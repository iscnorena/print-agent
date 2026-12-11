<?php

namespace App\Services\Puzzles;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Builds a crossword: words crossing on shared letters, numbered like in a
 * newspaper, with their clues. Tries several orders and keeps the one that
 * fits the most words in the least room.
 */
class Crossword
{
    public const KIDS = 'kids';

    public const EASY = 'easy';

    public const HARD = 'hard';

    /** Per level: how many words, how long they may be, and the most squares across or down. */
    public const LEVELS = [
        self::KIDS => ['words' => 5, 'min' => 3, 'max' => 7, 'size' => 9],
        self::EASY => ['words' => 7, 'min' => 3, 'max' => 9, 'size' => 13],
        self::HARD => ['words' => 12, 'min' => 3, 'max' => 13, 'size' => 17],
    ];

    private const ATTEMPTS = 40;

    /**
     * @param  array<string, string>  $words  [WORD => clue], in capitals
     * @param  self::KIDS|self::EASY|self::HARD  $level
     */
    public function make(array $words, string $level, ?int $seed = null): CrosswordPuzzle
    {
        $random = new Randomizer($seed === null ? null : new Mt19937($seed));
        ['words' => $count, 'min' => $min, 'max' => $max, 'size' => $size] = self::LEVELS[$level] ?? self::LEVELS[self::EASY];
        $fits = array_values(array_filter(array_keys($words), fn (string $word): bool => mb_strlen($word) >= $min && mb_strlen($word) <= $max));

        $best = null;
        $bestScore = null;
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $placed = $this->place($random->shuffleArray($fits), $count, $size, $random);
            [$rows, $cols] = self::bounds($placed);
            // More words first, then the most square and compact.
            $score = [count($placed), -max($rows, $cols), -($rows * $cols)];
            if ($bestScore === null || $score > $bestScore) {
                $best = $placed;
                $bestScore = $score;
            }
        }

        return self::puzzle($best ?? [], $words);
    }

    /**
     * @param  list<string>  $order
     * @return list<array{word: string, row: int, col: int, across: bool}>
     */
    private function place(array $order, int $count, int $size, Randomizer $random): array
    {
        if ($order === []) {
            return [];
        }

        // The longest of the first few goes in the middle, across.
        $first = array_slice($order, 0, 4);
        usort($first, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $placed = [['word' => $first[0], 'row' => 0, 'col' => 0, 'across' => true]];
        $cells = self::cellsOf($placed);
        $rest = array_values(array_diff($order, [$first[0]]));

        foreach ($rest as $word) {
            if (count($placed) >= $count) {
                break;
            }
            $options = [];
            $letters = mb_str_split($word);
            foreach ($cells as $key => $letter) {
                [$row, $col] = array_map(intval(...), explode(':', $key));
                foreach ($letters as $i => $mine) {
                    if ($mine !== $letter) {
                        continue;
                    }
                    foreach ([true, false] as $across) {
                        $start = $across ? [$row, $col - $i] : [$row - $i, $col];
                        $crossings = self::fit($cells, $letters, $start[0], $start[1], $across);
                        if ($crossings > 0 && self::withinSize([...$placed, ['word' => $word, 'row' => $start[0], 'col' => $start[1], 'across' => $across]], $size)) {
                            $options[] = [$crossings, $start[0], $start[1], $across];
                        }
                    }
                }
            }
            if ($options === []) {
                continue;
            }
            $most = max(array_column($options, 0));
            $options = array_values(array_filter($options, fn (array $option): bool => $option[0] === $most));
            [, $row, $col, $across] = $options[$random->getInt(0, count($options) - 1)];
            $placed[] = ['word' => $word, 'row' => $row, 'col' => $col, 'across' => $across];
            $cells = self::cellsOf($placed);
        }

        return $placed;
    }

    /**
     * How many letters the word would share, or 0 when it cannot go there:
     * a clash, or touching another word side by side or end to end.
     *
     * @param  array<string, string>  $cells
     * @param  list<string>  $letters
     */
    private static function fit(array $cells, array $letters, int $row, int $col, bool $across): int
    {
        [$dr, $dc] = $across ? [0, 1] : [1, 0];
        $length = count($letters);
        if (isset($cells[($row - $dr).':'.($col - $dc)]) || isset($cells[($row + $dr * $length).':'.($col + $dc * $length)])) {
            return 0;
        }

        $crossings = 0;
        foreach ($letters as $i => $letter) {
            $r = $row + $dr * $i;
            $c = $col + $dc * $i;
            $here = $cells["{$r}:{$c}"] ?? null;
            if ($here !== null) {
                if ($here !== $letter) {
                    return 0;
                }
                $crossings++;

                continue;
            }
            // A new letter must not sit beside another word.
            if (isset($cells[($r + $dc).':'.($c + $dr)]) || isset($cells[($r - $dc).':'.($c - $dr)])) {
                return 0;
            }
        }

        return $crossings === $length ? 0 : $crossings;
    }

    /**
     * @param  list<array{word: string, row: int, col: int, across: bool}>  $placed
     * @return array<string, string>
     */
    private static function cellsOf(array $placed): array
    {
        $cells = [];
        foreach ($placed as $entry) {
            foreach (mb_str_split($entry['word']) as $i => $letter) {
                $cells[$entry['across'] ? "{$entry['row']}:".($entry['col'] + $i) : ($entry['row'] + $i).":{$entry['col']}"] = $letter;
            }
        }

        return $cells;
    }

    /**
     * @param  list<array{word: string, row: int, col: int, across: bool}>  $placed
     * @return array{int, int, int, int} rows, cols, top, left
     */
    private static function bounds(array $placed): array
    {
        if ($placed === []) {
            return [0, 0, 0, 0];
        }
        $top = $left = PHP_INT_MAX;
        $bottom = $right = PHP_INT_MIN;
        foreach ($placed as $entry) {
            $length = mb_strlen($entry['word']);
            $top = min($top, $entry['row']);
            $left = min($left, $entry['col']);
            $bottom = max($bottom, $entry['across'] ? $entry['row'] : $entry['row'] + $length - 1);
            $right = max($right, $entry['across'] ? $entry['col'] + $length - 1 : $entry['col']);
        }

        return [$bottom - $top + 1, $right - $left + 1, $top, $left];
    }

    /**
     * @param  list<array{word: string, row: int, col: int, across: bool}>  $placed
     */
    private static function withinSize(array $placed, int $size): bool
    {
        [$rows, $cols] = self::bounds($placed);

        return $rows <= $size && $cols <= $size;
    }

    /**
     * Moved to start at 0:0 and numbered from the top left, row by row.
     *
     * @param  list<array{word: string, row: int, col: int, across: bool}>  $placed
     * @param  array<string, string>  $clues
     */
    private static function puzzle(array $placed, array $clues): CrosswordPuzzle
    {
        [$rows, $cols, $top, $left] = self::bounds($placed);
        $placed = array_map(fn (array $entry): array => [...$entry, 'row' => $entry['row'] - $top, 'col' => $entry['col'] - $left], $placed);

        $grid = array_fill(0, $rows, array_fill(0, $cols, null));
        foreach (self::cellsOf($placed) as $key => $letter) {
            [$row, $col] = array_map(intval(...), explode(':', $key));
            $grid[$row][$col] = $letter;
        }

        usort($placed, fn (array $a, array $b): int => [$a['row'], $a['col']] <=> [$b['row'], $b['col']]);
        $numbers = [];
        $entries = [];
        foreach ($placed as $entry) {
            $key = "{$entry['row']}:{$entry['col']}";
            $numbers[$key] ??= count($numbers) + 1;
            $entries[] = new CrosswordEntry($numbers[$key], $entry['across'], $entry['word'], $clues[$entry['word']] ?? '', $entry['row'], $entry['col']);
        }

        return new CrosswordPuzzle($rows, $cols, $grid, $entries);
    }
}

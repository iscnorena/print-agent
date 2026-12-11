<?php

namespace App\Services\Puzzles;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Builds a word search: the words hidden in a square of letters. Easy ones go
 * only left to right and top to bottom; hard ones also backwards and diagonally.
 */
class WordSearch
{
    /** Letters for the empty squares, roughly as often as they show up in Spanish. */
    private const FILL = 'AAAAABBCCCDDEEEEEFGGHIIIIJLLLMMNNNÑOOOOPPQRRRSSSSTTTUUUVYZ';

    private const EASY_DIRECTIONS = [[0, 1], [1, 0]];

    private const HARD_DIRECTIONS = [[0, 1], [1, 0], [1, 1], [-1, 1], [0, -1], [-1, 0], [-1, -1], [1, -1]];

    private const TRIES_PER_WORD = 300;

    private const ATTEMPTS = 8;

    public const EASY = ['size' => 10, 'words' => 8];

    public const HARD = ['size' => 15, 'words' => 15];

    /**
     * @param  list<string>  $words  in capitals, Ñ allowed
     */
    public function make(array $words, bool $hard, ?int $seed = null): WordSearchPuzzle
    {
        $random = new Randomizer($seed === null ? null : new Mt19937($seed));
        ['size' => $size, 'words' => $count] = $hard ? self::HARD : self::EASY;
        $fits = array_values(array_filter($words, fn (string $word): bool => mb_strlen($word) <= $size));

        $best = null;
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $chosen = array_slice($random->shuffleArray($fits), 0, $count);
            $puzzle = $this->place($chosen, $size, $hard, $random);
            if ($best === null || count($puzzle->placements) > count($best->placements)) {
                $best = $puzzle;
            }
            if (count($puzzle->placements) === count($chosen)) {
                break;
            }
        }

        return $best ?? new WordSearchPuzzle($size, [], []);
    }

    /**
     * @param  list<string>  $words
     */
    private function place(array $words, int $size, bool $hard, Randomizer $random): WordSearchPuzzle
    {
        $grid = array_fill(0, $size, array_fill(0, $size, null));
        $placements = [];
        $directions = $hard ? self::HARD_DIRECTIONS : self::EASY_DIRECTIONS;

        // Longest first: they are the hardest to fit.
        usort($words, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        // Each word first tries its turn of direction, so they do not all end up the same way.
        $turns = $random->shuffleArray($directions);
        foreach ($words as $index => $word) {
            $letters = mb_str_split($word);
            $length = count($letters);
            for ($try = 0; $try < self::TRIES_PER_WORD; $try++) {
                [$dr, $dc] = $try < self::TRIES_PER_WORD / 2
                    ? $turns[$index % count($turns)]
                    : $directions[$random->getInt(0, count($directions) - 1)];
                $row = $random->getInt(0, $size - 1);
                $col = $random->getInt(0, $size - 1);
                $endRow = $row + $dr * ($length - 1);
                $endCol = $col + $dc * ($length - 1);
                if ($endRow < 0 || $endRow >= $size || $endCol < 0 || $endCol >= $size) {
                    continue;
                }
                $fits = true;
                foreach ($letters as $i => $letter) {
                    $cell = $grid[$row + $dr * $i][$col + $dc * $i];
                    if ($cell !== null && $cell !== $letter) {
                        $fits = false;
                        break;
                    }
                }
                if (! $fits) {
                    continue;
                }
                foreach ($letters as $i => $letter) {
                    $grid[$row + $dr * $i][$col + $dc * $i] = $letter;
                }
                $placements[] = new WordPlacement($word, $row, $col, $dr, $dc);
                break;
            }
        }

        $fill = mb_str_split(self::FILL);
        foreach ($grid as $r => $cells) {
            foreach ($cells as $c => $cell) {
                $grid[$r][$c] = $cell ?? $fill[$random->getInt(0, count($fill) - 1)];
            }
        }

        usort($placements, fn (WordPlacement $a, WordPlacement $b): int => strcmp($a->word, $b->word));

        return new WordSearchPuzzle($size, $grid, $placements);
    }
}

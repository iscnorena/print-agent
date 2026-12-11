<?php

use App\Services\Puzzles\Crossword;
use App\Services\Puzzles\CrosswordEntry;
use App\Services\Puzzles\CrosswordPuzzle;
use App\Services\Puzzles\PuzzleSheet;
use App\Services\Puzzles\PuzzleTopics;
use App\Services\Puzzles\WordSearch;

it('finds the topic however it is asked', function (string $text, ?string $topic) {
    expect(app(PuzzleTopics::class)->find($text))->toBe($topic);
})->with([
    ['Animales', 'animales'],
    ['los animales de la granja', 'granja'],
    ['Planetas', 'sistema-solar'],
    ['la independencia de México', 'independencia'],
    ['REVOLUCIÓN', 'revolucion'],
    ['día de muertos', 'muertos'],
    ['física cuántica', null],
    ['', null],
]);

it('has topics that fit both levels of both puzzles', function () {
    foreach (app(PuzzleTopics::class)->all() as $key => $topic) {
        $words = array_keys($topic['words']);
        expect($topic['name'])->not->toBeEmpty()
            ->and(count(array_filter($words, fn (string $word): bool => mb_strlen($word) <= WordSearch::EASY['size'])))->toBeGreaterThanOrEqual(WordSearch::EASY['words'], $key)
            ->and(count($words))->toBeGreaterThanOrEqual(WordSearch::HARD['words'], $key)
            ->and(count(array_filter($words, fn (string $word): bool => mb_strlen($word) <= Crossword::LEVELS[Crossword::KIDS]['max'])))->toBeGreaterThanOrEqual(Crossword::LEVELS[Crossword::KIDS]['words'], $key);
        foreach ($topic['words'] as $word => $clue) {
            expect($word)->toMatch('/^[A-ZÑ]+$/u', "{$key}: {$word}")
                ->and($clue)->not->toBeEmpty();
        }
    }
});

it('hides every word of a word search where it says', function (bool $hard) {
    $words = array_keys(app(PuzzleTopics::class)->get('sistema-solar')['words']);
    $puzzle = app(WordSearch::class)->make($words, $hard, seed: 3);
    $size = $hard ? WordSearch::HARD['size'] : WordSearch::EASY['size'];

    expect($puzzle->size)->toBe($size)
        ->and($puzzle->grid)->toHaveCount($size)
        ->and($puzzle->placements)->toHaveCount($hard ? WordSearch::HARD['words'] : WordSearch::EASY['words']);
    foreach ($puzzle->placements as $placement) {
        $letters = implode('', array_map(fn (array $cell): string => $puzzle->grid[$cell[0]][$cell[1]], $placement->cells()));
        expect($letters)->toBe($placement->word);
        if (! $hard) {
            expect([$placement->dr, $placement->dc])->toBeIn([[0, 1], [1, 0]]);
        }
    }
})->with(['easy' => false, 'hard' => true]);

it('crosses the words of a crossword with their clues and numbers', function (string $level) {
    $topic = app(PuzzleTopics::class)->get('cuerpo');
    $puzzle = app(Crossword::class)->make($topic['words'], $level, seed: 5);
    $settings = Crossword::LEVELS[$level];

    expect($puzzle->entries)->toHaveCount($settings['words'])
        ->and(max($puzzle->rows, $puzzle->cols))->toBeLessThanOrEqual($settings['size'])
        ->and(crosswordIsConnected($puzzle))->toBeTrue();
    foreach ($puzzle->entries as $entry) {
        $letters = '';
        foreach (mb_str_split($entry->word) as $i => $letter) {
            $letters .= $puzzle->grid[$entry->across ? $entry->row : $entry->row + $i][$entry->across ? $entry->col + $i : $entry->col];
        }
        expect($letters)->toBe($entry->word)
            ->and($entry->clue)->toBe($topic['words'][$entry->word])
            ->and($puzzle->numbers()["{$entry->row}:{$entry->col}"])->toBe($entry->number);
    }
    $numbers = array_map(fn (CrosswordEntry $entry): int => $entry->number, $puzzle->across());
    expect($numbers)->toBe(collect($numbers)->sort()->values()->all());
    foreach ($puzzle->entries as $entry) {
        expect(mb_strlen($entry->word))->toBeLessThanOrEqual($settings['max']);
    }
})->with([Crossword::KIDS, Crossword::EASY, Crossword::HARD]);

/**
 * All the squares touch each other: one crossword, not several pieces.
 */
function crosswordIsConnected(CrosswordPuzzle $puzzle): bool
{
    $cells = [];
    foreach ($puzzle->grid as $r => $row) {
        foreach ($row as $c => $letter) {
            if ($letter !== null) {
                $cells["{$r}:{$c}"] = true;
            }
        }
    }
    $seen = [array_key_first($cells) => true];
    $queue = [array_key_first($cells)];
    while ($queue !== []) {
        [$r, $c] = array_map(intval(...), explode(':', array_shift($queue)));
        foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dr, $dc]) {
            $key = ($r + $dr).':'.($c + $dc);
            if (isset($cells[$key]) && ! isset($seen[$key])) {
                $seen[$key] = true;
                $queue[] = $key;
            }
        }
    }

    return count($seen) === count($cells);
}

it('prints each puzzle and its answers on one letter page', function () {
    $topic = app(PuzzleTopics::class)->get('independencia');
    $sheet = app(PuzzleSheet::class);
    $search = app(WordSearch::class)->make(array_keys($topic['words']), true, seed: 1);
    $crossword = app(Crossword::class)->make($topic['words'], Crossword::HARD, seed: 1);
    $kids = app(Crossword::class)->make($topic['words'], Crossword::KIDS, seed: 1);

    foreach ([
        $sheet->wordSearch($search, $topic['name'], 'Papelería Gabbana'),
        $sheet->wordSearch($search, $topic['name'], 'Papelería Gabbana', answers: true),
        $sheet->crossword($crossword, $topic['name'], 'Papelería Gabbana'),
        $sheet->crossword($crossword, $topic['name'], 'Papelería Gabbana', answers: true),
        $sheet->crossword($kids, $topic['name'], 'Papelería Gabbana', wordBank: true),
    ] as $pdf) {
        expect($pdf)->toStartWith('%PDF')
            ->and(preg_match_all('#/Type /Page\b#', $pdf))->toBe(1);
    }
});

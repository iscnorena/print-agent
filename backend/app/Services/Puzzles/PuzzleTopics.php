<?php

namespace App\Services\Puzzles;

use Illuminate\Support\Str;

/**
 * The topics for word searches and crosswords (resources/puzzles/topics.php),
 * found by name or alias however the customer writes them.
 */
class PuzzleTopics
{
    /** Words that say nothing about the topic: "una sopa de letras de los animales". */
    private const FILLER = ['de', 'del', 'la', 'las', 'el', 'los', 'un', 'una', 'y', 'e', 'sobre', 'tema', 'con', 'para', 'por', 'favor', 'porfa', 'me', 'quiero', 'hazme', 'haz', 'necesito', 'en', 'a', 'mi'];

    /** The ones the bot lists first, most asked for at school. */
    public const POPULAR = ['animales', 'cuerpo', 'frutas', 'sistema-solar', 'independencia', 'revolucion', 'estados', 'navidad', 'muertos'];

    /** @var array<string, array{name: string, aliases: list<string>, words: array<string, string>}>|null */
    private ?array $topics = null;

    /**
     * @return array<string, array{name: string, aliases: list<string>, words: array<string, string>}>
     */
    public function all(): array
    {
        return $this->topics ??= require resource_path('puzzles/topics.php');
    }

    /**
     * @return array{name: string, aliases: list<string>, words: array<string, string>}|null
     */
    public function get(string $key): ?array
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * The topic a text asks for ("los animales de la granja" → granja), or null.
     * The longest name or alias whose words are all in the text wins.
     */
    public function find(string $text): ?string
    {
        $words = self::words($text);
        if ($words === []) {
            return null;
        }

        $best = null;
        $bestScore = 0;
        foreach ($this->all() as $key => $topic) {
            foreach ([$key, $topic['name'], ...$topic['aliases']] as $name) {
                $needed = self::words(str_replace('-', ' ', $name));
                if ($needed !== [] && count($needed) > $bestScore && array_diff($needed, $words) === []) {
                    $best = $key;
                    $bestScore = count($needed);
                }
            }
        }

        return $best;
    }

    /**
     * Words without accents, filler or plural endings, so "Planetas" finds "planeta".
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', Str::of($text)->lower()->ascii()->toString(), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_map(
            fn (string $word): string => match (true) {
                strlen($word) > 4 && str_ends_with($word, 'es') => substr($word, 0, -2),
                strlen($word) > 3 && str_ends_with($word, 's') => substr($word, 0, -1),
                default => $word,
            },
            array_filter($words, fn (string $word): bool => ! in_array($word, self::FILLER, true)),
        )));
    }
}

<?php

namespace App\Services\Topics;

use Illuminate\Support\Str;

/**
 * An article's blocks as text to edit in a box: a blank line between
 * paragraphs, "## " before a heading and "### " before a smaller one.
 */
class TopicText
{
    private const MARKS = ['h2' => '## ', 'h3' => '### ', 'p' => ''];

    /**
     * @param  list<array{0: 'p'|'h2'|'h3', 1: string}>  $blocks
     */
    public static function from(array $blocks): string
    {
        return implode("\n\n", array_map(fn (array $block): string => self::MARKS[$block[0]].$block[1], $blocks));
    }

    /**
     * @return list<array{0: 'p'|'h2'|'h3', 1: string}>
     */
    public static function blocks(string $text): array
    {
        $blocks = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = Str::squish($line);
            if (trim($line, '# ') === '') {
                continue;
            }
            $blocks[] = match (true) {
                preg_match('/^###\s*(.+)$/u', $line, $match) === 1 => ['h3', $match[1]],
                preg_match('/^##?\s*(.+)$/u', $line, $match) === 1 => ['h2', $match[1]],
                default => ['p', $line],
            };
        }

        return $blocks;
    }

    /** To compare texts whatever their line ends and spaces. */
    public static function plain(string $text): string
    {
        return self::from(self::blocks($text));
    }
}

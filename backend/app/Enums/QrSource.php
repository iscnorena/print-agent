<?php

namespace App\Enums;

use Illuminate\Support\Str;

/**
 * Where a printed QR that opens the bot's chat is. The chat opens with a message
 * that says it, so the bot knows how the customer arrived.
 */
enum QrSource: string
{
    case Counter = 'counter';
    case WordSearch = 'word-search';
    case Crossword = 'crossword';
    case Monograph = 'monograph';
    case Images = 'images';
    case Raffle = 'raffle';

    public function label(): string
    {
        return match ($this) {
            self::Counter => 'Cartel del mostrador',
            self::WordSearch => 'Sopas de letras',
            self::Crossword => 'Crucigramas',
            self::Monograph => 'Monografías',
            self::Images => 'Hojas de imágenes',
            self::Raffle => 'Listas de rifa',
        };
    }

    /**
     * Letter in the printed link (/q/s): the shorter the link, the bigger the QR's squares.
     * Never change these: they are on paper already.
     */
    public function code(): string
    {
        return match ($this) {
            self::Counter => 'm',
            self::WordSearch => 's',
            self::Crossword => 'c',
            self::Monograph => 'b',
            self::Images => 'i',
            self::Raffle => 'r',
        };
    }

    public static function fromCode(string $code): ?self
    {
        return array_find(self::cases(), fn (self $source): bool => $source->code() === $code);
    }

    /**
     * The message already written when the chat opens.
     */
    public function message(): string
    {
        return "Hola, vi su código en {$this->place()}";
    }

    /**
     * The source named in a customer's message and what else they wrote, or null when it names none.
     *
     * @return array{self, string}|null
     */
    public static function inMessage(string $text): ?array
    {
        foreach (self::cases() as $source) {
            // As written by the link, or retyped without accents.
            $place = strtr(Str::ascii($source->place()), ['grafia' => 'graf(i|í)a', 'imagenes' => 'im(a|á)genes']);
            $pattern = '/(hola[\s,.!]*)?vi su c(o|ó)digo en '.$place.'[\s,.!]*/iu';
            if (preg_match($pattern, $text) === 1) {
                return [$source, trim((string) preg_replace($pattern, '', $text, 1))];
            }
        }

        return null;
    }

    private function place(): string
    {
        return match ($this) {
            self::Counter => 'el mostrador',
            self::WordSearch => 'una sopa de letras',
            self::Crossword => 'un crucigrama',
            self::Monograph => 'una monografía',
            self::Images => 'una hoja de imágenes',
            self::Raffle => 'una lista de rifa',
        };
    }
}

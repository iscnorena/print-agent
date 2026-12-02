<?php

namespace App\Enums;

/**
 * Size of the customer's pages when they are not letter, the usual paper in the printers.
 */
enum PaperSize: string
{
    case A4 = 'a4';

    /** Mexican oficio (21.6 × 34 cm), US legal and folio: the counter chooses oficio paper or letter, smaller. */
    case Oficio = 'oficio';

    case Other = 'otra';

    private const LETTER = [612, 792];

    /** Points (about 2 mm) a page may differ and still be that size. */
    private const TOLERANCE = 6;

    /**
     * What a document's pages are, or null when all of them are letter already.
     *
     * @param  list<array{float, float}>  $pages  width and height in points
     */
    public static function ofPages(array $pages): ?self
    {
        $sizes = array_filter(array_map(self::ofPage(...), $pages));

        return match (true) {
            $sizes === [] => null,
            in_array(self::Oficio, $sizes, true) => self::Oficio,
            in_array(self::Other, $sizes, true) => self::Other,
            default => self::A4,
        };
    }

    /**
     * @param  array{float, float}  $page
     */
    private static function ofPage(array $page): ?self
    {
        [$short, $long] = [min($page), max($page)];
        $is = fn (float $width, float $height): bool => abs($short - $width) <= self::TOLERANCE && abs($long - $height) <= self::TOLERANCE;

        return match (true) {
            $is(...self::LETTER) => null,
            $is(595.3, 841.9) => self::A4,
            abs($short - self::LETTER[0]) <= self::TOLERANCE && $long >= 920 && $long <= 1020 => self::Oficio,
            default => self::Other,
        };
    }
}

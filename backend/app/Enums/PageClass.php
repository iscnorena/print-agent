<?php

namespace App\Enums;

/**
 * How a page is charged. The whole file prints as the customer chose, color or not.
 */
enum PageClass: string
{
    /** Black and white order, or a page with no real color on it. */
    case Gray = 'gray';

    /** Color on half the page or less. */
    case ColorHalf = 'color_half';

    /** Color on more than half the page. */
    case ColorFull = 'color_full';

    /**
     * @param  float  $area  share of the page in color, 0 to 1
     */
    public static function of(float $area, bool $colorOrder): self
    {
        return match (true) {
            ! $colorOrder, $area < config('documents.min_color_area') => self::Gray,
            $area <= config('documents.half_page_area') => self::ColorHalf,
            default => self::ColorFull,
        };
    }
}

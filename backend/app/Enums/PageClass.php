<?php

namespace App\Enums;

/**
 * How a page prints and is charged.
 */
enum PageClass: string
{
    /** Black and white, or no real color on it: printed in grayscale. */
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

    public function printsInColor(): bool
    {
        return $this !== self::Gray;
    }
}

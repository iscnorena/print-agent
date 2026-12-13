<?php

namespace App\Services\Documents;

use FPDF;

/**
 * FPDF with filled rectangles of round corners, which it lacks.
 */
class RoundedPdf extends FPDF
{
    /** How far a Bézier's handles go to draw a quarter of a circle. */
    private const ARC = 0.5523;

    public function roundedRect(float $x, float $y, float $width, float $height, float $radius): void
    {
        $handle = $radius * (1 - self::ARC);
        [$right, $bottom] = [$x + $width, $y + $height];

        $this->_out(implode(' ', [
            $this->points('m', [$x + $radius, $y]),
            $this->points('l', [$right - $radius, $y]),
            $this->points('c', [$right - $handle, $y], [$right, $y + $handle], [$right, $y + $radius]),
            $this->points('l', [$right, $bottom - $radius]),
            $this->points('c', [$right, $bottom - $handle], [$right - $handle, $bottom], [$right - $radius, $bottom]),
            $this->points('l', [$x + $radius, $bottom]),
            $this->points('c', [$x + $handle, $bottom], [$x, $bottom - $handle], [$x, $bottom - $radius]),
            $this->points('l', [$x, $y + $radius]),
            $this->points('c', [$x, $y + $handle], [$x + $handle, $y], [$x + $radius, $y]),
            'f',
        ]));
    }

    /**
     * @param  array{float, float}  ...$points
     */
    private function points(string $operator, array ...$points): string
    {
        $numbers = array_map(fn (array $point): string => sprintf('%.2F %.2F', $point[0] * $this->k, ($this->h - $point[1]) * $this->k), $points);

        return implode(' ', $numbers)." {$operator}";
    }
}

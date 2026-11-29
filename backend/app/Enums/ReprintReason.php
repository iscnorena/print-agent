<?php

namespace App\Enums;

/**
 * Why the counter printed something again, for the waste report.
 */
enum ReprintReason: string
{
    case Jam = 'jam';
    case Smudged = 'smudged';
    case NoInk = 'no_ink';
    case OperatorError = 'operator_error';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Jam => 'Atasco de papel',
            self::Smudged => 'Hoja manchada',
            self::NoInk => 'Sin tinta',
            self::OperatorError => 'Error del operador',
            self::Other => 'Otro',
        };
    }
}

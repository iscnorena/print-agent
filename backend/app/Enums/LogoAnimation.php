<?php

namespace App\Enums;

/**
 * Values are the worker's own names for them.
 */
enum LogoAnimation: string
{
    case Draw = 'trazo';

    case Pieces = 'piezas';

    case Drop = 'caida';

    case Reveal = 'revelado';

    case Shine = 'brillo';

    /**
     * Title for WhatsApp lists, up to 24 characters.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draw => 'Se dibuja',
            self::Pieces => 'Aparece por piezas',
            self::Drop => 'Cae en su lugar',
            self::Reveal => 'Se revela',
            self::Shine => 'Con brillo',
        };
    }

    /**
     * Drawing the outline needs the logo's vectors.
     */
    public function needsSvg(): bool
    {
        return $this === self::Draw;
    }
}

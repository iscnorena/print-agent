<?php

namespace App\Enums;

/**
 * Who the bot offers one of its extras to.
 */
enum ModuleLevel: string
{
    case Off = 'off';
    case Beta = 'beta';
    case On = 'on';

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Apagado',
            self::Beta => 'Solo betatesters',
            self::On => 'Todos',
        };
    }
}

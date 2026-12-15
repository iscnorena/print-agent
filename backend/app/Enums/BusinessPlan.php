<?php

namespace App\Enums;

/**
 * What a shop has on the platform. "Apoyo" shops live inside the shop whose bot
 * serves them and stay anonymous on what the bot makes; "Paquete" shops have their
 * own address and their name on everything.
 */
enum BusinessPlan: string
{
    case Support = 'support';
    case Package = 'package';

    public function label(): string
    {
        return match ($this) {
            self::Support => 'Apoyo',
            self::Package => 'Paquete',
        };
    }
}

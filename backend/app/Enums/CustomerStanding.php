<?php

namespace App\Enums;

/**
 * Whether a customer comes for what they order, from the orders they already
 * picked up or left behind (the one waiting now does not count).
 */
enum CustomerStanding: string
{
    /** Nothing picked up or left behind yet. */
    case New = 'new';

    /** Picked up every order. */
    case Reliable = 'reliable';

    /** Left one order behind, picked up or not the rest. */
    case Sometimes = 'sometimes';

    /** Left two or more behind and never picked one up. */
    case Never = 'never';

    public static function fromCounts(int $pickedUp, int $leftBehind): self
    {
        return match (true) {
            $leftBehind === 0 && $pickedUp === 0 => self::New,
            $leftBehind === 0 => self::Reliable,
            $pickedUp === 0 && $leftBehind >= 2 => self::Never,
            default => self::Sometimes,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::New => 'Nuevo',
            self::Reliable => 'Sí pasa',
            self::Sometimes => 'A veces',
            self::Never => 'No pasa',
        };
    }

    /**
     * What the color means, for the legend.
     */
    public function meaning(): string
    {
        return match ($this) {
            self::New => 'primer pedido',
            self::Reliable => 'recoge todos sus pedidos',
            self::Sometimes => 'ha dejado alguno sin recoger',
            self::Never => 'deja sus pedidos y no ha recogido ninguno',
        };
    }
}

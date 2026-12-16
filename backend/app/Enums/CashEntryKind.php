<?php

namespace App\Enums;

/**
 * What a cashier sends during a shift.
 */
enum CashEntryKind: string
{
    case Sale = 'sale';
    // Taken out of the drawer: the cashier's pay, bags, a taxi…
    case Payment = 'payment';
    case Refund = 'refund';

    public function label(): string
    {
        return match ($this) {
            self::Sale => 'Venta',
            self::Payment => 'Pago',
            self::Refund => 'Devolución',
        };
    }
}

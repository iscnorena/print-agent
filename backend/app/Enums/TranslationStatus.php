<?php

namespace App\Enums;

enum TranslationStatus: string
{
    /** Files are still arriving. */
    case Collecting = 'collecting';

    /** The customer has the price and has not accepted yet. */
    case Quoted = 'quoted';

    case AwaitingPayment = 'awaiting_payment';

    case InProgress = 'in_progress';

    /** Translated, but the customer has not received it. */
    case Ready = 'ready';

    case Delivered = 'delivered';

    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Collecting, self::Quoted => 'Sin confirmar',
            self::AwaitingPayment => 'Por pagar',
            self::InProgress => 'Por traducir',
            self::Ready => 'Lista',
            self::Delivered => 'Entregada',
            self::Cancelled => 'Cancelada',
        };
    }

    /**
     * @return list<self>
     */
    public static function drafts(): array
    {
        return [self::Collecting, self::Quoted];
    }
}

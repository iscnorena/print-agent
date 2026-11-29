<?php

namespace App\Enums;

enum OrderStatus: string
{
    /** Files are still arriving; new ones join this order. */
    case Collecting = 'collecting';

    /** The bot is asking for options (copies, color, images per sheet). */
    case Quoting = 'quoting';

    /** The customer accepted: it has a folio and print jobs. */
    case Confirmed = 'confirmed';

    case Cancelled = 'cancelled';

    case Expired = 'expired';

    /**
     * Statuses in which the customer can still add files or change options.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Collecting, self::Quoting];
    }
}

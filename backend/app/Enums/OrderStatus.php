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

    /**
     * The customer stopped answering for 24 hours. Files are kept, so writing
     * again (before they are deleted) picks the order up where it was.
     */
    case Abandoned = 'abandoned';

    case Cancelled = 'cancelled';

    /** Abandoned for too long: its files were deleted. */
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

    /**
     * Statuses a customer's new message continues instead of starting a new order.
     *
     * @return list<self>
     */
    public static function resumable(): array
    {
        return [...self::open(), self::Abandoned];
    }
}

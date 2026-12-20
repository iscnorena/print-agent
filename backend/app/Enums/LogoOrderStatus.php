<?php

namespace App\Enums;

enum LogoOrderStatus: string
{
    /** The customer asked for one and has not sent the logo. */
    case AwaitingLogo = 'awaiting_logo';

    /** Which animation? */
    case Choosing = 'choosing';

    /** A sample is being made. */
    case Rendering = 'rendering';

    /** They have a sample and have not said if they want it. */
    case Sampled = 'sampled';

    /** They want it: to be paid. */
    case Chosen = 'chosen';

    /** Its videos without the watermark are being made or waiting to go out. */
    case Paid = 'paid';

    case Delivered = 'delivered';

    case Cancelled = 'cancelled';

    /**
     * Still being put together in the chat.
     *
     * @return list<self>
     */
    public static function drafts(): array
    {
        return [self::AwaitingLogo, self::Choosing, self::Rendering, self::Sampled];
    }

    public function takesLogo(): bool
    {
        return $this === self::AwaitingLogo || $this === self::Choosing;
    }
}

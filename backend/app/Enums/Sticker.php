<?php

namespace App\Enums;

/**
 * The moments the bot adds a sticker to what it says. Each is a file of the shop's
 * set: resources/stickers/<set>/<value>.webp, 512 x 512 and under 100 KB.
 */
enum Sticker: string
{
    /** The customer confirmed the order. */
    case Received = 'received';

    /** The shop got the payment of a translation or a logo. */
    case Paid = 'paid';

    /** The order came out of the printer. */
    case Thanks = 'thanks';

    /** The customer said thanks. */
    case Hello = 'hello';
}

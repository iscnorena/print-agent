<?php

namespace App\Enums;

enum UserRole: string
{
    /** Runs the platform: manages every business, its name and color. */
    case Superadmin = 'superadmin';

    /** Works the counter of one business. */
    case Operator = 'operator';

    /** Works the counter with only the menus the shop turned on for its cashiers. */
    case Cashier = 'cashier';
}

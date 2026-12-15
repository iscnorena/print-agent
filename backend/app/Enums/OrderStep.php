<?php

namespace App\Enums;

/**
 * The question the bot is waiting an answer for, while an order is quoting.
 */
enum OrderStep: string
{
    case ImagesPerSheet = 'images_per_sheet';
    case ImagesPerSheetOther = 'images_per_sheet_other';
    case Color = 'color';
    case Copies = 'copies';
    case CopiesOther = 'copies_other';
    case Review = 'review';
    case Change = 'change';
    case Paper = 'paper';
    case Pickup = 'pickup';
}

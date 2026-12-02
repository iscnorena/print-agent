<?php

namespace App\Enums;

/**
 * Sheet loaded in the printer for a job.
 */
enum Paper: string
{
    case Letter = 'letter';

    /** Mexican oficio, 21.6 × 34 cm. Someone has to load it by hand. */
    case Oficio = 'oficio';
}

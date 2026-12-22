<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A CLABE: 18 digits whose last one checks the others, so a mistyped one never reaches a customer.
 */
class Clabe implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid($value)) {
            $fail('Revisa la CLABE: son 18 dígitos y alguno no coincide.');
        }
    }

    public static function isValid(string $clabe): bool
    {
        if (preg_match('/^\d{18}$/', $clabe) !== 1) {
            return false;
        }
        $sum = 0;
        foreach (str_split(substr($clabe, 0, 17)) as $i => $digit) {
            $sum += ((int) $digit * [3, 7, 1][$i % 3]) % 10;
        }

        return (10 - $sum % 10) % 10 === (int) $clabe[17];
    }
}

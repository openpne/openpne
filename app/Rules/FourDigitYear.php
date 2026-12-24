<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Beside `date`, for a date that is stored. A browser's date field takes a year of five digits, which PHP
 * reads as a time of day (12025-05-03 is 2005-05-03 12:02). Written so that PHP reads it as the year, SQLite
 * stores a date that cannot be read back.
 */
class FourDigitYear implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $date = is_string($value) ? date_create($value) : false;
        if ($date === false) {
            return; // `date` says so
        }

        if (preg_match('/^\s*(?:[+@-]|\d{5,}-)/', $value) === 1 || preg_match('/^\d{4}$/', $date->format('Y')) !== 1) {
            $fail('validation.date')->translate();
        }
    }
}

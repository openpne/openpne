<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\MisplacedDots;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;

/**
 * Laravel's `email` rule, passing misplaced dots too, for a form that looks up an address already
 * stored; a new one takes NewEmailAddress. Says nothing of whether the address is registered.
 */
class MailableEmailAddress implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $address = is_string($value) ? MisplacedDots::quoted($value) : $value;

        if (Validator::make(['email' => $address], ['email' => ['email', 'not_regex:/\s/']])->fails()) {
            $fail('validation.email')->translate();
        }
    }
}

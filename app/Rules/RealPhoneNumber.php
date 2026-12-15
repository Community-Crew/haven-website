<?php

namespace App\Rules;

use App\Support\Phone;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * See Phone::isReal(). Fails with `invalid_phone`, which the app shows as
 * its own message.
 */
class RealPhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Phone::isReal($value)) {
            $fail('invalid_phone');
        }
    }
}

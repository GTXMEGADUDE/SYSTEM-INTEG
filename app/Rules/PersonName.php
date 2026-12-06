<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PersonName implements ValidationRule
{
    public static function normalize(string $value): string
    {
        return preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('Enter a valid name.');

            return;
        }

        $name = self::normalize($value);
        if (! is_string($name) || ! preg_match('/^[\p{L}\p{M}\p{N}]+(?:[ .,\x27’&()\-]+[\p{L}\p{M}\p{N}]+)*\.?$/u', $name)) {
            $fail('Enter a name using standard name characters.');
        }
    }
}

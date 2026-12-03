<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use IPTools\Range;
use Throwable;

class IpRange implements ValidationRule
{
    /**
     * Blank entries are not a usable IP restriction either, so they must not skip this rule.
     */
    public bool $implicit = true;

    /**
     * Check that the value is something the API key IP restriction can be matched against.
     * AuthenticateIPAccess parses the stored value the same way on every request.
     *
     * @param  Closure(string):PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value)) {
            $fail('The :attribute must be a string.');

            return;
        }

        try {
            $valid = Range::parse($value)->valid();
        } catch (Throwable) {
            $valid = false;
        }

        if (!$valid) {
            $fail('"' . $value . '" is not a valid IP address or CIDR range.');
        }
    }
}

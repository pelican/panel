<?php

namespace App\Rules;

use App\Services\Helpers\PublicAddressResolver;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A http(s) link whose host only resolves to public addresses.
 */
class PublicUrl implements ValidationRule
{
    /**
     * @param  Closure(string):PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || !Container::getInstance()->make(PublicAddressResolver::class)->isPublic($value)) {
            $fail('validation.public_url')->translate();
        }
    }
}

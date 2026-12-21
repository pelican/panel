<?php

namespace App\Rules;

use App\Helpers\OutboundUrlGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;

/**
 * Tells users early that an endpoint won't be delivered to. Host names are only looked up
 * when a webhook is delivered, what they resolve to can change after saving.
 */
class WebhookEndpoint implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $host = is_string($value) ? strtolower(trim((string) parse_url($value, PHP_URL_HOST), '[]')) : '';
        $isLocal = $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false;

        if (!Str::isUrl($value, ['http', 'https'])
            || ($isLocal && App::make(OutboundUrlGuard::class)->resolve($value, config('panel.webhook.allowed_hosts', [])) === null)) {
            $fail(trans('admin/webhook.endpoint_not_allowed'));
        }
    }
}

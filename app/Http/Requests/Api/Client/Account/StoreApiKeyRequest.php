<?php

namespace App\Http\Requests\Api\Client\Account;

use App\Http\Requests\Api\Client\ClientApiRequest;
use App\Models\ApiKey;
use App\Rules\IpRange;
use Illuminate\Contracts\Validation\ValidationRule;

class StoreApiKeyRequest extends ClientApiRequest
{
    /** @return array<array-key, string|array<string|ValidationRule>> */
    public function rules(): array
    {
        $rules = ApiKey::getRules();

        return [
            /** Note describing what the key is for. */
            'description' => $rules['memo'],
            /** IP addresses the key may be used from. Leave empty to allow any address. */
            'allowed_ips' => [...$rules['allowed_ips'], 'max:50'],
            /** An IPv4 or IPv6 address the key may be used from. */
            'allowed_ips.*' => ['bail', 'string', new IpRange()],
        ];
    }
}

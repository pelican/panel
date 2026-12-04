<?php

namespace App\Models\Traits;

use App\Exceptions\DisplayException;
use App\Extensions\Laravel\Sanctum\NewAccessToken;
use App\Models\ApiKey;
use App\Models\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\Sanctum;

/**
 * @mixin Model
 */
trait HasAccessTokens
{
    use HasApiTokens {
        tokens as private _tokens;
        createToken as private _createToken;
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(Sanctum::$personalAccessTokenModel);
    }

    /**
     * @param  ?string[]  $ips
     *
     * @throws DisplayException
     */
    public function createToken(?string $memo, ?array $ips): NewAccessToken
    {
        // Demo accounts are shared publicly, a key would outlive the visitor who created it.
        throw_if(config('panel.demo'), new DisplayException('API keys cannot be created on the demo.'));

        // Only enforce the account key limit when one is configured.
        $limit = config('panel.api.key_limit');
        throw_if(filled($limit) && $this->tokens()->where('key_type', ApiKey::TYPE_ACCOUNT)->count() >= (int) $limit, new DisplayException('You have reached the account limit for number of API keys.'));

        /** @var ApiKey $token */
        $token = $this->tokens()->forceCreate([
            'user_id' => $this->id,
            'key_type' => ApiKey::TYPE_ACCOUNT,
            'identifier' => ApiKey::generateTokenIdentifier(ApiKey::TYPE_ACCOUNT),
            'token' => $plain = Str::random(ApiKey::KEY_LENGTH),
            'memo' => $memo ?? '',
            'allowed_ips' => $ips ?? [],
        ]);

        return new NewAccessToken($token, $plain);
    }
}

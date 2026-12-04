<?php

namespace App\Data\Api\Client;

use App\Data\Api\ApiResource;
use App\Models\User;
use Spatie\LaravelData\Attributes\MapOutputName;

/**
 * The account as shown to its own user. Unlike UserData this includes the admin and
 * 2FA state, so it must never be used to describe an account to somebody else.
 */
final class AccountData extends ApiResource
{
    public function __construct(
        public string $uuid,
        public string $username,
        public string $email,
        public ?string $language,
        public string $image,
        public bool $admin,
        public bool $root_admin,
        #[MapOutputName('2fa_enabled')]
        public bool $two_factor_enabled,
        public string $created_at,
        public string $updated_at,
    ) {}

    public static function getResourceName(): string
    {
        return User::RESOURCE_NAME;
    }

    public static function fromModel(User $model): static
    {
        $user = UserData::fromModel($model);

        return new self(
            uuid: $user->uuid,
            username: $user->username,
            email: $user->email,
            language: $user->language,
            image: $user->image,
            admin: $model->isRootAdmin(), // deprecated, use "root_admin"
            root_admin: $model->isRootAdmin(),
            two_factor_enabled: filled($model->mfa_app_secret),
            created_at: $user->created_at,
            updated_at: $user->updated_at,
        );
    }
}

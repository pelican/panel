<?php

namespace App\Data\Api\Client;

use App\Data\Api\ApiResource;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * A user as shown to other users of the API, e.g. as a subuser or as the actor of an
 * activity log entry. The admin and 2FA state of an account is only reported to the
 * account itself, see AccountData.
 */
final class UserData extends ApiResource
{
    public function __construct(
        public string $uuid,
        public string $username,
        public string $email,
        public ?string $language,
        public string $image,
        public string $created_at,
        public string $updated_at,
    ) {}

    public static function getResourceName(): string
    {
        return User::RESOURCE_NAME;
    }

    public static function fromModel(User $model): static
    {
        return new self(
            uuid: $model->uuid,
            username: $model->username,
            email: $model->email,
            language: $model->language,
            image: 'https://gravatar.com/avatar/' . md5(Str::lower($model->email)), // deprecated
            created_at: self::formatTimestamp($model->created_at),
            updated_at: self::formatTimestamp($model->updated_at),
        );
    }
}

<?php

namespace App\Data\Api\Client;

use App\Data\Api\ApiResource;
use App\Models\Subuser;

final class SubuserData extends ApiResource
{
    /**
     * @param  string[]  $permissions
     */
    public function __construct(
        public string $uuid,
        public string $username,
        public string $email,
        public ?string $language,
        public string $image,
        public string $created_at,
        public string $updated_at,
        public array $permissions,
    ) {}

    public static function getResourceName(): string
    {
        return Subuser::RESOURCE_NAME;
    }

    public static function fromModel(Subuser $model): static
    {
        $user = UserData::fromModel($model->user);

        return new self(
            uuid: $user->uuid,
            username: $user->username,
            email: $user->email,
            language: $user->language,
            image: $user->image,
            created_at: $user->created_at,
            updated_at: $user->updated_at,
            permissions: $model->permissions,
        );
    }
}

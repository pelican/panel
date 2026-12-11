<?php

namespace App\Events\Auth;

use App\Events\Event;
use App\Extensions\OAuth\OAuthSchemaInterface;
use App\Models\User;
use Laravel\Socialite\Contracts\User as OAuthUser;

/**
 * Fired when a user signs in through an OAuth provider, with the provider's profile,
 * so listeners can sync things like the user's avatar or name.
 */
class OAuthLoggedIn extends Event
{
    public function __construct(
        public User $user,
        public OAuthSchemaInterface $schema,
        public OAuthUser $oauthUser,
    ) {}
}

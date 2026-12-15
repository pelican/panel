<?php

namespace App\Extensions\OAuth;

use App\Events\Auth\OAuthLoggedIn;
use App\Models\User;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Illuminate\Contracts\Encryption\DecryptException;
use Laravel\Socialite\Contracts\User as OAuthUser;

/**
 * Signs users in after their OAuth provider confirmed who they are. Users with 2FA are held
 * in the session until they complete the challenge on the login page.
 */
class OAuthLoginService
{
    private const SESSION_KEY = 'oauth_login';

    private const LIFETIME_SECONDS = 600;

    public function __construct(private readonly OAuthService $oauthService) {}

    public function needsChallenge(User $user): bool
    {
        return MultiFactorChallenge::make()->hasEnabledProviders($user);
    }

    /**
     * Nothing about the user changes until the challenge is completed, so the account is not linked yet either.
     */
    public function hold(User $user, OAuthSchemaInterface $schema, OAuthUser $oauthUser, bool $link): void
    {
        session()->put(self::SESSION_KEY, [
            'user' => $user->id,
            'driver' => $schema->getId(),
            // Encrypted, because the profile contains the provider's access token
            'oauth_user' => encrypt($oauthUser),
            'link' => $link,
            'at' => now()->timestamp,
        ]);
    }

    /**
     * The held login, or null when there is none, it expired or the provider may no longer sign this user in.
     *
     * @return array{user: User, schema: OAuthSchemaInterface, oauthUser: OAuthUser, link: bool}|null
     */
    public function getHeld(): ?array
    {
        $held = session()->get(self::SESSION_KEY);

        if (!is_array($held) || now()->timestamp - $held['at'] > self::LIFETIME_SECONDS) {
            return null;
        }

        $schema = $this->oauthService->get($held['driver']);
        if (!$schema?->isEnabled()) {
            return null;
        }

        try {
            $oauthUser = decrypt($held['oauth_user']);
        } catch (DecryptException) {
            return null;
        }

        // The account can be unlinked or get another email while the challenge is open
        $user = User::whereKey($held['user'])
            ->when(
                $held['link'],
                fn ($query) => $query->where('email', $oauthUser->getEmail()),
                fn ($query) => $query->whereJsonContains('oauth->' . $schema->getId(), $oauthUser->getId()),
            )
            ->first();

        if (!$user || ($held['link'] && !$schema->shouldLinkMissingUser($user, $oauthUser))) {
            return null;
        }

        return ['user' => $user, 'schema' => $schema, 'oauthUser' => $oauthUser, 'link' => $held['link']];
    }

    /**
     * Only call this for users that need no challenge or have completed it.
     */
    public function login(User $user, OAuthSchemaInterface $schema, OAuthUser $oauthUser, bool $link): void
    {
        session()->forget(self::SESSION_KEY);

        if ($link) {
            $user = $this->oauthService->linkUser($user, $schema, $oauthUser);
        }

        auth()->guard()->login($user, true);

        event(new OAuthLoggedIn($user, $schema, $oauthUser));
    }
}

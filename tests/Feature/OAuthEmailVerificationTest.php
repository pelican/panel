<?php

use App\Models\User;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as OAuthUser;
use SocialiteProviders\Authentik\Provider as AuthentikProvider;
use SocialiteProviders\Discord\Provider as DiscordProvider;

/**
 * @param  array<string, mixed>  $raw
 */
function fakeOAuthUser(string $driver, string $providerClass, array $raw): void
{
    $oauthUser = (new OAuthUser())->setRaw($raw)->map([
        'id' => $raw['id'],
        'nickname' => 'oauth-user',
        'email' => $raw['email'],
        ...array_intersect_key($raw, ['email_verified' => true]),
    ]);

    $provider = Mockery::mock($providerClass);
    $provider->shouldReceive('user')->andReturn($oauthUser);

    Socialite::shouldReceive('driver')->with($driver)->andReturn($provider);
}

function enableOAuthAutoLink(string $driver): void
{
    $id = strtoupper($driver);

    config()->set("extensions.OAUTH_{$id}_ENABLED", true);
    config()->set("extensions.OAUTH_{$id}_SHOULD_LINK_MISSING_USERS", true);
}

it('does not link a user by an email the provider reports as unverified', function (mixed $verified): void {
    enableOAuthAutoLink('authentik');
    /** @var User $user */
    $user = User::factory()->create(['email' => 'victim@example.com']);
    fakeOAuthUser('authentik', AuthentikProvider::class, ['id' => 'attacker', 'email' => 'victim@example.com', 'email_verified' => $verified]);

    $this->get('/auth/oauth/callback/authentik')->assertRedirect(route('auth.login'));

    $this->assertGuest();
    expect($user->refresh()->oauth)->not->toHaveKey('authentik');
})->with([false, 'false', 0]);

it('links a user by an email the provider reports as verified', function (): void {
    enableOAuthAutoLink('authentik');
    /** @var User $user */
    $user = User::factory()->create(['email' => 'user@example.com']);
    fakeOAuthUser('authentik', AuthentikProvider::class, ['id' => 'abc', 'email' => 'user@example.com', 'email_verified' => true]);

    $this->get('/auth/oauth/callback/authentik')->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->oauth)->toHaveKey('authentik', 'abc');
});

it('does not link a user by an unverified discord email', function (array $raw): void {
    enableOAuthAutoLink('discord');
    /** @var User $user */
    $user = User::factory()->create(['email' => 'victim@example.com']);
    fakeOAuthUser('discord', DiscordProvider::class, ['id' => '123', 'email' => 'victim@example.com', ...$raw]);

    $this->get('/auth/oauth/callback/discord')->assertRedirect(route('auth.login'));

    $this->assertGuest();
    expect($user->refresh()->oauth)->not->toHaveKey('discord');
})->with([
    'unverified' => [['verified' => false]],
    'flag missing' => [[]],
]);

it('links a user by a verified discord email', function (): void {
    enableOAuthAutoLink('discord');
    /** @var User $user */
    $user = User::factory()->create(['email' => 'user@example.com']);
    fakeOAuthUser('discord', DiscordProvider::class, ['id' => '123', 'email' => 'user@example.com', 'verified' => true]);

    $this->get('/auth/oauth/callback/discord')->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->oauth)->toHaveKey('discord', '123');
});

it('reads each provider\'s own email verification flag before linking', function (string $driver, array $raw, bool $links): void {
    enableOAuthAutoLink($driver);
    /** @var User $user */
    $user = User::factory()->create(['email' => 'user@example.com']);

    // Built like the real providers: the flag only lives in the raw response, never as a mapped property.
    $oauthUser = (new OAuthUser())->setRaw($raw)->map(['id' => 'abc', 'nickname' => 'oauth-user', 'email' => 'user@example.com']);
    $provider = Mockery::mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($oauthUser);
    Socialite::shouldReceive('driver')->with($driver)->andReturn($provider);

    $response = $this->get("/auth/oauth/callback/$driver");

    if ($links) {
        $response->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        expect($user->refresh()->oauth)->toHaveKey($driver, 'abc');
    } else {
        $response->assertRedirect(route('auth.login'));
        $this->assertGuest();
        expect($user->refresh()->oauth)->not->toHaveKey($driver);
    }
})->with([
    // OpenID Connect style `email_verified`: must be present and true
    'authentik verified' => ['authentik', ['email_verified' => true], true],
    'authentik unverified' => ['authentik', ['email_verified' => false], false],
    'authentik flag missing' => ['authentik', [], false],
    'google verified' => ['google', ['email_verified' => true], true],
    'google unverified' => ['google', ['email_verified' => false], false],
    'google flag missing' => ['google', [], false],
    'facebook flag missing' => ['facebook', [], false],
    'linkedin flag missing' => ['linkedin', [], false],
    'slack flag missing' => ['slack', [], false],
    'slack verified as string' => ['slack', ['email_verified' => 'true'], true],
    // Discord: `verified`
    'discord verified' => ['discord', ['verified' => true], true],
    'discord unverified' => ['discord', ['verified' => false], false],
    'discord flag missing' => ['discord', [], false],
    'discord email_verified is not its flag' => ['discord', ['email_verified' => true], false],
    // GitLab: `confirmed_at`
    'gitlab confirmed' => ['gitlab', ['confirmed_at' => '2026-01-01T00:00:00Z'], true],
    'gitlab unconfirmed' => ['gitlab', ['confirmed_at' => null], false],
    'gitlab flag missing' => ['gitlab', [], false],
    'gitlab verified is not its flag' => ['gitlab', ['verified' => true], false],
    // Socialite only hands out an email these providers confirmed (GitHub and Bitbucket filter on it, X sends `confirmed_email`)
    'github' => ['github', [], true],
    'bitbucket' => ['bitbucket', [], true],
    'x' => ['x', [], true],
]);

it('does not create a user by an email the provider does not vouch for', function (string $driver, array $raw): void {
    $id = strtoupper($driver);
    config()->set("extensions.OAUTH_{$id}_ENABLED", true);
    config()->set("extensions.OAUTH_{$id}_SHOULD_CREATE_MISSING_USERS", true);

    $oauthUser = (new OAuthUser())->setRaw($raw)->map(['id' => 'abc', 'nickname' => 'oauth-user', 'email' => 'new@example.com']);
    $provider = Mockery::mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($oauthUser);
    Socialite::shouldReceive('driver')->with($driver)->andReturn($provider);

    $this->get("/auth/oauth/callback/$driver")->assertRedirect(route('auth.login'));

    $this->assertGuest();
    expect(User::whereEmail('new@example.com')->exists())->toBeFalse();
})->with([
    'authentik unverified' => ['authentik', ['email_verified' => false]],
    'authentik flag missing' => ['authentik', []],
    'google flag missing' => ['google', []],
    'discord flag missing' => ['discord', []],
    'gitlab unconfirmed' => ['gitlab', ['confirmed_at' => null]],
]);

it('creates a user by an email the provider vouches for', function (): void {
    config()->set('extensions.OAUTH_GOOGLE_ENABLED', true);
    config()->set('extensions.OAUTH_GOOGLE_SHOULD_CREATE_MISSING_USERS', true);

    $oauthUser = (new OAuthUser())->setRaw(['email_verified' => true])->map(['id' => 'abc', 'nickname' => 'oauth-user', 'email' => 'new@example.com']);
    $provider = Mockery::mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($oauthUser);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $this->get('/auth/oauth/callback/google')->assertRedirect('/');

    $user = User::whereEmail('new@example.com')->firstOrFail();
    $this->assertAuthenticatedAs($user);
    expect($user->oauth)->toHaveKey('google', 'abc');
});

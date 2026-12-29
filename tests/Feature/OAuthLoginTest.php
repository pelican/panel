<?php

use App\Events\Auth\OAuthLoggedIn;
use App\Models\User;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Event;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as OAuthUser;
use SocialiteProviders\Discord\Provider as DiscordProvider;

beforeEach(function (): void {
    config()->set('extensions.OAUTH_DISCORD_ENABLED', true);

    $this->user = User::factory()->create(['oauth' => ['discord' => '123']]);

    $oauthUser = (new OAuthUser())->setRaw(['id' => '123'])->map([
        'id' => '123',
        'nickname' => 'oauth-user',
        'email' => $this->user->email,
        'avatar' => 'https://cdn.example.com/avatar.png',
    ]);

    $provider = Mockery::mock(DiscordProvider::class);
    $provider->shouldReceive('user')->andReturn($oauthUser);

    Socialite::shouldReceive('driver')->with('discord')->andReturn($provider);
});

it('sends the user to the page they wanted after signing in', function (): void {
    $this->withSession(['url.intended' => url('/account')])
        ->get('/auth/oauth/callback/discord')
        ->assertRedirect(url('/account'));

    $this->assertAuthenticatedAs($this->user);
});

it('uses the bound login response', function (): void {
    app()->bind(LoginResponse::class, fn () => new class implements LoginResponse
    {
        public function toResponse($request): RedirectResponse
        {
            return redirect('/somewhere-else');
        }
    });

    $this->get('/auth/oauth/callback/discord')->assertRedirect('/somewhere-else');

    $this->assertAuthenticatedAs($this->user);
});

it('dispatches an event with the provider profile', function (): void {
    Event::fake([OAuthLoggedIn::class]);

    $this->get('/auth/oauth/callback/discord');

    Event::assertDispatched(OAuthLoggedIn::class, fn (OAuthLoggedIn $event) => $event->user->is($this->user)
        && $event->schema->getId() === 'discord'
        && $event->oauthUser->getAvatar() === 'https://cdn.example.com/avatar.png');
});

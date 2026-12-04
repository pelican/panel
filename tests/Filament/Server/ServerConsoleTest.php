<?php

use App\Enums\SubuserPermission;
use App\Filament\Server\Widgets\ServerConsole;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel('server');
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);
});
afterEach(fn () => Filament::setCurrentPanel(null));

function websocketTokenClaims(string $token): array
{
    return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
}

it('issues the websocket token to the authenticated user', function () {
    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ServerConsole::class, ['server' => $server])
        ->dispatch('token-request')
        ->assertDispatched('sendAuthRequest', function (string $event, array $params) use ($user, $server) {
            $claims = websocketTokenClaims($params['token']);

            return $claims['user_uuid'] === $user->uuid && $claims['server_uuid'] === $server->uuid && $claims['permissions'] === ['*'];
        });
});

it('does not issue the websocket token to the user the widget was rendered for', function () {
    [$subuser, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    $this->actingAs($server->user);
    Filament::setTenant($server);

    $component = livewire(ServerConsole::class, ['server' => $server, 'user' => $server->user]);

    $this->actingAs($subuser);

    $component
        ->dispatch('token-request')
        ->assertDispatched('sendAuthRequest', function (string $event, array $params) use ($subuser) {
            $claims = websocketTokenClaims($params['token']);

            return $claims['user_uuid'] === $subuser->uuid && $claims['permissions'] === [SubuserPermission::WebsocketConnect->value];
        });
});

it('does not let a replayed widget send commands for the user it was rendered for', function () {
    [$subuser, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    $this->actingAs($server->user);
    Filament::setTenant($server);

    $component = livewire(ServerConsole::class, ['server' => $server, 'user' => $server->user]);

    $this->actingAs($subuser);

    $component
        ->set('input', 'stop')
        ->call('enter')
        ->assertNotDispatched('sendServerCommand');
});

it('refuses a websocket token without the websocket.connect permission', function () {
    [$subuser, $server] = generateTestAccount([SubuserPermission::ControlStart]);

    $this->actingAs($subuser);
    Filament::setTenant($server);

    livewire(ServerConsole::class, ['server' => $server])
        ->dispatch('token-request')
        ->assertForbidden()
        ->assertNotDispatched('sendAuthRequest');
});

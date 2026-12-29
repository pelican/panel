<?php

use App\Enums\ContainerStatus;
use App\Enums\SubuserPermission;
use App\Filament\Server\Pages\Console;
use App\Filament\Server\Widgets\ServerConsole;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Js;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('server');
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);
});
afterEach(fn () => Filament::setCurrentPanel(null));

function websocketTokenClaims(string $token): array
{
    return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
}

it('issues the websocket token to the authenticated user', function (): void {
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

it('does not issue the websocket token to the user the widget was rendered for', function (): void {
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

it('does not let a replayed widget send commands for the user it was rendered for', function (): void {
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

it('refuses a websocket token without the websocket.connect permission', function (): void {
    [$subuser, $server] = generateTestAccount([SubuserPermission::ControlStart]);

    $this->actingAs($subuser);
    Filament::setTenant($server);

    livewire(ServerConsole::class, ['server' => $server])
        ->dispatch('token-request')
        ->assertForbidden()
        ->assertNotDispatched('sendAuthRequest');
});

// The name lands inside the console's @script block, which the browser compiles as a
// whole: a name that is not encoded for JavaScript takes the entire console down with it.
it('encodes the server name for javascript in the console prompt', function (string $name): void {
    [$user, $server] = generateTestAccount();
    $server->update(['name' => $name]);

    Http::fake(['*' => Http::failedConnection()]);

    $this->actingAs($user);
    Filament::setTenant($server);

    $script = collect(livewire(ServerConsole::class, ['server' => $server, 'user' => $user])->effects['scripts'] ?? [])
        ->first(fn (string $script) => str_contains($script, 'const TERMINAL_PRELUDE'));

    expect($script)->toContain("@' + " . Js::from($name) . " + ' ~");
})->with([
    'trailing backslash' => ['lobby\\'],
    'escape sequence' => ['C:\\users'],
    'line break' => ["two\nlines"],
    'quote' => ["it's"],
]);

// Back/forward restores the page from Livewire's snapshot with the old terminal still in it.
it('clears a restored terminal before opening a new one', function (): void {
    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setTenant($server);

    $script = collect(livewire(ServerConsole::class, ['server' => $server, 'user' => $user])->effects['scripts'] ?? [])
        ->first(fn (string $script) => str_contains($script, 'terminal.open('));

    expect($script)->toMatch('/terminalElement\.replaceChildren\(\);\s*terminal\.open\(terminalElement\);/');
});

it('starts the power buttons from the last reported state of the server', function (): void {
    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Console::class)->assertActionEnabled('start');

    cache()->put("servers.$server->uuid.status", ContainerStatus::Running, now()->addSeconds(15));

    livewire(Console::class)
        ->assertActionDisabled('start')
        ->assertActionEnabled('stop');
});

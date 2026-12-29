<?php

use App\Enums\SubuserPermission;
use App\Exceptions\DisplayException;
use App\Filament\Admin\Pages\Settings;
use App\Models\Egg;
use App\Models\Node;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Services\Servers\GetUserPermissionsService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Http;

function rootAdmin(): User
{
    $user = User::factory()->create();
    $user->syncRoles(Role::getRootAdmin());

    return $user;
}

it('refuses the application API to demo accounts, even with a key', function (): void {
    $admin = rootAdmin();
    $node = Node::factory()->create();
    $key = $admin->createToken('made before the demo was turned on', []);
    $token = $key->accessToken->identifier . $key->plainTextToken;

    config()->set('panel.demo', true);

    // Reading a node's configuration would hand out its daemon token.
    $this->withToken($token)->getJson("/api/application/nodes/$node->id/configuration")->assertForbidden();
    $this->withToken($token)->postJson('/api/application/users', ['username' => 'x', 'email' => 'x@example.test'])->assertForbidden();
});

it('does not create api keys on the demo', function (): void {
    config()->set('panel.demo', true);

    expect(fn () => rootAdmin()->createToken('demo', []))->toThrow(DisplayException::class);
});

it('only lets owners look at their server on the demo', function (): void {
    $server = createServerModel();
    $owner = $server->user;

    config()->set('panel.demo', true);

    expect($owner->can(SubuserPermission::FileRead, $server))->toBeTrue()
        ->and($owner->can(SubuserPermission::WebsocketConnect, $server))->toBeTrue()
        ->and($owner->can(SubuserPermission::FileCreate, $server))->toBeFalse()
        ->and($owner->can(SubuserPermission::FileSftp, $server))->toBeFalse()
        ->and($owner->can(SubuserPermission::ControlStart, $server))->toBeFalse()
        ->and($owner->can(SubuserPermission::ControlConsole, $server))->toBeFalse();

    // The websocket token is checked by the daemon, so it must not carry "*" either.
    $permissions = app(GetUserPermissionsService::class)->handle($server, $owner);
    expect($permissions)->not->toContain('*')
        ->toContain(SubuserPermission::WebsocketConnect->value)
        ->not->toContain(SubuserPermission::ControlConsole->value);
});

it('hides the settings page on the demo', function (): void {
    $this->actingAs(rootAdmin());
    expect(Settings::canAccess())->toBeTrue();

    config()->set('panel.demo', true);
    expect(Settings::canAccess())->toBeFalse();
});

it('does nothing outside the demo', function (): void {
    $server = createServerModel();

    $this->seed(DemoSeeder::class);

    expect(Server::find($server->id))->not->toBeNull()
        ->and(User::find($server->owner_id))->not->toBeNull();
});

it('resets the demo through the daemon and keeps the node', function (): void {
    Http::fake();
    $server = createServerModel();
    $node = $server->node;
    $token = $node->daemon_token;

    config()->set('panel.demo', true);
    $this->seed(DemoSeeder::class);

    expect(Server::find($server->id))->toBeNull()
        ->and(Node::query()->pluck('id')->all())->toBe([$node->id])
        ->and($node->fresh()->daemon_token)->toBe($token)
        ->and(Egg::query()->count())->toBe(0)
        ->and(User::query()->pluck('username')->all())->toEqualCanonicalizing(['admin', 'user']);

    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), "/api/servers/$server->uuid"));
});

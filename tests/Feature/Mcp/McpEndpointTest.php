<?php

use App\Enums\ServerState;
use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Facades\LogTarget;
use App\Mcp\Servers\PelicanServer;
use App\Mcp\Tools\GetServer;
use App\Mcp\Tools\GetServerActivity;
use App\Mcp\Tools\ListServers;
use App\Models\ActivityLog;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

function mcpKey(User $user, int $type = ApiKey::TYPE_ACCOUNT): string
{
    $key = ApiKey::factory()->create([
        'user_id' => $user->id,
        'key_type' => $type,
        'identifier' => ApiKey::generateTokenIdentifier($type),
    ]);

    return $key->identifier . $key->token;
}

function mcpCall(string $token, string $method, array $params = [])
{
    return test()->withHeader('Authorization', 'Bearer ' . $token)
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
}

function mcpToolResult($response): array
{
    $response->assertOk();

    return json_decode($response->json('result.content.0.text'), true) ?? [];
}

beforeEach(function () {
    config()->set('panel.mcp.enabled', true);
});

it('does not exist while disabled', function () {
    config()->set('panel.mcp.enabled', false);
    $user = User::factory()->create();

    mcpCall(mcpKey($user), 'tools/list')->assertNotFound();
    $this->getJson('/mcp')->assertNotFound();
    $this->deleteJson('/mcp')->assertNotFound();
});

it('requires an api key', function () {
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
});

it('refuses application api keys', function () {
    $user = User::factory()->create();

    mcpCall(mcpKey($user, ApiKey::TYPE_APPLICATION), 'tools/list')->assertForbidden();
});

it('refuses a browser session', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertForbidden();
});

it('lists the read only tools for an account api key', function () {
    $user = User::factory()->create();

    $tools = collect(mcpCall(mcpKey($user), 'tools/list')->assertOk()->json('result.tools'));

    expect($tools->pluck('name')->all())->toEqualCanonicalizing(['whoami', 'list_servers', 'get_server', 'get_server_resources', 'get_server_activity'])
        ->and($tools->every(fn (array $tool) => $tool['annotations']['readOnlyHint'] ?? false))->toBeTrue();
});

it('tells who is connected', function () {
    [$user] = generateTestAccount();

    $result = mcpToolResult(mcpCall(mcpKey($user), 'tools/call', ['name' => 'whoami', 'arguments' => []]));

    expect($result['username'])->toBe($user->username)
        ->and($result['is_admin'])->toBeFalse()
        ->and($result['servers'])->toBe(1)
        ->and($result['api_key']['identifier'])->toStartWith(ApiKey::getPrefixForType(ApiKey::TYPE_ACCOUNT));
});

it('only lists the servers the user can access', function () {
    [$user, $server] = generateTestAccount();
    [, $subuserServer] = generateTestAccount();
    $subuserServer->subusers()->create(['user_id' => $user->id, 'permissions' => [SubuserPermission::WebsocketConnect->value]]);
    $other = createServerModel();

    $result = mcpToolResult(mcpCall(mcpKey($user), 'tools/call', ['name' => 'list_servers', 'arguments' => []]));

    expect(collect($result['servers'])->pluck('id')->all())
        ->toEqualCanonicalizing([$server->uuid_short, $subuserServer->uuid_short])
        ->not->toContain($other->uuid_short);
});

it('hides servers the user cannot access', function () {
    [$user] = generateTestAccount();
    $other = createServerModel();

    PelicanServer::actingAs($user)
        ->tool(GetServer::class, ['server' => $other->uuid_short])
        ->assertHasErrors()
        ->assertDontSee($other->name);
});

it('shows a server and only the permissions the subuser has', function () {
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    PelicanServer::actingAs($user)
        ->tool(GetServer::class, ['server' => $server->uuid])
        ->assertOk()
        ->assertSee([$server->name, SubuserPermission::WebsocketConnect->value])
        ->assertDontSee(SubuserPermission::StartupRead->value);
});

it('requires the activity permission to read the activity', function () {
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    PelicanServer::actingAs($user)
        ->tool(GetServerActivity::class, ['server' => $server->uuid_short])
        ->assertHasErrors([SubuserPermission::ActivityRead->value]);

    [$owner, $ownServer] = generateTestAccount();
    Activity::event('server:power.start')->subject($ownServer)->actor($owner)->log();

    PelicanServer::actingAs($owner)
        ->tool(GetServerActivity::class, ['server' => $ownServer->uuid_short])
        ->assertOk()
        ->assertSee('server:power.start');
});

it('refuses suspended servers like the client api, except for their details', function () {
    [$user, $server] = generateTestAccount();
    $server->update(['status' => ServerState::Suspended]);

    PelicanServer::actingAs($user)
        ->tool(GetServerActivity::class, ['server' => $server->uuid_short])
        ->assertHasErrors(['suspended']);

    PelicanServer::actingAs($user)
        ->tool(GetServer::class, ['server' => $server->uuid_short])
        ->assertOk()
        ->assertSee($server->name);
});

it('leaves descriptions out when they are turned off', function () {
    config()->set('panel.editable_server_descriptions', false);
    [$user, $server] = generateTestAccount();
    $server->update(['name' => 'alpha', 'description' => 'secret-description']);

    PelicanServer::actingAs($user)->tool(GetServer::class, ['server' => $server->uuid_short])
        ->assertOk()
        ->assertDontSee('secret-description');

    PelicanServer::actingAs($user)->tool(ListServers::class, ['search' => 'secret'])
        ->assertOk()
        ->assertDontSee('alpha');
});

it('filters servers by a search of "0"', function () {
    [$user, $server] = generateTestAccount();
    $server->update(['name' => 'alpha']);

    PelicanServer::actingAs($user)
        ->tool(ListServers::class, ['search' => '0'])
        ->assertOk()
        ->assertDontSee('alpha');
});

it('searches for "%" and "_" literally', function (string $name) {
    [$user, $server] = generateTestAccount();
    $server->update(['name' => $name]);
    createServerModel(['owner_id' => $user->id, 'name' => 'myXserver 50X off']);

    $result = mcpToolResult(mcpCall(mcpKey($user), 'tools/call', ['name' => 'list_servers', 'arguments' => ['search' => $name]]));

    expect(collect($result['servers'])->pluck('id')->all())
        ->toBe([$server->uuid_short]);
})->with(['my_server', '50% off', 'wow!', 'a\b']);

it('marks activity logged through mcp', function () {
    [$user, $server] = generateTestAccount();

    LogTarget::setVia('mcp');
    $log = Activity::event('server:power.start')->subject($server)->actor($user)->log();
    LogTarget::reset();
    $other = Activity::event('server:power.stop')->subject($server)->actor($user)->log();

    expect($log->refresh()->isViaMcp())->toBeTrue()
        ->and($log->hasAdditionalMetadata())->toBeFalse()
        ->and($other->refresh()->isViaMcp())->toBeFalse();
});

it('does not let a node mark its events as mcp', function () {
    [, $server] = generateTestAccount();

    $this->withHeader('Authorization', 'Bearer ' . $server->node->daemon_token_id . '.' . $server->node->daemon_token)
        ->postJson('/api/remote/activity', ['data' => [[
            'user' => null,
            'server' => $server->uuid,
            'event' => 'server:file.write',
            'metadata' => ['via' => 'mcp', 'file' => 'eula.txt'],
            'ip' => '127.0.0.1',
            'timestamp' => now()->utc()->format('Y-m-d\\TH:i:s\\Z'),
        ]]])
        ->assertSuccessful();

    $log = ActivityLog::query()->where('event', 'server:file.write')->sole();

    expect($log->properties->get('via'))->toBe('mcp')
        ->and($log->isViaMcp())->toBeFalse();
});

it('marks a key refused for its ip as mcp', function () {
    $user = User::factory()->create();
    $token = mcpKey($user);
    ApiKey::query()->where('user_id', $user->id)->sole()->update(['allowed_ips' => ['203.0.113.10']]);

    mcpCall($token, 'tools/list')->assertForbidden();

    expect(ActivityLog::query()->where('event', 'auth:ip-blocked')->sole()->isViaMcp())->toBeTrue();
});

it('limits requests per api key', function () {
    config()->set('http.rate_limit.mcp', 2);
    RateLimiter::clear('api.mcp');
    $token = mcpKey(User::factory()->create());

    mcpCall($token, 'tools/list')->assertOk();
    mcpCall($token, 'tools/list')->assertOk();
    mcpCall($token, 'tools/list')->assertTooManyRequests();
});

it('lets plugins register their own tools', function () {
    $tool = new #[IsReadOnly] class extends Tool
    {
        protected string $name = 'plugin_ping';

        protected string $description = 'Test tool from a plugin.';

        public function handle(Request $request): Response
        {
            return Response::text('pong');
        }
    };

    PelicanServer::registerTools($tool::class);

    expect(PelicanServer::getCustomTools())->toContain($tool::class);

    $tools = collect(mcpCall(mcpKey(User::factory()->create()), 'tools/list')->json('result.tools'))->pluck('name');
    expect($tools)->toContain('plugin_ping', 'whoami');
});

<?php

use App\Enums\CustomizationKey;
use App\Enums\SubuserPermission;
use App\Filament\App\Resources\Servers\Pages\ListServers;
use App\Livewire\ServerEntry;
use App\Models\Node;
use App\Models\Subuser;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('app');
});

it('asks an unreachable node only once while rendering the server list', function (): void {
    [$user, $first] = generateTestAccount();
    $user->setCustomization(CustomizationKey::DashboardLayout, 'table');
    foreach (range(1, 2) as $ignored) {
        createServerModel(['user_id' => $user->id, 'node_id' => $first->node_id]);
    }
    Http::fake(['*' => Http::failedConnection()]);

    $this->actingAs($user);

    // The list layout shows each server's condition and CPU, memory and disk usage.
    livewire(ListServers::class)->assertSuccessful();

    // One request for all three servers instead of one per server.
    $serverRequests = Http::recorded(fn ($request) => str_ends_with($request->url(), '/api/servers'));
    expect($serverRequests)->toHaveCount(1);
    expect(Http::recorded(fn ($request) => preg_match('#/api/servers/[^/]+$#', $request->url())))->toHaveCount(0);
});

it('renders the grid without waiting on the daemon', function (): void {
    Http::fake();
    [$user] = generateTestAccount();
    createServerModel(['owner_id' => $user->id]);

    $this->actingAs($user);

    // Each card loads its own usage afterwards, the placeholders shown until then must not.
    livewire(ListServers::class)->assertSuccessful();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/servers'));
});

it('loads the grid cards with one daemon request per node', function (): void {
    [$user, $first] = generateTestAccount();
    $nodes = [$first->node, Node::factory()->create()];
    foreach ($nodes as $node) {
        while ($node->servers()->count() < 3) {
            createServerModel(['owner_id' => $user->id, 'node_id' => $node->id]);
        }
    }
    // A node with just one server on the page asks about that server only, like the list layout.
    $lone = createServerModel(['owner_id' => $user->id, 'node_id' => Node::factory()->create()->id]);
    Http::fake(['*' => Http::response([])]);

    $this->actingAs($user);

    // Renders every card in this request, like the browser's one bundled request for all lazy cards.
    // Each card loads its own relations there, here they share the page's collection, so allow lazy loading.
    Livewire::withoutLazyLoading();
    Model::preventLazyLoading(false);
    livewire(ListServers::class)->assertSuccessful();

    $askedAbout = Http::recorded(fn ($request) => preg_match('#/api/servers/[^/]+$#', $request->url()))
        ->map(fn ($pair) => basename($pair[0]->url()))->unique()->values()->all();

    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/api/servers')))->toHaveCount(2)
        ->and($askedAbout)->toBe([$lone->uuid]);
});

it('persists a valid per-page selection to the user customization', function (): void {
    [$user] = generateTestAccount();

    $this->actingAs($user);

    livewire(ListServers::class)
        ->set('tableRecordsPerPage', 40)
        ->assertSuccessful();

    expect($user->refresh()->getCustomization(CustomizationKey::ServersPerPage))->toBe(40);
});

it('persists the per-page selection for a fresh user without any stored customization', function (): void {
    [$user] = generateTestAccount();
    $user->forceFill(['customization' => null])->saveQuietly();

    $this->actingAs($user);

    livewire(ListServers::class)
        ->set('tableRecordsPerPage', 20)
        ->assertSuccessful();

    expect($user->refresh()->getCustomization(CustomizationKey::ServersPerPage))->toBe(20);
});

it('does not persist a per-page value outside the offered options', function (): void {
    [$user] = generateTestAccount();

    $this->actingAs($user);

    livewire(ListServers::class)
        ->set('tableRecordsPerPage', 1000000)
        ->assertSuccessful();

    expect($user->refresh()->getCustomization(CustomizationKey::ServersPerPage))->toBe(0);
});

it('uses the stored per-page preference when no session value exists', function (): void {
    [$user] = generateTestAccount();
    $user->setCustomization(CustomizationKey::ServersPerPage, 30);

    $this->actingAs($user);

    livewire(ListServers::class)
        ->assertSet('tableRecordsPerPage', 30);
});

it('falls back to the layout default when the stored preference is not an offered option', function (): void {
    [$user] = generateTestAccount();
    $user->setCustomization(CustomizationKey::DashboardLayout, 'table');
    // 30 is a grid-only option; the list layout offers [10, 20, 50, 100].
    $user->setCustomization(CustomizationKey::ServersPerPage, 30);

    $this->actingAs($user);

    livewire(ListServers::class)
        ->assertSet('tableRecordsPerPage', 20);
});

it('keeps separate session per-page values for grid and list layouts', function (): void {
    [$user] = generateTestAccount();

    $this->actingAs($user);

    // Cache 40 in the grid layout's session key.
    livewire(ListServers::class)
        ->set('tableRecordsPerPage', 40);

    // Switching to the list layout must not read the incompatible grid value.
    $user->setCustomization(CustomizationKey::DashboardLayout, 'table');

    livewire(ListServers::class)
        ->assertSet('tableRecordsPerPage', 20);
});

it('empties a server card once the viewer is removed from the server', function (bool $lazy): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    $this->actingAs($user);

    // The dashboard embeds the card lazily, so the browser first holds a placeholder and then the card itself.
    $card = livewire(ServerEntry::class, ['server' => $server, 'lazy' => $lazy])
        ->assertSuccessful()
        ->assertSee($server->name);

    // Livewire only lets a placeholder load itself, so load it like the browser does before refreshing the card.
    if ($lazy) {
        preg_match("/__lazyLoad\('([^']+)'\)/", html_entity_decode($card->html()), $matches);

        $card->call('__lazyLoad', $matches[1])
            ->assertSee($server->name);
    }

    Subuser::query()->where('user_id', $user->id)->where('server_id', $server->id)->delete();
    $server->update(['name' => 'renamed after removal']);

    $card->call('$refresh')
        ->assertSuccessful()
        ->assertDontSee('renamed after removal')
        ->assertDontSeeHtml('wire:poll')
        // The dashboard grid hides the card's cell by this attribute.
        ->assertSeeHtml('data-inaccessible-server');
})->with([false, true]);

it('empties a lazy server card when the viewer is removed before it loads', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    $this->actingAs($user);

    $card = livewire(ServerEntry::class, ['server' => $server, 'lazy' => true]);

    preg_match("/__lazyLoad\('([^']+)'\)/", html_entity_decode($card->html()), $matches);

    Subuser::query()->where('user_id', $user->id)->where('server_id', $server->id)->delete();

    $card->call('__lazyLoad', $matches[1])
        ->assertSuccessful()
        ->assertDontSeeHtml('wire:poll')
        ->assertSeeHtml('data-inaccessible-server');
});

it('keeps refreshing a server card while the viewer has access to the server', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    $this->actingAs($user);

    $card = livewire(ServerEntry::class, ['server' => $server]);

    $server->update(['name' => 'renamed by the owner']);

    $card->call('$refresh')
        ->assertSee('renamed by the owner')
        ->assertSeeHtml('wire:poll')
        ->assertDontSeeHtml('data-inaccessible-server');
});

it('does not show a server card for a server the user has no access to', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user] = generateTestAccount();
    $server = createServerModel();

    $this->actingAs($user);

    livewire(ServerEntry::class, ['server' => $server])
        ->assertSuccessful()
        ->assertDontSee($server->name);
});

function powerRequest(string $uuid, string $action): Closure
{
    return fn ($request) => str_ends_with($request->url(), "/api/servers/$uuid/power") && $request['action'] === $action;
}

it('forbids power actions on a server the user has no access to', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user] = generateTestAccount();
    $server = createServerModel();

    $this->actingAs($user);

    livewire(ListServers::class)
        ->call('powerAction', $server->id, 'kill')
        ->assertForbidden();

    Http::assertNotSent(powerRequest($server->uuid, 'kill'));
});

it('forbids power actions the subuser lacks permission for', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user, $server] = generateTestAccount([SubuserPermission::ControlStart]);

    $this->actingAs($user);

    livewire(ListServers::class)
        ->call('powerAction', $server->id, 'stop')
        ->assertForbidden();

    Http::assertNotSent(powerRequest($server->uuid, 'stop'));
});

it('rejects unknown power actions', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user, $server] = generateTestAccount();

    $this->actingAs($user);

    livewire(ListServers::class)
        ->call('powerAction', $server->id, 'explode')
        ->assertStatus(422);

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), "/api/servers/{$server->uuid}/power"));
});

it('sends power actions for a server the user owns', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user, $server] = generateTestAccount();

    $this->actingAs($user);

    livewire(ListServers::class)
        ->call('powerAction', $server->id, 'start')
        ->assertSuccessful();

    Http::assertSent(powerRequest($server->uuid, 'start'));
});

it('only puts the server id into the power buttons', function (): void {
    Http::fake(['*' => Http::response(['state' => 'offline', 'utilization' => []])]);

    [$user, $server] = generateTestAccount();
    $user->setCustomization(CustomizationKey::DashboardLayout, 'table');
    $server->egg->update(['script_install' => 'echo install-script-marker']);
    $server->node->update(['description' => 'node-description-marker']);

    $this->actingAs($user);

    livewire(ListServers::class)
        ->assertSuccessful()
        ->assertSee('powerAction')
        ->assertDontSee('install-script-marker')
        ->assertDontSee('node-description-marker');
});

it('logs power activity so server webhooks fire', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user, $server] = generateTestAccount();

    $this->actingAs($user);

    livewire(ListServers::class)
        ->call('powerAction', $server->id, 'stop')
        ->assertSuccessful();

    $this->assertActivityFor('server:power.stop', $user, $server);
});

it('hides the server tabs when the user has no access to others\' servers', function (?string $tab): void {
    [$user, $server] = generateTestAccount();

    $this->actingAs($user);

    livewire(ListServers::class, ['activeTab' => $tab])
        ->assertDontSee(trans('server/dashboard.tabs.other'))
        ->assertCanSeeTableRecords([$server]);
})->with([null, 'other', 'all']);

it('shows the server tabs when the user is a subuser on another server', function (): void {
    [$user] = generateTestAccount([SubuserPermission::ControlStart]);

    $this->actingAs($user);

    livewire(ListServers::class)
        ->assertSee(trans('server/dashboard.tabs.other'));
});

it('does not query per row in the list layout', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user] = generateTestAccount();
    $user->setCustomization(CustomizationKey::DashboardLayout, 'table');

    $this->actingAs($user);

    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        livewire(ListServers::class)->assertSuccessful();

        return count(DB::getQueryLog());
    };

    $count(); // Warm the permission and settings caches.
    $baseline = $count();

    foreach (range(1, 9) as $ignored) {
        createServerModel(['owner_id' => $user->id]);
    }

    expect($count())->toBe($baseline);
});

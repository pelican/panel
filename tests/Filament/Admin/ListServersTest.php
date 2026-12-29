<?php

use App\Enums\ContainerStatus;
use App\Enums\RolePermissionModels;
use App\Filament\Admin\Resources\Servers\Pages\ListServers;
use App\Models\Node;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel(Filament::getPanel('admin')));
afterEach(fn () => Filament::setCurrentPanel(null));

it('does not query per row for a non root admin', function () {
    Http::fake();

    $role = Role::factory()->create(['name' => 'Server Ops', 'guard_name' => 'web']);
    foreach ([RolePermissionModels::Server, RolePermissionModels::Node, RolePermissionModels::Egg, RolePermissionModels::User] as $model) {
        $role->givePermissionTo(Permission::findOrCreate($model->viewAny(), 'web'), Permission::findOrCreate($model->update(), 'web'));
    }

    /** @var User $admin */
    $admin = User::factory()->create();
    $admin->syncRoles($role);
    $this->actingAs($admin);

    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        livewire(ListServers::class)->assertSuccessful();

        return count(DB::getQueryLog());
    };

    createServerModel();
    $count(); // Warm the permission and settings caches.
    $baseline = $count();

    foreach (range(1, 9) as $ignored) {
        createServerModel();
    }

    expect($count())->toBe($baseline);
});

it('asks the daemon about a whole page of servers with one request', function () {
    $node = Node::factory()->create();
    $states = [ContainerStatus::Running, ContainerStatus::Starting, ContainerStatus::Offline];

    $servers = [];
    $payload = [];
    foreach ($states as $index => $state) {
        $server = createServerModel(['node_id' => $node->id]);

        $servers[] = $server;
        $payload[] = [
            'configuration' => ['uuid' => $server->uuid],
            'state' => $state->value,
            'utilization' => ['cpu_absolute' => ($index + 1) * 10],
        ];
    }

    Http::fake(['*' => Http::response($payload, 200, [
        'User-Agent' => "Pelican Wings/v1.0.0 (id:$node->daemon_token_id)",
    ])]);

    $admin = User::factory()->create();
    $this->actingAs($admin->syncRoles(Role::getRootAdmin()));

    livewire(ListServers::class)->assertSuccessful();

    foreach ($servers as $index => $server) {
        expect($server->retrieveStatus())->toBe($states[$index])
            ->and($server->retrieveResources())->toBe(['cpu_absolute' => ($index + 1) * 10]);
    }

    $requests = Http::recorded();

    expect($requests->filter(fn ($pair): int|false => preg_match('#/api/servers/[^/]+$#', $pair[0]->url())))->toHaveCount(0)
        ->and($requests->filter(fn ($pair): bool => str_ends_with($pair[0]->url(), '/api/servers')))->toHaveCount(1);
});

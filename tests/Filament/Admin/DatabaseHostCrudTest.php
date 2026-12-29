<?php

use App\Enums\RolePermissionModels;
use App\Filament\Admin\Resources\DatabaseHosts\Pages\CreateDatabaseHost;
use App\Filament\Admin\Resources\DatabaseHosts\Pages\EditDatabaseHost;
use App\Filament\Admin\Resources\DatabaseHosts\Pages\ListDatabaseHosts;
use App\Filament\Admin\Resources\DatabaseHosts\Pages\ViewDatabaseHost;
use App\Models\Database;
use App\Models\DatabaseHost;
use App\Models\Node;
use App\Models\Role;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);
});
afterEach(fn () => Filament::setCurrentPanel(null));

// The host services confirm access via DatabaseHost->buildConnection()->getPdo(),
// so fake the remote connection while leaving the panel's own connection real.
function fakeRemoteDatabaseConnection(?Exception $exception = null): void
{
    $connection = Mockery::mock(Connection::class);

    if ($exception) {
        $connection->shouldReceive('getPdo')->andThrow($exception);
    } else {
        $connection->shouldReceive('getPdo')->andReturn(Mockery::mock(PDO::class));
    }

    // A proxied partial keeps the real manager's state; DB::partialMock() would
    // build an unconstructed manager whose $app is null and break page rendering.
    $manager = Mockery::mock(app('db'));
    $manager->shouldReceive('build')->andReturn($connection);
    DB::swap($manager);
    app()->instance('db', $manager);
}

it('can create a database host', function (): void {
    fakeRemoteDatabaseConnection();

    livewire(CreateDatabaseHost::class)
        ->fillForm([
            'host' => '127.0.0.1',
            'port' => 3306,
            'name' => 'local-mysql',
            'username' => 'pelicanuser',
            'password' => 'secret1234',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('database_hosts', [
        'name' => 'local-mysql',
        'host' => '127.0.0.1',
        'username' => 'pelicanuser',
    ]);
});

it('does not save a database host when the connection fails', function (): void {
    fakeRemoteDatabaseConnection(new PDOException('Connection refused'));

    livewire(CreateDatabaseHost::class)
        ->fillForm([
            'host' => '10.0.0.99',
            'port' => 3306,
            'name' => 'unreachable',
            'username' => 'pelicanuser',
            'password' => 'secret1234',
        ])
        ->call('create');

    $this->assertDatabaseMissing('database_hosts', ['name' => 'unreachable']);
});

it('can edit a database host', function (): void {
    fakeRemoteDatabaseConnection();

    $databaseHost = DatabaseHost::factory()->create();

    livewire(EditDatabaseHost::class, ['record' => $databaseHost->getKey()])
        ->fillForm(['name' => 'renamed-host'])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('database_hosts', ['id' => $databaseHost->id, 'name' => 'renamed-host']);
});

it('non root admin without permission cannot create database hosts', function (): void {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    // Egg permission is on purpose, we check the wrong permissions.
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Egg->viewAny(), 'web'));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(CreateDatabaseHost::class)->assertForbidden();
});

it('does not let a node-restricted admin change or delete a global database host', function (): void {
    $global = DatabaseHost::factory()->create();
    $user = nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, Node::factory()->create());

    expect($user->can('view', $global))->toBeTrue()
        ->and($user->can('update', $global))->toBeFalse()
        ->and($user->can('delete', $global))->toBeFalse()
        ->and($user->can('replicate', $global))->toBeFalse();

    $this->actingAs($user);
    livewire(EditDatabaseHost::class, ['record' => $global->getKey()])->assertForbidden();
});

it('lists only the database hosts of a node-restricted admin\'s nodes when random hosts are not allowed', function (): void {
    config()->set('panel.client_features.databases.allow_random', false);

    [$node, $sharedNode, $nodeWithoutHost] = Node::factory(3)->create();

    $global = DatabaseHost::factory()->create();
    $own = DatabaseHost::factory()->create();
    $own->nodes()->sync([$node->id]);
    $foreign = DatabaseHost::factory()->create();
    $foreign->nodes()->sync([Node::factory()->create()->id]);
    $shared = DatabaseHost::factory()->create();
    $shared->nodes()->sync([$sharedNode->id, Node::factory()->create()->id]);

    // Without random hosts, a global host serves no node, even one without a host of its own.
    $user = nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, $node, $sharedNode, $nodeWithoutHost);

    $this->actingAs($user);
    livewire(ListDatabaseHosts::class)
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$global, $foreign, $shared]);
    livewire(ViewDatabaseHost::class, ['record' => $global->getKey()])->assertNotFound();

    expect($user->can('view', $own))->toBeTrue()
        ->and($user->can('update', $own))->toBeTrue()
        ->and($user->can('view', $global))->toBeFalse()
        ->and($user->can('view', $foreign))->toBeFalse()
        ->and($user->can('view', $shared))->toBeFalse();
});

it('lets a node-restricted admin view every database host but only change their own when random hosts are allowed', function (): void {
    config()->set('panel.client_features.databases.allow_random', true);

    [$node, $sharedNode] = Node::factory(2)->create();

    // Every node of the admin has a host of its own, any host may still serve other nodes' servers.
    $global = DatabaseHost::factory()->create();
    $own = DatabaseHost::factory()->create();
    $own->nodes()->sync([$node->id]);
    $foreign = DatabaseHost::factory()->create();
    $foreign->nodes()->sync([Node::factory()->create()->id]);
    $shared = DatabaseHost::factory()->create();
    $shared->nodes()->sync([$sharedNode->id, Node::factory()->create()->id]);

    $user = nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, $node, $sharedNode);

    $this->actingAs($user);
    livewire(ListDatabaseHosts::class)
        ->assertCanSeeTableRecords([$global, $own, $foreign, $shared]);

    expect($user->can('update', $own))->toBeTrue()
        ->and($user->can('delete', $own))->toBeTrue();

    foreach ([$global, $foreign, $shared] as $databaseHost) {
        expect($user->can('view', $databaseHost))->toBeTrue()
            ->and($user->can('update', $databaseHost))->toBeFalse()
            ->and($user->can('delete', $databaseHost))->toBeFalse()
            ->and($user->can('replicate', $databaseHost))->toBeFalse();

        livewire(ViewDatabaseHost::class, ['record' => $databaseHost->getKey()])->assertOk();
        livewire(EditDatabaseHost::class, ['record' => $databaseHost->getKey()])->assertForbidden();
    }

    livewire(ListDatabaseHosts::class)
        ->selectTableRecords([$foreign->id, $shared->id])
        ->callAction(TestAction::make('exclude_bulk_delete')->table()->bulk());

    $this->assertDatabaseHas('database_hosts', ['id' => $foreign->id])
        ->assertDatabaseHas('database_hosts', ['id' => $shared->id]);
});

it('shows a global database host to a node-restricted admin without its password', function (): void {
    $global = DatabaseHost::factory()->create(['password' => 'global-host-password']);

    $this->actingAs(nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, Node::factory()->create()));
    $page = livewire(ViewDatabaseHost::class, ['record' => $global->getKey()])->assertOk();

    expect($page->get('data.password'))->toBeNull()
        ->and($page->html(stripInitialData: false))->not->toContain('global-host-password');
});

it('requires a node-restricted admin to link a database host to a node', function (): void {
    fakeRemoteDatabaseConnection();
    $this->actingAs(nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, Node::factory()->create()));

    livewire(CreateDatabaseHost::class)
        ->fillForm([
            'host' => '127.0.0.1',
            'port' => 3306,
            'name' => 'global-host',
            'username' => 'pelicanuser',
            'password' => 'secret1234',
            'node_ids' => [],
        ])
        ->call('create')
        ->assertHasFormErrors(['node_ids' => 'required']);

    $this->assertDatabaseMissing('database_hosts', ['name' => 'global-host']);
});

it('does not let a node-restricted admin unlink every node from a database host', function (): void {
    fakeRemoteDatabaseConnection();
    $node = Node::factory()->create();
    $databaseHost = DatabaseHost::factory()->create();
    $databaseHost->nodes()->sync([$node->id]);

    $this->actingAs(nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, $node));
    livewire(EditDatabaseHost::class, ['record' => $databaseHost->getKey()])
        ->fillForm(['node_ids' => []])
        ->call('save')
        ->assertHasFormErrors(['node_ids' => 'required']);

    expect($databaseHost->nodes()->pluck('nodes.id')->all())->toBe([$node->id]);
});

it('does not let a node-restricted admin bulk delete a global database host', function (): void {
    $global = DatabaseHost::factory()->create();

    $this->actingAs(nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, Node::factory()->create()));
    livewire(ListDatabaseHosts::class)
        ->selectTableRecords([$global->id])
        ->callAction(TestAction::make('exclude_bulk_delete')->table()->bulk());

    $this->assertDatabaseHas('database_hosts', ['id' => $global->id]);
});

it('counts and lists only the databases of a node-restricted admin\'s servers on a database host', function (): void {
    $node = Node::factory()->create();
    $global = DatabaseHost::factory()->create();

    $own = Database::factory()->create(['server_id' => createServerModel(['node_id' => $node->id])->id, 'database_host_id' => $global->id]);
    $foreign = Database::factory()->create(['server_id' => createServerModel()->id, 'database_host_id' => $global->id]);

    $user = nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, $node);

    expect(Database::query()->accessibleBy($user)->pluck('id')->all())->toBe([$own->id])
        ->and(Database::query()->accessibleBy($this->admin)->count())->toBe(2);

    $this->actingAs($user);
    livewire(ListDatabaseHosts::class)
        ->assertTableColumnStateSet('databases_count', 1, $global);
});

it('tells a node-restricted admin a database host also serves nodes they cannot see, without naming them', function (): void {
    config()->set('panel.client_features.databases.allow_random', true);

    $node = Node::factory()->create(['name' => 'Visible Node']);
    $hidden = Node::factory(2)->create(['name' => 'Hidden Node']);
    $shared = DatabaseHost::factory()->create();
    $shared->nodes()->sync([$node->id, ...$hidden->pluck('id')]);
    $foreign = DatabaseHost::factory()->create();
    $foreign->nodes()->sync([$hidden->first()->id]);

    $this->actingAs(nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, $node));

    livewire(ViewDatabaseHost::class, ['record' => $shared->getKey()])
        ->assertSee('Visible Node')
        ->assertSee('Also linked to 2 other nodes')
        ->assertDontSee('Hidden Node');

    livewire(ListDatabaseHosts::class)
        ->assertTableColumnStateSet('nodes.name', ['Visible Node', '2 other nodes'], $shared)
        ->assertTableColumnStateSet('nodes.name', ['1 other node'], $foreign)
        ->assertDontSee('Hidden Node');
});

it('sets the panel address back to localhost when the database is on the same server again', function (): void {
    config()->set('app.url', 'http://127.0.0.2:8080');

    livewire(CreateDatabaseHost::class)
        ->set('data.different_server', true)
        ->assertSet('data.panel_ip', '127.0.0.2')
        ->set('data.different_server', false)
        ->assertSet('data.panel_ip', '127.0.0.1');
});

<?php

use App\Enums\AllocationProtocol;
use App\Enums\ContainerStatus;
use App\Enums\RolePermissionModels;
use App\Filament\Admin\Resources\Servers\Pages\CreateServer;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Filament\Admin\Resources\Servers\RelationManagers\AllocationsRelationManager;
use App\Models\Allocation;
use App\Models\Egg;
use App\Models\EggVariable;
use App\Models\Mount;
use App\Models\Node;
use App\Models\Role;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

function serverMount(string $name): Mount
{
    return Mount::query()->create([
        'uuid' => Str::uuid()->toString(),
        'name' => $name,
        'source' => "/mnt/$name",
        'target' => "/srv/$name",
    ]);
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);
});
afterEach(fn () => Filament::setCurrentPanel(null));

it('can create a server', function () {
    $daemon = Mockery::mock(DaemonServerRepository::class);
    $daemon->expects('setServer')->andReturnSelf();
    $daemon->expects('create')->andReturnUndefined();
    $this->swap(DaemonServerRepository::class, $daemon);

    $node = Node::factory()->create();
    $allocation = Allocation::factory()->create(['node_id' => $node->id, 'server_id' => null]);
    // A factory egg has no variables, so no required environment values get in the way.
    $egg = Egg::factory()->create();

    livewire(CreateServer::class)
        ->fillForm([
            'name' => 'test-server',
            'node_id' => $node->id,
            'owner_id' => $this->admin->id,
            'allocation_id' => $allocation->id,
            'egg_id' => $egg->id,
            'startup' => 'java -jar test.jar',
            'image' => 'ghcr.io/pelican-eggs/yolks:java_21',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('servers', [
        'name' => 'test-server',
        'node_id' => $node->id,
        'owner_id' => $this->admin->id,
        'egg_id' => $egg->id,
    ]);
});

it('can create a server with an icon', function (bool $nodeFails, bool $diskFails) {
    Storage::fake('public');
    if ($diskFails) {
        // A file in place of the directory the icons are stored in.
        Storage::disk('public')->put('icons', '');
    }
    $node = Node::factory()->create();
    $icon = UploadedFile::fake()->image('icon.jpeg', 32, 32);

    $daemon = Mockery::mock(DaemonServerRepository::class);
    $daemon->shouldReceive('setServer')->andReturnSelf();
    $daemon->shouldReceive('delete');
    $nodeFails ? $daemon->expects('create')->andThrow(new ConnectionException()) : $daemon->expects('create')->andReturnUndefined();
    $this->swap(DaemonServerRepository::class, $daemon);

    $page = livewire(CreateServer::class)
        ->fillForm([
            'icon' => $icon,
            'name' => 'icon-server',
            'node_id' => $node->id,
            'owner_id' => $this->admin->id,
            'allocation_id' => Allocation::factory()->create(['node_id' => $node->id, 'server_id' => null])->id,
            'egg_id' => Egg::factory()->create()->id,
            'startup' => 'java -jar test.jar',
            'image' => 'ghcr.io/pelican-eggs/yolks:java_21',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $server = Server::query()->where('name', 'icon-server')->first();
    if ($nodeFails) {
        expect($server)->toBeNull()->and(Storage::disk('public')->allFiles())->toBeEmpty();
    } elseif ($diskFails) {
        // The server exists on the node by now, so only the icon is reported.
        $page->assertNotified(trans('admin/egg.import.could_not_write'))->assertRedirect();
        expect($server)->not->toBeNull();
    } else {
        expect(Storage::disk('public')->allFiles())->toBe(["icons/server/$server->uuid.jpg"]);
    }
})->with(['created' => [false, false], 'node offline' => [true, false], 'icon not stored' => [false, true]]);

it('can edit a server', function () {
    $server = Server::factory()->withNode()->create();

    // Renaming is excluded from the daemon sync diff, so no daemon call happens.
    livewire(EditServer::class, ['record' => $server->getKey()])
        ->fillForm([
            'name' => 'renamed-server',
            'allocation_limit' => 0,
            'database_limit' => 0,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('servers', ['id' => $server->id, 'name' => 'renamed-server']);
});

it('validates a text startup variable as the string that is stored', function (mixed $value, array $rules) {
    $server = Server::factory()->withNode()->create();
    $variable = EggVariable::factory()->create(['egg_id' => $server->egg_id, 'env_variable' => 'SLOTS', 'default_value' => '10', 'rules' => $rules, 'user_viewable' => true, 'user_editable' => true]);
    $server->ensureVariablesExist();

    $page = livewire(EditServer::class, ['record' => $server->getKey()])->fillForm(['allocation_limit' => 0, 'database_limit' => 0]);
    $key = collect($page->get('data.server_variables'))->search(fn (array $item) => $item['variable_id'] === $variable->id);

    // The form state belongs to the client, which can set it to any type.
    $page->set("data.server_variables.$key.variable_value", $value)
        ->call('save')
        ->assertHasFormErrors(["server_variables.$key.variable_value" => 'string']);

    expect($server->serverVariables()->where('variable_id', $variable->id)->value('variable_value'))->toBe('10');
})->with([
    'a boolean' => [false, ['required', 'not_in:0']],
    'a list' => [[str_repeat('x', 30)], ['required', 'max:20']],
]);

it('can delete a server', function () {
    $daemon = Mockery::mock(DaemonServerRepository::class);
    $daemon->shouldReceive('setServer')->andReturnSelf();
    // Rendering the edit page polls the server's container status.
    $daemon->shouldReceive('getState')->andReturn(ContainerStatus::Offline);
    $daemon->shouldReceive('delete');
    $this->swap(DaemonServerRepository::class, $daemon);

    $server = Server::factory()->withNode()->create();

    livewire(EditServer::class, ['record' => $server->getKey()])
        ->callAction(TestAction::make('Delete'));

    $this->assertDatabaseMissing('servers', ['id' => $server->id]);
});

it('moves the primary allocation when it is removed from a server', function () {
    $server = createServerModel();
    $primary = $server->allocation;
    $primary->update(['notes' => 'mine', 'is_locked' => true]);
    $other = Allocation::factory()->forServer($server)->create();

    livewire(AllocationsRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->callAction(TestAction::make('dissociate')->table($primary))
        ->assertNotified();

    expect($primary->refresh())
        ->server_id->toBeNull()
        ->notes->toBeNull()
        ->is_locked->toBeFalse()
        ->and($server->refresh()->allocation_id)->toBe($other->id);
});

it('clears the primary allocation when the last allocation is removed from a server', function () {
    $server = createServerModel();
    $primary = $server->allocation;

    livewire(AllocationsRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->callAction(TestAction::make('dissociate')->table($primary));

    $server->refresh();

    expect($server->allocation_id)->toBeNull()
        ->and(json_encode($server->getAllocationMappings()))->toBe('{"":[]}');
});

it('moves the primary allocation when it is removed from a server in bulk', function () {
    $server = createServerModel();
    $primary = $server->allocation;
    [$removed, $kept] = Allocation::factory()->count(2)->forServer($server)->create(['notes' => 'mine', 'is_locked' => true]);

    livewire(AllocationsRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->selectTableRecords([$primary->id, $removed->id])
        ->callAction(TestAction::make('dissociate')->table()->bulk())
        ->assertNotified();

    expect($primary->refresh()->server_id)->toBeNull()
        ->and($removed->refresh())
        ->server_id->toBeNull()
        ->notes->toBeNull()
        ->is_locked->toBeFalse()
        ->and($kept->refresh())
        ->server_id->toBe($server->id)
        ->notes->toBe('mine')
        ->and($server->refresh()->allocation_id)->toBe($kept->id);
});

it('non root admin without permission cannot create servers', function () {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    // Egg permission is on purpose, we check the wrong permissions.
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Egg->viewAny(), 'web'));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(CreateServer::class)->assertForbidden();
});

it('creates a server allocation with the chosen protocol', function () {
    $server = createServerModel();

    livewire(AllocationsRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->callAction(TestAction::make('create')->table(), [
            'allocation_ip' => '10.0.0.9',
            'protocol' => AllocationProtocol::Udp->value,
            'allocation_ports' => ['19132'],
        ])
        ->assertHasNoFormErrors();

    $allocation = Allocation::query()->where('server_id', $server->id)->where('port', 19132)->firstOrFail();

    expect($allocation->protocol)->toBe(AllocationProtocol::Udp)
        ->and($server->refresh()->getAllocationProtocols())->toBe(['10.0.0.9' => [19132 => 'udp']]);
});

it('changes the protocol of a server allocation from the table', function () {
    $server = createServerModel();
    $primary = $server->allocation;

    livewire(AllocationsRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->assertTableColumnExists('protocol')
        ->call('updateTableColumnState', 'protocol', (string) $primary->getKey(), AllocationProtocol::Tcp->value);

    expect($primary->refresh()->protocol)->toBe(AllocationProtocol::Tcp);
});

it('does not let a user without allocation update permission change the protocol', function () {
    $server = createServerModel();
    $primary = $server->allocation;
    $protocol = $primary->protocol;

    $role = Role::factory()->create(['name' => 'Allocation Viewer', 'guard_name' => 'web']);
    foreach ([RolePermissionModels::Server->viewAny(), RolePermissionModels::Server->view(), RolePermissionModels::Server->update(), RolePermissionModels::Allocation->viewAny()] as $ability) {
        $role->givePermissionTo(Permission::findOrCreate($ability, 'web'));
    }
    [$user] = generateTestAccount();
    $user->syncRoles($role);
    $this->actingAs($user);

    livewire(AllocationsRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->call('updateTableColumnState', 'protocol', (string) $primary->getKey(), AllocationProtocol::Udp->value);

    expect($primary->refresh()->protocol)->toBe($protocol);
});

it('only offers allocations of nodes the administrator can access when creating a server', function () {
    $visibleNode = Node::factory()->create();
    $hiddenNode = Node::factory()->create();
    $visible = Allocation::factory()->create(['node_id' => $visibleNode->id]);
    Allocation::factory()->create(['node_id' => $hiddenNode->id]);

    $role = Role::factory()->create(['name' => 'Node admin', 'guard_name' => 'web']);
    $role->givePermissionTo([
        Permission::findOrCreate(RolePermissionModels::Server->viewAny(), 'web'),
        Permission::findOrCreate(RolePermissionModels::Server->create(), 'web'),
    ]);
    $role->nodes()->sync([$visibleNode->id]);
    [$nodeAdmin] = generateTestAccount();
    $nodeAdmin->syncRoles($role);
    $this->actingAs($nodeAdmin);

    $page = livewire(CreateServer::class);
    $options = fn () => $page->instance()->getSchemaComponent('form.allocation_id')->getOptions();

    $page->set('data.node_id', (string) $visibleNode->id);
    expect(array_keys($options()))->toBe([$visible->id]);

    // The node select only offers accessible nodes, but the form state can be set to any.
    $page->set('data.node_id', (string) $hiddenNode->id);
    expect($options())->toBeEmpty();
});

it('only offers allocations of nodes the administrator can access when transferring a server', function () {
    $daemon = Mockery::mock(DaemonServerRepository::class);
    $daemon->shouldReceive('setServer')->andReturnSelf();
    $daemon->shouldReceive('getState')->andReturn(ContainerStatus::Offline);
    $this->swap(DaemonServerRepository::class, $daemon);

    $server = createServerModel();
    $visibleNode = Node::factory()->create();
    $hiddenNode = Node::factory()->create();
    $visible = Allocation::factory()->create(['node_id' => $visibleNode->id]);
    Allocation::factory()->create(['node_id' => $hiddenNode->id]);

    $role = Role::factory()->create(['name' => 'Node admin', 'guard_name' => 'web']);
    $role->givePermissionTo([
        Permission::findOrCreate(RolePermissionModels::Server->viewAny(), 'web'),
        Permission::findOrCreate(RolePermissionModels::Server->update(), 'web'),
    ]);
    $role->nodes()->sync([$server->node_id, $visibleNode->id]);
    [$nodeAdmin] = generateTestAccount();
    $nodeAdmin->syncRoles($role);
    $this->actingAs($nodeAdmin);

    $page = livewire(EditServer::class, ['record' => $server->getKey()])
        ->mountAction(TestAction::make('exclude_transfer')->schemaComponent(true));
    $options = fn (string $field) => $page->instance()->getSchemaComponent("mountedActionSchema0.$field")->getOptions();

    $page->set('mountedActions.0.data.node_id', (string) $visibleNode->id);

    expect(array_keys($options('allocation_id')))->toBe([$visible->id])
        ->and(array_keys($options('allocation_additional')))->toBe([$visible->id]);

    // The node select only offers accessible nodes, but the form state can be set to any.
    $page->set('mountedActions.0.data.node_id', (string) $hiddenNode->id);

    expect($options('allocation_id'))->toBeEmpty()
        ->and($options('allocation_additional'))->toBeEmpty();
});

it('only accepts mounts allowed for the node and egg of the edited server', function () {
    $server = Server::factory()->withNode()->create(['allocation_limit' => 0, 'database_limit' => 0]);

    $allowed = serverMount('allowed');
    $allowed->nodes()->sync([$server->node_id]);
    $allowed->eggs()->sync([$server->egg_id]);
    $otherNode = serverMount('other-node');
    $otherNode->nodes()->sync([Node::factory()->create()->id]);
    $otherEgg = serverMount('other-egg');
    $otherEgg->eggs()->sync([Egg::factory()->create()->id]);

    // The node and egg fields are disabled, but their form state is still client controlled.
    foreach ([[], ['node_id' => null], ['egg_id' => null], ['node_id' => null, 'egg_id' => null]] as $state) {
        livewire(EditServer::class, ['record' => $server->getKey()])
            ->fillForm($state + ['mounts' => [$allowed->id, $otherNode->id, $otherEgg->id]])
            ->call('save')
            ->assertHasFormErrors(['mounts.1', 'mounts.2']);

        expect($server->mounts()->count())->toBe(0);
    }

    livewire(EditServer::class, ['record' => $server->getKey()])
        ->fillForm(['node_id' => null, 'mounts' => [$allowed->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($server->mounts()->pluck('mounts.id')->all())->toBe([$allowed->id]);
});

it('keeps offering a mount that is attached but no longer allowed for the node', function () {
    $server = Server::factory()->withNode()->create(['allocation_limit' => 0, 'database_limit' => 0]);

    $mount = serverMount('moved');
    $server->mounts()->sync([$mount->id]);
    $mount->nodes()->sync([Node::factory()->create()->id]);

    livewire(EditServer::class, ['record' => $server->getKey()])
        ->assertFormFieldExists('mounts', fn (CheckboxList $field) => array_keys($field->getOptions()) === [$mount->id])
        ->fillForm(['description' => 'changed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($server->refresh()->description)->toBe('changed')
        ->and($server->mounts()->pluck('mounts.id')->all())->toBe([$mount->id]);

    livewire(EditServer::class, ['record' => $server->getKey()])
        ->fillForm(['mounts' => []])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($server->mounts()->count())->toBe(0);
});

// Filament adds the array rule to fields that validate each item against their options.
it('rejects mounts that are not sent as a list', function () {
    $server = Server::factory()->withNode()->create(['allocation_limit' => 0, 'database_limit' => 0]);

    $otherNode = serverMount('other-node');
    $otherNode->nodes()->sync([Node::factory()->create()->id]);

    livewire(EditServer::class, ['record' => $server->getKey()])
        ->set('data.mounts', (string) $otherNode->id)
        ->call('save')
        ->assertHasFormErrors(['mounts']);

    expect($server->mounts()->count())->toBe(0);
});

it('only offers mounts of accessible nodes when creating a server', function () {
    $node = Node::factory()->create();
    $foreignNode = Node::factory()->create();
    $egg = Egg::factory()->create();

    $unrestricted = serverMount('unrestricted');
    $own = serverMount('own-node');
    $own->nodes()->sync([$node->id]);
    $foreign = serverMount('foreign-node');
    $foreign->nodes()->sync([$foreignNode->id]);

    $role = Role::factory()->create(['name' => 'Server Creator', 'guard_name' => 'web']);
    $role->givePermissionTo([
        Permission::findOrCreate(RolePermissionModels::Server->viewAny(), 'web'),
        Permission::findOrCreate(RolePermissionModels::Server->create(), 'web'),
    ]);
    $role->nodes()->sync([$node->id]);
    [$user] = generateTestAccount();
    $user->syncRoles($role);
    $this->actingAs($user);

    $offers = fn (array $ids) => fn (CheckboxList $field) => array_keys($field->getOptions()) == $ids;

    livewire(CreateServer::class)
        ->set('data.egg_id', $egg->id)
        ->set('data.node_id', $node->id)
        ->assertFormFieldExists('mounts', $offers([$unrestricted->id, $own->id]))
        // The node select only offers accessible nodes, but the form state can be set to any.
        ->set('data.node_id', $foreignNode->id)
        ->assertFormFieldExists('mounts', $offers([$unrestricted->id]))
        ->set('data.node_id', null)
        ->assertFormFieldExists('mounts', $offers([$unrestricted->id]));
});

it('asks for confirmation before suspending a server', function () {
    $server = Server::factory()->create();

    livewire(EditServer::class, ['record' => $server->getKey()])
        ->mountAction(TestAction::make('exclude_toggle_suspend')->schemaComponent(true))
        ->assertActionMounted(TestAction::make('exclude_toggle_suspend')->schemaComponent(true))
        ->assertMountedActionModalSee(trans('admin/server.notifications.server_suspend_help'));

    expect($server->refresh()->isSuspended())->toBeFalse();
});

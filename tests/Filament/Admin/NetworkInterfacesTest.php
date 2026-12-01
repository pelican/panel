<?php

use App\Enums\RolePermissionModels;
use App\Enums\SubuserPermission;
use App\Filament\Admin\Resources\Nodes\Pages\EditNode;
use App\Filament\Admin\Resources\Nodes\RelationManagers\InterfacesRelationManager as NodeInterfacesRelationManager;
use App\Filament\Admin\Resources\Nodes\RelationManagers\NetworksRelationManager;
use App\Filament\Admin\Resources\Servers\Pages\CreateServer;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Filament\Admin\Resources\Servers\RelationManagers\InterfacesRelationManager as ServerInterfacesRelationManager;
use App\Filament\Server\Widgets\ServerInterfacesWidget;
use App\Models\Allocation;
use App\Models\Egg;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Role;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use Filament\Actions\AssociateAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);

    Http::fake(fn ($request) => $request->method() === 'GET' ? Http::response([
        [
            'id' => 'net-1',
            'name' => 'pelican_nw',
            'ipv4_enabled' => true,
            'ipv6_enabled' => false,
            'ipv4_range' => '172.18.0.0/16',
            'ipv6_range' => '',
            'ipv4_gateway' => '172.18.0.1',
            'ipv6_gateway' => '',
        ],
        [
            'id' => 'net-2',
            'name' => 'secondary_net',
            'ipv4_enabled' => true,
            'ipv6_enabled' => false,
            'ipv4_range' => '10.27.0.0/24',
            'ipv6_range' => '',
            'ipv4_gateway' => '10.27.0.1',
            'ipv6_gateway' => '',
        ],
    ]) : null);
});

afterEach(fn () => Filament::setCurrentPanel(null));

/** @param string[] $abilities */
function interfaceTestRole(string $name, array $abilities, ?Node $node = null): Role
{
    $role = Role::factory()->create(['name' => $name, 'guard_name' => 'web']);

    foreach ($abilities as $ability) {
        $role->givePermissionTo(Permission::findOrCreate($ability, 'web'));
    }

    // Without a node the role cannot target the server's node at all.
    if ($node) {
        $role->nodes()->attach($node->id);
    }

    return $role;
}

it('lists node docker networks and hides delete on default networks', function () {
    $node = Node::factory()->create();

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->assertSuccessful()
        ->assertCanSeeTableRecords(['pelican_nw', 'secondary_net'])
        ->assertActionHidden(TestAction::make('exclude_delete')->table('pelican_nw'))
        ->assertActionVisible(TestAction::make('exclude_delete')->table('secondary_net'));
});

it('creates and associates network interfaces on node and server relation managers', function () {
    $node = Node::factory()->create();
    $server = createServerModel(['node_id' => $node->id]);

    livewire(NodeInterfacesRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->assertSuccessful()
        ->callAction(TestAction::make(CreateAction::class)->table(), [
            'network' => 'secondary_net',
            'ipv4_address' => '10.27.0.15',
            'notes' => 'Pool IP',
        ])
        ->assertHasNoFormErrors();

    $interface = NetworkInterface::query()->where('node_id', $node->id)->where('ipv4_address', '10.27.0.15')->firstOrFail();

    livewire(ServerInterfacesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->assertSuccessful()
        ->callAction(TestAction::make(AssociateAction::class)->table(), [
            'recordId' => $interface->id,
        ])
        ->assertHasNoFormErrors();

    expect($interface->refresh()->server_id)->toBe($server->id);

    livewire(ServerInterfacesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->callAction(TestAction::make(DissociateAction::class)->table($interface));

    expect($interface->refresh()->server_id)->toBeNull();
});

it('refuses an interface another admin claimed first', function () {
    $node = Node::factory()->create();
    $server = createServerModel(['node_id' => $node->id]);
    $other = createServerModel(['node_id' => $node->id]);
    $interface = NetworkInterface::factory()->forServer($other)->create(['network' => 'secondary_net']);

    livewire(ServerInterfacesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->callAction(TestAction::make(AssociateAction::class)->table(), ['recordId' => $interface->id])
        // The select re-checks availability on submit, before the action claims anything.
        ->assertHasFormErrors(['recordId']);

    expect($interface->refresh()->server_id)->toBe($other->id);
});

it('warns once about interfaces the recreated range does not serve', function () {
    $node = Node::factory()->create();
    Http::fake(['*' => fn ($request) => Http::response(json_decode($request->body(), true) ?: [])]);

    NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'narrow_net',
        'ipv4_address' => '10.80.9.9',
    ]);

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->callAction(TestAction::make('create_network')->table(), [
            'name' => 'narrow_net',
            'enable_ipv4' => true,
            'ipv4_range' => '10.90.0.0/24',
            'set_ipv4_gateway' => true,
            'ipv4_gateway' => '10.90.0.1',
        ])
        ->assertHasNoFormErrors();

    // Pull the mailbox by hand so the count can be inspected; assertNotified consumes it.
    app(NotificationMailbox::class)->flush();
    $notifications = new Notifications();
    $notifications->mount();
    $notifications->pullNotifications();

    expect($notifications->notifications->filter(
        fn ($notification) => ($notification->toArray()['title'] ?? null) === trans_choice('admin/node.networks.created_unusable', 1)
    ))->toHaveCount(1);
});

it('reports a created network even when the response omits the ranges', function () {
    $node = Node::factory()->create();
    // Wings answering without the range/gateway keys must not turn a success into a failure.
    Http::fake(['*' => Http::response([])]);

    NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'bare_response',
        'ipv4_address' => '10.71.0.20',
    ]);

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->callAction(TestAction::make('create_network')->table(), [
            'name' => 'bare_response',
            'enable_ipv4' => true,
            'ipv4_range' => '10.71.0.0/24',
            'set_ipv4_gateway' => true,
            'ipv4_gateway' => '10.71.0.1',
        ])
        ->assertHasNoFormErrors()
        ->assertNotified(trans('admin/node.networks.created', ['name' => 'bare_response']))
        ->assertNotNotified(trans('admin/node.networks.create_failed'));
});

it('names the network in the delete confirmation', function () {
    $node = Node::factory()->create();

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->mountAction(TestAction::make('exclude_delete')->table('secondary_net'))
        ->assertSee('secondary_net');
});

it('re-syncs the network list after creating or deleting a network', function () {
    $node = Node::factory()->create();
    Http::fake(['*' => Http::response([])]);

    $networkGets = fn () => Http::recorded(fn ($request) => $request->method() === 'GET')->count();

    // Mount first, so the baseline already includes the GET the first render makes.
    $table = livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class]);

    $before = $networkGets();

    $table->callAction(TestAction::make('create_network')->table(), [
        'name' => 'brand_new',
        'driver' => 'bridge',
        'enable_ipv4' => true,
    ])
        ->assertHasNoFormErrors();

    expect($networkGets())->toBeGreaterThan($before);

    $before = $networkGets();

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->callAction(TestAction::make('exclude_delete')->table('secondary_net'));

    expect($networkGets())->toBeGreaterThan($before);
});

it('rejects a bad subnet or an out-of-range gateway before calling wings', function () {
    $node = Node::factory()->create();
    Http::fake(['*' => Http::response([])]);

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->callAction(TestAction::make('create_network')->table(), [
            'name' => 'bad_range',
            'enable_ipv4' => true,
            'ipv4_range' => '10.27.0.0',
        ])
        ->assertHasFormErrors(['ipv4_range']);

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->callAction(TestAction::make('create_network')->table(), [
            'name' => 'bad_gateway',
            'enable_ipv4' => true,
            'set_ipv4_gateway' => true,
            'ipv4_range' => '10.27.0.0/24',
            'ipv4_gateway' => '10.28.0.1',
        ])
        ->assertHasFormErrors(['ipv4_gateway']);

    Http::assertNotSent(fn ($request) => $request->method() === 'POST');
});

it('flags interfaces whose address the network no longer serves', function () {
    $node = Node::factory()->create();

    $missing = NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'gone_net',
        'ipv4_address' => '10.30.0.5',
    ]);

    $outside = NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'secondary_net',
        'ipv4_address' => '10.99.0.5',
    ]);

    $gateway = NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'secondary_net',
        'ipv4_address' => '10.27.0.1',
    ]);

    $healthy = NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'secondary_net',
        'ipv4_address' => '10.27.0.20',
    ]);

    livewire(NodeInterfacesRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->assertSuccessful();

    expect($missing->problemAgainst(null))->toContain('gone_net')
        ->and($outside->problemAgainst([
            'ipv4_enabled' => true,
            'ipv6_enabled' => false,
            'ipv4_range' => '10.27.0.0/24',
            'ipv6_range' => '',
            'ipv4_gateway' => '10.27.0.1',
            'ipv6_gateway' => '',
        ]))->toContain('10.99.0.5')
        ->and($gateway->problemAgainst([
            'ipv4_enabled' => true,
            'ipv6_enabled' => false,
            'ipv4_range' => '10.27.0.0/24',
            'ipv6_range' => '',
            'ipv4_gateway' => '10.27.0.1',
            'ipv6_gateway' => '',
        ]))->toContain('gateway')
        ->and($healthy->problemAgainst([
            'ipv4_enabled' => true,
            'ipv6_enabled' => false,
            'ipv4_range' => '10.27.0.0/24',
            'ipv6_range' => '',
            'ipv4_gateway' => '10.27.0.1',
            'ipv6_gateway' => '',
        ]))->toBeNull();
});

it('suggests the existing address space when recreating a network', function () {
    $node = Node::factory()->create();

    NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'secondary_net',
        'ipv4_address' => '10.27.0.40',
    ]);
    NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'secondary_net',
        'ipv4_address' => '10.27.0.1',
        'ipv6_address' => 'fd00:27::40',
    ]);

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->mountAction(TestAction::make('create_network')->table())
        ->fillForm(['name' => 'secondary_net'])
        ->assertSchemaStateSet([
            'enable_ipv4' => true,
            'enable_ipv6' => true,
            // The smallest block covering 10.27.0.1 and 10.27.0.40, floored at a /24.
            'ipv4_range' => '10.27.0.0/24',
            // .1 is held by an interface, so the gateway steps past it.
            'ipv4_gateway' => '10.27.0.2',
            'ipv6_range' => 'fd00:27::/64',
            'ipv6_gateway' => 'fd00:27::1',
            // Tickled, so the suggested gateways are enabled and get submitted.
            'set_ipv4_gateway' => true,
            'set_ipv6_gateway' => true,
        ]);
});

it('sends the suggested gateway instead of dropping it', function () {
    $node = Node::factory()->create();
    Http::fake(['*' => Http::response([])]);

    NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'seeded_net',
        'ipv4_address' => '10.61.0.20',
    ]);

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->mountAction(TestAction::make('create_network')->table())
        ->fillForm(['name' => 'seeded_net'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request['ipv4_range'] === '10.61.0.0/24'
        && $request['ipv4_gateway'] === '10.61.0.1');
});

it('clears the seeds when the name moves to a network without interfaces', function () {
    $node = Node::factory()->create();

    NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'seeded_net',
        'ipv4_address' => '10.62.0.20',
    ]);

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->mountAction(TestAction::make('create_network')->table())
        ->fillForm(['name' => 'seeded_net'])
        ->assertSchemaStateSet(['ipv4_range' => '10.62.0.0/24', 'set_ipv4_gateway' => true])
        ->fillForm(['name' => 'other_net'])
        ->assertSchemaStateSet([
            'ipv4_range' => null,
            'ipv4_gateway' => null,
            'set_ipv4_gateway' => false,
            'seeded_from' => null,
        ]);
});

it('keeps the broadcast address out of the suggestion', function () {
    $node = Node::factory()->create();

    foreach (range(1, 254) as $host) {
        NetworkInterface::factory()->create([
            'node_id' => $node->id,
            'network' => 'full_net',
            'ipv4_address' => "10.27.0.$host",
        ]);
    }

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->mountAction(TestAction::make('create_network')->table())
        ->fillForm(['name' => 'full_net'])
        ->assertSchemaStateSet([
            'ipv4_gateway' => '',
            'set_ipv4_gateway' => false,
        ]);
});

it('warns on a cold cache instead of skipping the node', function () {
    $node = Node::factory()->create();
    NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'never_created',
        'ipv4_address' => '10.44.0.5',
    ]);

    cache()->forget("nodes.$node->id.docker_networks");

    livewire(NodeInterfacesRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->assertSuccessful()
        ->assertSee('never_created');

    // The fetch fills the cache, which is what proves the node answered at all.
    expect(cache()->has("nodes.$node->id.docker_networks"))->toBeTrue();
});

it('leaves the gateway blank when the suggested subnet is full', function () {
    $node = Node::factory()->create();

    // Every host of 10.27.0.0/24 except the network address itself.
    foreach (range(1, 255) as $host) {
        NetworkInterface::factory()->create([
            'node_id' => $node->id,
            'network' => 'full_net',
            'ipv4_address' => "10.27.0.$host",
        ]);
    }

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->mountAction(TestAction::make('create_network')->table())
        ->fillForm(['name' => 'full_net'])
        ->assertSchemaStateSet([
            'ipv4_range' => '10.27.0.0/24',
            'ipv4_gateway' => '',
        ]);
});

it('suggests a subnet that spans the addresses it has to cover', function () {
    $node = Node::factory()->create();

    foreach (['10.27.0.40', '10.27.1.40'] as $address) {
        NetworkInterface::factory()->create([
            'node_id' => $node->id,
            'network' => 'wide_net',
            'ipv4_address' => $address,
        ]);
    }

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->mountAction(TestAction::make('create_network')->table())
        ->fillForm(['name' => 'wide_net'])
        ->assertSchemaStateSet(['ipv4_range' => '10.27.0.0/23']);
});

it('authorizes every interface write against the allocation ability', function () {
    $node = Node::factory()->create();
    $server = createServerModel(['node_id' => $node->id]);
    $interface = NetworkInterface::factory()->forServer($server)->create(['network' => 'secondary_net']);

    [$viewer] = generateTestAccount([]);
    $viewer->syncRoles(interfaceTestRole('Node Viewer', [
        RolePermissionModels::Node->viewAny(),
        RolePermissionModels::Node->view(),
        RolePermissionModels::Server->viewAny(),
        RolePermissionModels::Server->view(),
        RolePermissionModels::Allocation->viewAny(),
        RolePermissionModels::Allocation->view(),
    ], $node));
    $this->actingAs($viewer);

    livewire(ServerInterfacesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => ViewServer::class])
        ->assertSuccessful()
        ->assertActionHidden(TestAction::make(CreateAction::class)->table())
        ->assertActionHidden(TestAction::make(AssociateAction::class)->table())
        ->assertActionHidden(TestAction::make(DissociateBulkAction::class)->table());

    // Row actions are only mounted once authorized, so check the abilities directly.
    expect($viewer->can('create', NetworkInterface::class))->toBeFalse()
        ->and($viewer->can('attach', $interface))->toBeFalse()
        ->and($viewer->can('detach', $interface))->toBeFalse();

    // The inline notes editor has to be closed to them too, since it skips the policy.
    $column = livewire(ServerInterfacesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => ViewServer::class])
        ->instance()->getTable()->getColumn('notes');

    expect($column->record($interface)->isDisabled())->toBeTrue();

    [$editor] = generateTestAccount([]);
    // Owning the server is what lets them open the edit page at all.
    $server->update(['owner_id' => $editor->id]);
    $editor->syncRoles(interfaceTestRole('Allocation Editor', [
        RolePermissionModels::Node->viewAny(),
        RolePermissionModels::Node->view(),
        RolePermissionModels::Server->viewAny(),
        RolePermissionModels::Server->view(),
        RolePermissionModels::Server->update(),
        RolePermissionModels::Allocation->viewAny(),
        RolePermissionModels::Allocation->create(),
        RolePermissionModels::Allocation->update(),
        RolePermissionModels::Allocation->delete(),
    ], $node));
    $this->actingAs($editor);

    livewire(ServerInterfacesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->assertSuccessful()
        ->assertActionVisible(TestAction::make(CreateAction::class)->table())
        ->assertActionVisible(TestAction::make(AssociateAction::class)->table())
        ->assertActionVisible(TestAction::make(DissociateBulkAction::class)->table())
        ->assertActionVisible(TestAction::make(DissociateAction::class)->table($interface));

    $column = livewire(ServerInterfacesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->instance()->getTable()->getColumn('notes');

    expect($column->record($interface)->isDisabled())->toBeFalse();
});

it('creates an internal network without a gateway by default', function () {
    $node = Node::factory()->create();
    Http::fake(['*' => Http::response([])]);

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->mountAction(TestAction::make('create_network')->table())
        ->assertSchemaStateSet(['set_ipv4_gateway' => false])
        // Locked until the checkbox in the field's label is ticked.
        ->assertFormFieldDisabled('ipv4_gateway')
        ->set('mountedActions.0.data.set_ipv4_gateway', true)
        ->assertFormFieldEnabled('ipv4_gateway');

    // A gateway typed into the greyed out box is not sent until it is ticked.
    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->callAction(TestAction::make('create_network')->table(), [
            'name' => 'intranet',
            'internal' => true,
            'ipv4_range' => '10.50.0.0/24',
            'ipv4_gateway' => '10.50.0.1',
        ])
        ->assertHasNoFormErrors();

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request['ipv4_range'] === '10.50.0.0/24'
        && $request['ipv4_gateway'] === ''
        && $request['internal'] === true);

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->callAction(TestAction::make('create_network')->table(), [
            'name' => 'routed',
            'set_ipv4_gateway' => true,
            'ipv4_range' => '10.51.0.0/24',
            'ipv4_gateway' => '10.51.0.1',
        ])
        ->assertHasNoFormErrors();

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request['ipv4_gateway'] === '10.51.0.1');
});

it('renders server interfaces read-only in the server panel widget', function () {
    [$user, $server] = generateTestAccount([SubuserPermission::AllocationRead]);
    $interface = NetworkInterface::factory()->forServer($server)->create([
        'network' => 'secondary_net',
        'ipv4_address' => '10.27.0.99',
        'notes' => 'Internal backend',
    ]);

    Filament::setCurrentPanel(Filament::getPanel('server'));
    Filament::setTenant($server);
    $this->actingAs($user);

    livewire(ServerInterfacesWidget::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$interface])
        ->assertSee('secondary_net')
        ->assertSee('10.27.0.99');
});

it('attaches selected network interfaces when creating a server', function () {
    $daemon = Mockery::mock(DaemonServerRepository::class);
    $daemon->expects('setServer')->andReturnSelf();
    $daemon->expects('create')->andReturnUndefined();
    $this->swap(DaemonServerRepository::class, $daemon);

    $node = Node::factory()->create();
    $allocation = Allocation::factory()->create(['node_id' => $node->id, 'server_id' => null]);
    $interface = NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'server_id' => null,
        'network' => 'secondary_net',
        'ipv4_address' => '10.27.0.88',
    ]);
    $egg = Egg::factory()->create();

    livewire(CreateServer::class)
        ->fillForm([
            'name' => 'server-with-interface',
            'node_id' => $node->id,
            'owner_id' => $this->admin->id,
            'allocation_id' => $allocation->id,
            'network_interfaces' => [$interface->id],
            'egg_id' => $egg->id,
            'startup' => 'java -jar test.jar',
            'image' => 'ghcr.io/pelican-eggs/yolks:java_21',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $server = Server::query()->where('name', 'server-with-interface')->firstOrFail();

    expect($interface->refresh()->server_id)->toBe($server->id);
});

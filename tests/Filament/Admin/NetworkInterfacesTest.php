<?php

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
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);

    Http::fake([
        '*/api/system/docker/networks' => Http::response([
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
        ]),
    ]);
});

afterEach(fn () => Filament::setCurrentPanel(null));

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

    $before = $networkGets();

    livewire(NetworksRelationManager::class, ['ownerRecord' => $node, 'pageClass' => EditNode::class])
        ->callAction(TestAction::make('create_network')->table(), [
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
            'ipv4_range' => '10.27.0.0/24',
            // .1 is held by an interface, so the gateway steps past it.
            'ipv4_gateway' => '10.27.0.2',
            'ipv6_range' => 'fd00:27::/64',
            'ipv6_gateway' => 'fd00:27::1',
        ]);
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

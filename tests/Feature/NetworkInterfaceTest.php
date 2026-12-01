<?php

use App\Exceptions\DisplayException;
use App\Exceptions\Service\Allocation\ServerUsingAllocationException;
use App\Models\Allocation;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Allocations\NetworkInterfaceAssignmentService;
use App\Services\Servers\ServerConfigurationStructureService;
use App\Services\Servers\ServerCreationService;
use App\Services\Servers\ServerDeletionService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    // Answer GET network listings here; POST and DELETE fall through to the stubs
    // each test registers, since Http::fake() appends to the ones already in place.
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
            'name' => 'dual_net',
            'ipv4_enabled' => true,
            'ipv6_enabled' => true,
            'ipv4_range' => '10.27.0.0/24',
            'ipv6_range' => 'fd00:27::/64',
            'ipv4_gateway' => '10.27.0.1',
            'ipv6_gateway' => 'fd00:27::1',
        ],
        [
            'id' => 'net-host',
            'name' => 'host',
            'ipv4_enabled' => false,
            'ipv6_enabled' => false,
            'ipv4_range' => '',
            'ipv6_range' => '',
            'ipv4_gateway' => '',
            'ipv6_gateway' => '',
        ],
    ]) : null);
});

it('serializes additional_networks as an object in server configuration structure', function () {
    $server = createServerModel();
    /** @var ServerConfigurationStructureService $structureService */
    $structureService = app(ServerConfigurationStructureService::class);

    $emptyConfig = $structureService->handle($server);
    expect(json_encode($emptyConfig['allocations']['additional_networks']))->toBe('{}');

    NetworkInterface::factory()->forServer($server)->create([
        'network' => 'pelican_nw',
        'ipv4_address' => '172.18.0.42',
        'ipv6_address' => null,
    ]);

    NetworkInterface::factory()->forServer($server)->create([
        'network' => 'dual_net',
        'ipv4_address' => '10.27.0.42',
        'ipv6_address' => 'fd00:27::42',
    ]);

    $config = $structureService->handle($server->refresh());

    expect((array) $config['allocations']['additional_networks'])->toBe([
        'pelican_nw' => [
            'ipv4_address' => '172.18.0.42',
        ],
        'dual_net' => [
            'ipv4_address' => '10.27.0.42',
            'ipv6_address' => 'fd00:27::42',
        ],
    ]);
});

it('validates subnet, gateway, uniqueness, and per-server network conflicts', function () {
    $server = createServerModel();
    $node = $server->node;
    /** @var NetworkInterfaceAssignmentService $service */
    $service = app(NetworkInterfaceAssignmentService::class);

    // Gateway IP is rejected
    expect(fn () => $service->handle($node, [
        'network' => 'dual_net',
        'ipv4_address' => '10.27.0.1',
    ]))->toThrow(DisplayException::class);

    // IP outside subnet is rejected
    expect(fn () => $service->handle($node, [
        'network' => 'dual_net',
        'ipv4_address' => '10.28.0.42',
    ]))->toThrow(DisplayException::class);

    expect(fn () => $service->handle($node, [
        'network' => 'dual_net',
        'ipv6_address' => 'fd00:28::42',
    ]))->toThrow(DisplayException::class);

    // Valid dual-stack creation attached to server
    $interface = $service->handle($node, [
        'network' => 'dual_net',
        'ipv4_address' => '10.27.0.42',
        'ipv6_address' => 'fd00:27::42',
        'notes' => 'Secondary VLAN',
    ], $server);

    expect($interface->server_id)->toBe($server->id)
        ->and($interface->ipv4_address)->toBe('10.27.0.42')
        ->and($interface->ipv6_address)->toBe('fd00:27::42')
        ->and($interface->notes)->toBe('Secondary VLAN');

    // Duplicate IP on same node and network is rejected
    expect(fn () => $service->handle($node, [
        'network' => 'dual_net',
        'ipv4_address' => '10.27.0.42',
    ]))->toThrow(DisplayException::class);

    // Second interface on the same network for the same server is rejected
    expect(fn () => $service->handle($node, [
        'network' => 'dual_net',
        'ipv4_address' => '10.27.0.43',
    ], $server))->toThrow(DisplayException::class);
});

it('prevents deleting an assigned interface and releases interfaces on dissociate or server deletion', function () {
    $server = createServerModel();
    $interface = NetworkInterface::factory()->forServer($server)->create([
        'network' => 'pelican_nw',
        'ipv4_address' => '172.18.0.50',
        'notes' => 'Static default network IP',
    ]);

    expect(fn () => $interface->delete())->toThrow(ServerUsingAllocationException::class);

    $server->releaseNetworkInterfaces([$interface->id]);

    expect($interface->refresh())
        ->server_id->toBeNull()
        ->notes->toBe('Static default network IP');

    // Re-attach and verify server deletion releases the interface back to the pool
    $interface->update(['server_id' => $server->id]);

    $this->mock(DaemonServerRepository::class)
        ->shouldReceive('setServer->delete')
        ->once();

    app(ServerDeletionService::class)->handle($server);

    expect($interface->refresh())
        ->server_id->toBeNull()
        ->notes->toBe('Static default network IP');
});

it('reports an interface that no longer fits its network', function () {
    $interface = NetworkInterface::factory()->create([
        'network' => 'dual_net',
        'ipv4_address' => '10.99.0.5',
        'ipv6_address' => null,
    ]);

    $network = [
        'ipv4_enabled' => true,
        'ipv6_enabled' => false,
        'ipv4_range' => '10.27.0.0/24',
        'ipv6_range' => '',
        'ipv4_gateway' => '10.27.0.1',
        'ipv6_gateway' => '',
    ];

    expect($interface->problemAgainst($network))->toContain('10.99.0.5')
        ->and($interface->problemAgainst(null))->toContain('dual_net');

    $interface->update(['ipv4_address' => '10.27.0.42']);
    expect($interface->problemAgainst($network))->toBeNull();

    // The family was switched off on the network after the address was handed out.
    $interface->update(['ipv6_address' => 'fd00:27::42']);
    expect($interface->problemAgainst($network))->toContain('fd00:27::42');
});

it('keeps notes on a pool interface and across a release', function () {
    $server = createServerModel();
    $interface = NetworkInterface::factory()->create([
        'node_id' => $server->node_id,
        'network' => 'pelican_nw',
        'ipv4_address' => '172.18.0.60',
    ]);

    $interface->update(['notes' => 'reserved for later']);
    expect($interface->refresh()->notes)->toBe('reserved for later');

    $interface->update(['server_id' => $server->id]);
    expect($interface->refresh()->notes)->toBe('reserved for later');

    $server->releaseNetworkInterfaces([$interface->id]);
    expect($interface->refresh()->notes)->toBe('reserved for later');
});

it('fails creation when a requested interface is no longer available', function () {
    $node = Node::factory()->create();
    $server = createServerModel(['node_id' => $node->id]);
    $taken = NetworkInterface::factory()->create([
        'node_id' => $node->id,
        'network' => 'pelican_nw',
        'ipv4_address' => '172.18.0.70',
        'server_id' => $server->id,
    ]);

    // A spare allocation, so the server's own unique allocation rule cannot trip first.
    $allocation = Allocation::factory()->create(['node_id' => $node->id, 'server_id' => null]);
    $service = app(ServerCreationService::class);

    $this->mock(DaemonServerRepository::class, fn ($mock) => $mock->shouldNotReceive('setServer'));

    expect(fn () => $service->handle([
        'node_id' => $node->id,
        'name' => 'stale-interface',
        'owner_id' => $server->owner_id,
        'allocation_id' => $allocation->id,
        'egg_id' => $server->egg_id,
        'memory' => 512,
        'swap' => 0,
        'disk' => 512,
        'io' => 500,
        'cpu' => 100,
        'network_interfaces' => [$taken->id],
    ]))->toThrow(DisplayException::class, 'no longer available');

    expect(Server::query()->where('name', 'stale-interface')->exists())->toBeFalse();
});

it('omits empty driver options but sends them as a JSON object otherwise', function () {
    $node = Node::factory()->create();
    Http::fake(['*/api/system/docker/networks' => Http::response([])]);

    $node->createDockerNetwork(['name' => 'no_options', 'driver' => 'bridge', 'options' => []]);

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && !array_key_exists('options', $request->data()));

    $node->createDockerNetwork([
        'name' => 'with_options',
        'driver' => 'bridge',
        'options' => ['com.docker.network.driver.mtu' => '1400'],
    ]);

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_contains($request->body(), '"options":{"com.docker.network.driver.mtu":"1400"}'));
});

it('sends real booleans', function () {
    $node = Node::factory()->create();
    Http::fake(['*/api/system/docker/networks' => Http::response([])]);

    $node->createDockerNetwork(['name' => 'bools', 'enable_ipv4' => false, 'enable_ipv6' => true]);

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_contains($request->body(), '"enable_ipv4":false')
        && str_contains($request->body(), '"enable_ipv6":true'));
});

it('surfaces the wings message when a network cannot be created or deleted', function () {
    $node = Node::factory()->create();

    Http::fake([
        '*/api/system/docker/networks' => Http::response(['error' => 'invalid network name "1x"'], 422),
    ]);

    expect(fn () => $node->createDockerNetwork(['name' => '1x']))
        ->toThrow(DisplayException::class, 'invalid network name');

    Http::fake([
        '*/api/system/docker/networks/*' => Http::response(['error' => 'network is still in use'], 409),
    ]);

    expect(fn () => $node->deleteDockerNetwork('net_x'))
        ->toThrow(DisplayException::class, 'network is still in use');
});

it('forgets the cached network list after a change', function () {
    $node = Node::factory()->create();
    Http::fake(['*' => Http::response([])]);
    $key = "nodes.$node->id.docker_networks";

    cache()->put($key, ['stale' => []], now()->addMinutes(5));
    $node->createDockerNetwork(['name' => 'fresh']);
    expect(cache()->has($key))->toBeFalse();

    cache()->put($key, ['stale' => []], now()->addMinutes(5));
    $node->deleteDockerNetwork('fresh');
    expect(cache()->has($key))->toBeFalse();
});

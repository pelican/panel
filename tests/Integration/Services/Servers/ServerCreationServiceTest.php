<?php

namespace App\Tests\Integration\Services\Servers;

use App\Models\Allocation;
use App\Models\Egg;
use App\Models\Node;
use App\Models\Objects\DeploymentObject;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Servers\ServerCreationService;
use App\Tests\Integration\IntegrationTestCase;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;

class ServerCreationServiceTest extends IntegrationTestCase
{
    use WithFaker;

    protected MockInterface $daemonServerRepository;

    protected Egg $bungeecord;

    /**
     * Stub the calls to daemon so that we don't actually hit those API endpoints.
     */
    protected function setUp(): void
    {
        parent::setUp();

        /* @noinspection PhpFieldAssignmentTypeMismatchInspection */
        $this->bungeecord = Egg::query()
            ->where('author', 'panel@example.com')
            ->where('name', 'Bungeecord')
            ->firstOrFail();

        $this->daemonServerRepository = \Mockery::mock(DaemonServerRepository::class);
        $this->swap(DaemonServerRepository::class, $this->daemonServerRepository);
    }

    /**
     * Test that a server can be created when a deployment object is provided to the service.
     *
     * This doesn't really do anything super complicated, we'll rely on other more specific
     * tests to cover that the logic being used does indeed find suitable nodes and ports. For
     * this test we just care that it is recognized and passed off to those functions.
     */
    public function test_server_is_created_with_deployment_object(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        /** @var Node $node */
        $node = Node::factory()->create();

        /** @var Allocation[]|Collection $allocations */
        $allocations = Allocation::factory()->times(5)->create([
            'node_id' => $node->id,
        ]);

        $deployment = (new DeploymentObject())->setDedicated(true)->setPorts([
            $allocations[0]->port,
        ]);

        $egg = $this->cloneEggAndVariables($this->bungeecord);
        // We want to make sure that the validator service runs as an admin, and not as a regular
        // user when saving variables.
        $egg->variables()->first()->update([
            'user_editable' => false,
        ]);

        $data = [
            'name' => $this->faker->name(),
            'description' => $this->faker->sentence(),
            'owner_id' => $user->id,
            'memory' => 256,
            'swap' => 128,
            'disk' => 100,
            'io' => 500,
            'cpu' => 0,
            'startup' => 'java server2.jar',
            'image' => 'java:8',
            'egg_id' => $egg->id,
            'allocation_additional' => [
                $allocations[4]->id,
            ],
            'environment' => [
                'BUNGEE_VERSION' => '123',
                'SERVER_JARFILE' => 'server2.jar',
            ],
            'start_on_completion' => true,
        ];

        $this->daemonServerRepository->expects('setServer->create')->with(true)->andReturnUndefined();

        try {
            $this->getService()->handle(array_merge($data, [
                'environment' => [
                    'BUNGEE_VERSION' => '',
                    'SERVER_JARFILE' => 'server2.jar',
                ],
            ]), $deployment);

            $this->fail('This execution pathway should not be reached.');
        } catch (ValidationException $exception) {
            $this->assertCount(1, $exception->errors());
            $this->assertArrayHasKey('environment.BUNGEE_VERSION', $exception->errors());
            $this->assertSame('The Bungeecord Version variable field is required.', $exception->errors()['environment.BUNGEE_VERSION'][0]);
        }

        $response = $this->getService()->handle($data, $deployment);

        $this->assertInstanceOf(Server::class, $response);
        $this->assertNotNull($response->uuid);
        $this->assertSame($response->uuid_short, substr($response->uuid, 0, 8));
        $this->assertSame($node->id, $response->node_id);
        $this->assertSame($egg->id, $response->egg_id);
        $this->assertCount(2, $response->variables);
        $this->assertSame('123', $response->variables()->firstWhere('env_variable', 'BUNGEE_VERSION')->server_value);
        $this->assertSame('server2.jar', $response->variables()->firstWhere('env_variable', 'SERVER_JARFILE')->server_value);

        foreach ($data as $key => $value) {
            if (in_array($key, ['allocation_additional', 'environment', 'start_on_completion'])) {
                continue;
            }

            $this->assertSame($value, $response->{$key}, "Failed asserting equality of '$key' in server response. Got: [{$response->{$key}}] Expected: [$value]");
        }

        $this->assertFalse($response->isSuspended());
        $this->assertFalse($response->oom_killer);
        $this->assertSame(0, $response->database_limit);
        $this->assertSame(0, $response->allocation_limit);
        $this->assertSame(0, $response->backup_limit);

        // The relation has no order, and PostgreSQL may return the rows in any order.
        $serverAllocations = $response->allocations()->orderBy('id')->get();
        $this->assertCount(2, $serverAllocations);
        $this->assertSame($response->allocation_id, $serverAllocations[0]->id);
        $this->assertSame($allocations[0]->id, $serverAllocations[0]->id);
        $this->assertSame($allocations[4]->id, $serverAllocations[1]->id);
    }

    /**
     * Test that a server without allocation can be created when a deployment object is
     * provided to the service.
     */
    public function test_server_without_allocation_is_created_with_deployment_object(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        /** @var Node $node */
        $node = Node::factory()->create();

        $deployment = new DeploymentObject();

        $egg = $this->cloneEggAndVariables($this->bungeecord);
        // We want to make sure that the validator service runs as an admin, and not as a regular
        // user when saving variables.
        $egg->variables()->first()->update([
            'user_editable' => false,
        ]);

        $data = [
            'name' => $this->faker->name(),
            'description' => $this->faker->sentence(),
            'owner_id' => $user->id,
            'memory' => 256,
            'swap' => 128,
            'disk' => 100,
            'io' => 500,
            'cpu' => 0,
            'startup' => 'java server2.jar',
            'image' => 'java:8',
            'egg_id' => $egg->id,
            'allocation_additional' => [],
            'environment' => [
                'BUNGEE_VERSION' => '123',
                'SERVER_JARFILE' => 'server2.jar',
            ],
            'start_on_completion' => true,
        ];

        $this->daemonServerRepository->expects('setServer->create')->with(true)->andReturnUndefined();

        try {
            $this->getService()->handle(array_merge($data, [
                'environment' => [
                    'BUNGEE_VERSION' => '',
                    'SERVER_JARFILE' => 'server2.jar',
                ],
            ]), $deployment);

            $this->fail('This execution pathway should not be reached.');
        } catch (ValidationException $exception) {
            $this->assertCount(1, $exception->errors());
            $this->assertArrayHasKey('environment.BUNGEE_VERSION', $exception->errors());
            $this->assertSame('The Bungeecord Version variable field is required.', $exception->errors()['environment.BUNGEE_VERSION'][0]);
        }

        $response = $this->getService()->handle($data, $deployment);

        $this->assertInstanceOf(Server::class, $response);
        $this->assertNotNull($response->uuid);
        $this->assertSame($response->uuid_short, substr($response->uuid, 0, 8));
        $this->assertSame($node->id, $response->node_id);
        $this->assertSame($egg->id, $response->egg_id);
        $this->assertCount(2, $response->variables);
        $this->assertSame('123', $response->variables()->firstWhere('env_variable', 'BUNGEE_VERSION')->server_value);
        $this->assertSame('server2.jar', $response->variables()->firstWhere('env_variable', 'SERVER_JARFILE')->server_value);

        foreach ($data as $key => $value) {
            if (in_array($key, ['allocation_additional', 'environment', 'start_on_completion'])) {
                continue;
            }

            $this->assertSame($value, $response->{$key}, "Failed asserting equality of '$key' in server response. Got: [{$response->{$key}}] Expected: [$value]");
        }

        $this->assertFalse($response->isSuspended());
        $this->assertFalse($response->oom_killer);
        $this->assertSame(0, $response->database_limit);
        $this->assertSame(0, $response->allocation_limit);
        $this->assertSame(0, $response->backup_limit);

        $this->assertEmpty($response->allocations);
        $this->assertNull($response->allocation_id);
    }

    /**
     * Test that an allocation passed alongside a deployment object without ports is not used,
     * as the deployment is what picks the allocation.
     */
    public function test_allocation_passed_with_deployment_object_without_ports_is_ignored(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        /** @var Node $node */
        $node = Node::factory()->create(['tags' => ['deployment']]);

        $other = $this->createServerModel();
        $this->assertNotSame($node->id, $other->node_id);

        /** @var Allocation $free */
        $free = Allocation::factory()->create(['node_id' => $node->id]);

        $deployment = (new DeploymentObject())->setTags(['deployment']);

        $data = [
            'name' => $this->faker->name(),
            'owner_id' => $user->id,
            'memory' => 256,
            'swap' => 128,
            'disk' => 100,
            'io' => 500,
            'cpu' => 0,
            'startup' => 'java server2.jar',
            'image' => 'java:8',
            'egg_id' => $this->bungeecord->id,
            'allocation_id' => $other->allocation_id,
            'allocation_additional' => [$free->id],
            'environment' => [
                'BUNGEE_VERSION' => '123',
                'SERVER_JARFILE' => 'server2.jar',
            ],
        ];

        $this->daemonServerRepository->expects('setServer->create')->andReturnUndefined();

        $response = $this->getService()->handle($data, $deployment);

        $this->assertSame($node->id, $response->node_id);
        $this->assertNull($response->allocation_id);
        $this->assertEmpty($response->allocations);
        $this->assertSame($other->id, $other->allocation->refresh()->server_id);
        $this->assertNull($free->refresh()->server_id);
    }

    /**
     * Test that a server is deleted from the Panel if daemon returns an error during the creation
     * process.
     */
    public function test_error_encountered_by_daemon_causes_server_to_be_deleted(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        /** @var Node $node */
        $node = Node::factory()->create();

        /** @var Allocation $allocation */
        $allocation = Allocation::factory()->create([
            'node_id' => $node->id,
        ]);

        $data = [
            'name' => $this->faker->name(),
            'description' => $this->faker->sentence(),
            'owner_id' => $user->id,
            'allocation_id' => $allocation->id,
            'node_id' => $allocation->node_id,
            'memory' => 256,
            'swap' => 128,
            'disk' => 100,
            'io' => 500,
            'cpu' => 0,
            'startup' => 'java server2.jar',
            'image' => 'java:8',
            'egg_id' => $this->bungeecord->id,
            'environment' => [
                'BUNGEE_VERSION' => '123',
                'SERVER_JARFILE' => 'server2.jar',
            ],
        ];

        $this->daemonServerRepository->expects('setServer->create')->andThrows(new ConnectionException());

        $this->daemonServerRepository->expects('setServer->delete')->andReturnUndefined();

        $this->expectException(ConnectionException::class);

        $this->getService()->handle($data);

        $this->assertDatabaseMissing('servers', ['owner_id' => $user->id]);
    }

    public function test_server_rejected_by_daemon_is_deleted(): void
    {
        $user = User::factory()->create();
        $allocation = Allocation::factory()->create(['node_id' => Node::factory()->create()->id]);

        $data = [
            'name' => $this->faker->name(),
            'owner_id' => $user->id,
            'allocation_id' => $allocation->id,
            'node_id' => $allocation->node_id,
            'memory' => 256,
            'swap' => 128,
            'disk' => 100,
            'io' => 500,
            'cpu' => 0,
            'startup' => 'java server2.jar',
            'image' => 'java:8',
            'egg_id' => $this->bungeecord->id,
            'environment' => [
                'BUNGEE_VERSION' => '123',
                'SERVER_JARFILE' => 'server2.jar',
            ],
        ];

        $this->daemonServerRepository->expects('setServer->create')->andThrows(new RequestException(new Response(new PsrResponse(422))));
        $this->daemonServerRepository->expects('setServer->delete')->andReturnUndefined();

        $this->expectException(RequestException::class);

        try {
            $this->getService()->handle($data);
        } finally {
            $this->assertDatabaseMissing('servers', ['owner_id' => $user->id]);
        }
    }

    public function test_before_daemon_callback_runs_before_the_daemon_is_asked_to_create_the_server(): void
    {
        $allocation = Allocation::factory()->create(['node_id' => Node::factory()->create()->id]);

        $data = [
            'name' => $this->faker->name(),
            'owner_id' => User::factory()->create()->id,
            'allocation_id' => $allocation->id,
            'node_id' => $allocation->node_id,
            'memory' => 256,
            'swap' => 128,
            'disk' => 100,
            'io' => 500,
            'cpu' => 0,
            'startup' => 'java server2.jar',
            'image' => 'java:8',
            'egg_id' => $this->bungeecord->id,
            'environment' => ['BUNGEE_VERSION' => '123', 'SERVER_JARFILE' => 'server2.jar'],
        ];

        $calls = [];
        $this->daemonServerRepository->expects('setServer->create')->andReturnUsing(function () use (&$calls): void {
            $calls[] = 'daemon';
        });

        $server = $this->getService()->handle($data, beforeDaemon: function (Server $server) use (&$calls): void {
            $this->assertTrue($server->exists);
            $calls[] = 'callback';
        });

        $this->assertSame(['callback', 'daemon'], $calls);
        $this->assertDatabaseHas('servers', ['id' => $server->id]);
    }

    /**
     * Test that an additional allocation belonging to a different node than the server is
     * not assigned to it.
     */
    public function test_additional_allocations_on_another_node_are_not_assigned(): void
    {
        $allocation = Allocation::factory()->create(['node_id' => Node::factory()->create()->id]);
        $additional = Allocation::factory()->create(['node_id' => $allocation->node_id]);
        $foreign = Allocation::factory()->create(['node_id' => Node::factory()->create()->id]);

        $data = [
            'name' => $this->faker->name(),
            'owner_id' => User::factory()->create()->id,
            'allocation_id' => $allocation->id,
            'allocation_additional' => [$additional->id, $foreign->id],
            'node_id' => $allocation->node_id,
            'memory' => 256,
            'swap' => 128,
            'disk' => 100,
            'io' => 500,
            'cpu' => 0,
            'startup' => 'java server2.jar',
            'image' => 'java:8',
            'egg_id' => $this->bungeecord->id,
            'environment' => ['BUNGEE_VERSION' => '123', 'SERVER_JARFILE' => 'server2.jar'],
        ];

        $this->daemonServerRepository->expects('setServer->create')->andReturnUndefined();

        $server = $this->getService()->handle($data);

        $this->assertEqualsCanonicalizing([$allocation->id, $additional->id], $server->allocations()->pluck('id')->all());
        $this->assertNull($foreign->refresh()->server_id);
        $this->assertFalse($foreign->is_locked);
    }

    private function getService(): ServerCreationService
    {
        return $this->app->make(ServerCreationService::class);
    }
}

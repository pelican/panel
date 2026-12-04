<?php

namespace App\Tests\Integration\Api\Client\Server\Allocation;

use App\Enums\SubuserPermission;
use App\Models\Allocation;
use App\Models\Role;
use App\Models\Server;
use App\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;

class DeleteAllocationTest extends ClientApiIntegrationTestCase
{
    /**
     * Test that an allocation is deleted from the server and the notes are properly reset
     * to an empty value on assignment.
     */
    #[DataProvider('permissionDataProvider')]
    public function test_allocation_can_be_deleted_from_server(array $permission): void
    {
        /** @var Server $server */
        [$user, $server] = $this->generateTestAccount($permission);
        $server->update(['allocation_limit' => 2]);

        /** @var Allocation $allocation */
        $allocation = Allocation::factory()->create([
            'server_id' => $server->id,
            'node_id' => $server->node_id,
            'notes' => 'hodor',
            'show_port' => false,
        ]);

        $this->actingAs($user)->deleteJson($this->link($allocation))->assertStatus(Response::HTTP_NO_CONTENT);

        $this->assertDatabaseHas('allocations', [
            'id' => $allocation->id,
            'is_locked' => false,
            'server_id' => null,
            'notes' => null,
            'show_port' => true,
        ]);
    }

    /**
     * Test that a locked allocation can't be deleted by the owner or a subuser of the server.
     */
    #[DataProvider('permissionDataProvider')]
    public function test_locked_allocation_cannot_be_deleted_from_server(array $permission): void
    {
        /** @var Server $server */
        [$user, $server] = $this->generateTestAccount($permission);
        $server->update(['allocation_limit' => 2]);

        $allocation = Allocation::factory()->forServer($server)->create(['is_locked' => true]);

        $this->actingAs($user)->deleteJson($this->link($allocation))
            ->assertStatus(Response::HTTP_BAD_REQUEST)
            ->assertJsonPath('errors.0.code', 'DisplayException')
            ->assertJsonPath('errors.0.detail', 'You cannot delete a locked allocation.');

        $this->assertDatabaseHas('allocations', ['id' => $allocation->id, 'server_id' => $server->id, 'is_locked' => true]);
    }

    /**
     * Test that a locked allocation can be deleted by an admin who can update the node, and that the lock is reset.
     */
    public function test_locked_allocation_can_be_deleted_by_admin(): void
    {
        /** @var Server $server */
        [$user, $server] = $this->generateTestAccount();
        $server->update(['allocation_limit' => 2]);
        $user->syncRoles(Role::getRootAdmin());

        $allocation = Allocation::factory()->forServer($server)->create(['is_locked' => true]);

        $this->actingAs($user)->deleteJson($this->link($allocation))->assertStatus(Response::HTTP_NO_CONTENT);

        $this->assertDatabaseHas('allocations', ['id' => $allocation->id, 'server_id' => null, 'is_locked' => false]);
    }

    /**
     * Test that the last allocation can't be deleted, so the server always keeps a port to bind to.
     */
    public function test_last_allocation_cannot_be_deleted_from_server(): void
    {
        /** @var Server $server */
        [$user, $server] = $this->generateTestAccount();
        $server->update(['allocation_limit' => 2]);

        $allocation = $server->allocation;

        $this->actingAs($user)->deleteJson($this->link($allocation))
            ->assertStatus(Response::HTTP_BAD_REQUEST)
            ->assertJsonPath('errors.0.code', 'DisplayException')
            ->assertJsonPath('errors.0.detail', 'You cannot delete the last allocation for this server.');

        $this->assertDatabaseHas('allocations', ['id' => $allocation->id, 'server_id' => $server->id]);
        $this->assertSame($allocation->id, $server->refresh()->allocation_id);
    }

    /**
     * Test that deleting the primary allocation makes one of the remaining allocations
     * the new primary allocation for the server.
     */
    public function test_primary_allocation_is_moved_when_deleted_from_server(): void
    {
        /** @var Server $server */
        [$user, $server] = $this->generateTestAccount();
        $server->update(['allocation_limit' => 2]);

        $allocation = $server->allocation;
        $other = Allocation::factory()->forServer($server)->create();

        $this->actingAs($user)->deleteJson($this->link($allocation))->assertStatus(Response::HTTP_NO_CONTENT);

        $this->assertSame($other->id, $server->refresh()->allocation_id);
        $this->assertDatabaseHas('activity_logs', ['event' => 'server:allocation.primary', 'properties->allocation' => $other->address]);
    }

    /**
     * Test that an error is returned if the user does not have permissiont to delete an allocation.
     */
    public function test_error_is_returned_if_user_does_not_have_permission(): void
    {
        /** @var Server $server */
        [$user, $server] = $this->generateTestAccount([SubuserPermission::AllocationCreate]);

        /** @var Allocation $allocation */
        $allocation = Allocation::factory()->create([
            'server_id' => $server->id,
            'node_id' => $server->node_id,
            'notes' => 'hodor',
        ]);

        $this->actingAs($user)->deleteJson($this->link($allocation))->assertForbidden();

        $this->assertDatabaseHas('allocations', ['id' => $allocation->id, 'server_id' => $server->id]);
    }

    /**
     * Test that an allocation can be deleted when the server has no allocation limit, matching the
     * Network page of the server panel.
     */
    #[DataProvider('emptyAllocationLimitDataProvider')]
    public function test_allocation_can_be_deleted_if_server_limit_is_not_defined(?int $limit): void
    {
        [$user, $server] = $this->generateTestAccount();
        $server->update(['allocation_limit' => $limit]);

        /** @var Allocation $allocation */
        $allocation = Allocation::factory()->forServer($server)->create(['notes' => 'Test notes']);

        $this->actingAs($user)->deleteJson($this->link($allocation))->assertNoContent();

        $allocation->refresh();
        $this->assertNull($allocation->notes);
        $this->assertNull($allocation->server_id);
    }

    public static function emptyAllocationLimitDataProvider(): array
    {
        return ['limit 0' => [0], 'no limit' => [null]];
    }

    /**
     * Test that an allocation cannot be deleted if it does not belong to the server instance.
     */
    public function test_error_is_returned_if_allocation_does_not_belong_to_server(): void
    {
        /** @var Server $server */
        [$user, $server] = $this->generateTestAccount();
        [, $server2] = $this->generateTestAccount();

        $this->actingAs($user)->deleteJson($this->link($server2->allocation))->assertNotFound();
        $this->actingAs($user)->deleteJson($this->link($server, "/network/allocations/{$server2->allocation_id}"))->assertNotFound();
    }

    public static function permissionDataProvider(): array
    {
        return [[[SubuserPermission::AllocationDelete]], [[]]];
    }
}

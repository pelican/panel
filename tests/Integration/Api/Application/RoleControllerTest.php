<?php

namespace App\Tests\Integration\Api\Application;

use App\Models\Role;

class RoleControllerTest extends ApplicationApiIntegrationTestCase
{
    public function test_role_cannot_be_created_with_root_admin_name(): void
    {
        $this->postJson('/api/application/roles', ['name' => Role::ROOT_ADMIN])
            ->assertUnprocessable();

        $this->assertDatabaseCount('roles', 1);
    }

    public function test_role_cannot_be_renamed_to_root_admin(): void
    {
        $role = Role::factory()->create(['name' => 'Staff', 'guard_name' => 'web']);

        $this->patchJson('/api/application/roles/' . $role->id, ['name' => Role::ROOT_ADMIN])
            ->assertUnprocessable();

        $this->assertDatabaseHas('roles', ['id' => $role->id, 'name' => 'Staff']);
    }
}

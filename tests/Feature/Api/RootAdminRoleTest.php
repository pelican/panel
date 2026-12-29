<?php

use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use App\Services\Acl\Api\AdminAcl;

it('refuses to rename the root admin role through the application api', function (): void {
    $user = User::factory()->create();
    $user->syncRoles(Role::getRootAdmin());
    $key = ApiKey::factory()->create([
        'user_id' => $user->id,
        'key_type' => ApiKey::TYPE_APPLICATION,
        'permissions' => [Role::RESOURCE_NAME => AdminAcl::READ | AdminAcl::WRITE],
    ]);

    $role = Role::getRootAdmin();

    $this->withHeader('Accept', 'application/vnd.panel.v1+json')
        ->withHeader('Authorization', 'Bearer ' . $key->identifier . $key->token)
        ->patchJson('/api/application/roles/' . $role->id, ['name' => 'Renamed'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.meta.source_field', 'name');

    expect($role->refresh()->name)->toBe(Role::ROOT_ADMIN);
});

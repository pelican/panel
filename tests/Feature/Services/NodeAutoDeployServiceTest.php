<?php

use App\Enums\RolePermissionModels;
use App\Models\ApiKey;
use App\Models\Node;
use App\Models\Role;
use App\Models\User;
use App\Services\Acl\Api\AdminAcl;
use App\Services\Nodes\NodeAutoDeployService;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;

function autoDeployFor(User $user, Node $node): ?string
{
    $request = Request::create('/');
    $request->setUserResolver(fn () => $user);

    return app(NodeAutoDeployService::class)->handle($request, $node);
}

function nodeAdmin(bool $canUpdate = true, ?Node $restrictTo = null, bool $canCreateKeys = true): User
{
    $permissions = [RolePermissionModels::Node->viewAny(), RolePermissionModels::Node->view()];
    if ($canUpdate) {
        $permissions[] = RolePermissionModels::Node->update();
    }
    if ($canCreateKeys) {
        $permissions[] = RolePermissionModels::ApiKey->create();
    }

    $role = Role::factory()->create(['name' => 'Node Admin ' . uniqid(), 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), $permissions));
    if ($restrictTo) {
        $role->nodes()->sync([$restrictTo->id]);
    }

    [$user] = generateTestAccount();
    $user->syncRoles($role);

    return $user;
}

function nodeReadKey(User $user, array $permissions = [Node::RESOURCE_NAME => AdminAcl::READ]): ApiKey
{
    return ApiKey::factory()->create([
        'user_id' => $user->id,
        'key_type' => ApiKey::TYPE_APPLICATION,
        'permissions' => $permissions,
    ]);
}

beforeEach(function (): void {
    $this->node = Node::factory()->create();
});

it('never hands out a node read key owned by another user', function (): void {
    [$root] = generateTestAccount();
    $root->syncRoles(Role::getRootAdmin());
    $rootKey = nodeReadKey($root);

    $admin = nodeAdmin();
    $command = autoDeployFor($admin, $this->node);

    expect($command)->not->toBeNull()
        ->not->toContain($rootKey->identifier . $rootKey->token);

    $created = ApiKey::query()->where('user_id', $admin->id)->sole();
    expect($created->permissions)->toBe([Node::RESOURCE_NAME => AdminAcl::READ])
        ->and($command)->toContain($created->identifier . $created->token);
});

it('reuses the callers own node read only key', function (): void {
    $admin = nodeAdmin();
    $key = nodeReadKey($admin);

    expect(autoDeployFor($admin, $this->node))->toContain($key->identifier . $key->token)
        ->and(ApiKey::query()->where('user_id', $admin->id)->count())->toBe(1);
});

it('does not reuse a key of the caller that can do more than read nodes', function (): void {
    [$root] = generateTestAccount();
    $root->syncRoles(Role::getRootAdmin());
    $broadKey = nodeReadKey($root, [Node::RESOURCE_NAME => AdminAcl::READ | AdminAcl::WRITE, 'server' => AdminAcl::READ]);

    $command = autoDeployFor($root, $this->node);

    expect($command)->not->toContain($broadKey->identifier . $broadKey->token)
        ->and(ApiKey::query()->where('user_id', $root->id)->count())->toBe(2);
});

it('does not reuse an expired key', function (): void {
    $admin = nodeAdmin();
    $expired = nodeReadKey($admin);
    $expired->forceFill(['expires_at' => now()->subDay()])->save();

    expect(autoDeployFor($admin, $this->node))->not->toContain($expired->identifier . $expired->token);
});

it('does not reuse a key restricted to certain IPs', function (): void {
    $admin = nodeAdmin();
    $restricted = nodeReadKey($admin);
    $restricted->forceFill(['allowed_ips' => ['10.0.0.1']])->save();

    expect(autoDeployFor($admin, $this->node))->not->toContain($restricted->identifier . $restricted->token)
        ->and(ApiKey::query()->where('user_id', $admin->id)->count())->toBe(2);
});

it('gives no key to an admin limited to certain nodes', function (): void {
    [$root] = generateTestAccount();
    $root->syncRoles(Role::getRootAdmin());
    nodeReadKey($root);

    $admin = nodeAdmin(restrictTo: $this->node);

    expect(autoDeployFor($admin, $this->node))->toBeNull()
        ->and(ApiKey::query()->where('user_id', $admin->id)->exists())->toBeFalse();
});

it('gives no key to an admin who may not update nodes', function (): void {
    $admin = nodeAdmin(canUpdate: false);

    expect(autoDeployFor($admin, $this->node))->toBeNull()
        ->and(ApiKey::query()->where('user_id', $admin->id)->exists())->toBeFalse();
});

it('creates no key for an admin who may not create API keys', function (): void {
    $admin = nodeAdmin(canCreateKeys: false);

    expect(autoDeployFor($admin, $this->node))->toBeNull()
        ->and(ApiKey::query()->where('user_id', $admin->id)->exists())->toBeFalse();
});

it('reuses the own key of an admin who may not create API keys', function (): void {
    $admin = nodeAdmin(canCreateKeys: false);
    $key = nodeReadKey($admin);

    expect(autoDeployFor($admin, $this->node))->toContain($key->identifier . $key->token)
        ->and(ApiKey::query()->where('user_id', $admin->id)->count())->toBe(1);
});

it('still gives a root admin a deployment command', function (): void {
    [$root] = generateTestAccount();
    $root->syncRoles(Role::getRootAdmin());

    expect(autoDeployFor($root, $this->node))
        ->toContain('wings configure')
        ->toContain('--node ' . $this->node->id);
});

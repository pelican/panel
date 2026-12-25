<?php

use App\Enums\RolePermissionModels;
use App\Filament\Admin\Resources\ApiKeys\ApiKeyResource;
use App\Filament\Admin\Resources\ApiKeys\Pages\CreateApiKey;
use App\Filament\Admin\Resources\ApiKeys\Pages\EditApiKey;
use App\Filament\Admin\Resources\ApiKeys\Pages\ListApiKeys;
use App\Models\ApiKey;
use App\Models\Node;
use App\Models\Role;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);
});
afterEach(fn () => Filament::setCurrentPanel(null));

it('can create an application api key', function () {
    livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'test key'])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('api_keys', [
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
        'memo' => 'test key',
    ]);
});

it('stores the selected resource permissions on the key', function () {
    livewire(CreateApiKey::class)
        ->fillForm([
            'memo' => 'permissioned key',
            'permissions_server' => 3,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $apiKey = ApiKey::query()->where('memo', 'permissioned key')->firstOrFail();
    expect($apiKey->permissions['server'])->toBe(3);
});

it('can delete an api key', function () {
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
    ]);

    livewire(ListApiKeys::class)
        ->callAction(TestAction::make('delete')->table($apiKey));

    $this->assertDatabaseMissing('api_keys', ['id' => $apiKey->id]);
});

it('non root admin without permission cannot create api keys', function () {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    // Egg permission is on purpose, we check the wrong permissions.
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Egg->viewAny(), 'web'));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(CreateApiKey::class)->assertForbidden();
});

it('limits a non root admin to the key permissions their role holds', function () {
    $role = Role::factory()->create(['name' => 'Key Manager', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->create(),
        RolePermissionModels::Egg->viewAny(),
        RolePermissionModels::Egg->view(),
        RolePermissionModels::Mount->viewAny(),
        RolePermissionModels::Mount->view(),
        RolePermissionModels::Mount->create(),
        RolePermissionModels::Mount->update(),
        RolePermissionModels::Mount->delete(),
    ]));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'capped key', 'permissions_egg' => 1, 'permissions_mount' => 3])
        ->call('create')
        ->assertHasNoFormErrors();

    $apiKey = ApiKey::query()->where('memo', 'capped key')->firstOrFail();
    expect($apiKey->permissions['egg'])->toBe(1)
        ->and($apiKey->permissions['mount'])->toBe(3)
        ->and($apiKey->permissions['plugin'])->toBe(0);

    // Every resource is set to what the role allows at most, the others are left alone.
    livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'capped key', 'permissions_all' => 3])
        ->assertSchemaStateSet(['permissions_mount' => 3, 'permissions_egg' => 0, 'permissions_plugin' => 0]);
});

it('does not let a non root admin create a key with permissions their role does not hold', function (string $resource, int $level) {
    $role = Role::factory()->create(['name' => 'Key Manager', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->create(),
        RolePermissionModels::Egg->viewAny(),
        RolePermissionModels::Egg->view(),
        RolePermissionModels::Node->viewAny(),
        RolePermissionModels::Node->view(),
        RolePermissionModels::Node->update(),
    ]));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'escalated key', 'permissions_' . $resource => $level])
        ->call('create')
        ->assertHasFormErrors(['permissions_' . $resource]);

    expect(ApiKey::query()->where('memo', 'escalated key')->exists())->toBeFalse();
})->with([
    'read without any role permission' => ['server', 1],
    'write without any role permission' => ['plugin', 3],
    'write with only read role permissions' => ['egg', 3],
    // A key with write can also create and delete, update alone is not enough to grant it.
    'write with only update role permission' => ['node', 3],
]);

it('does not let a node restricted admin create a key with any permissions', function () {
    $node = Node::factory()->create();
    $role = Role::factory()->create(['name' => 'Node Key Manager', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->create(),
        RolePermissionModels::Egg->viewAny(),
        RolePermissionModels::Egg->view(),
    ]));
    $role->nodes()->sync([$node->id]);
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    // An application key cannot be limited to its owner's nodes.
    $this->actingAs($user);
    livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'node key', 'permissions_egg' => 1])
        ->call('create')
        ->assertHasFormErrors(['permissions_egg']);

    expect(ApiKey::query()->where('memo', 'node key')->exists())->toBeFalse();
});

it('prefills the create form from the query string', function () {
    Livewire::withQueryParams([
        'memo' => 'Pelican Hub',
        'permissions' => ['plugin' => '3', 'server' => '1', 'node' => '7', 'unknown' => '3'],
    ])->test(CreateApiKey::class)
        ->assertSchemaStateSet([
            'memo' => 'Pelican Hub',
            'permissions_plugin' => 3,
            'permissions_server' => 1,
            'permissions_node' => 0,
            'permissions_user' => 0,
        ]);
});

it('posts the new key back to the hub and still redirects to the key list', function () {
    config()->set('panel.plugin.hub_url', 'https://hub.example.com');
    Http::fake(['hub.example.com/*' => Http::response(status: 204)]);

    Livewire::withQueryParams([
        'memo' => 'Pelican Hub',
        'return_url' => 'https://hub.example.com/panels/connect/callback',
        'state' => 'abc123',
    ])->test(CreateApiKey::class)
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(ListApiKeys::getUrl());

    $apiKey = ApiKey::query()->where('memo', 'Pelican Hub')->firstOrFail();

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://hub.example.com/panels/connect/callback'
        && $request['key'] === $apiKey->identifier . $apiKey->token
        && $request['state'] === 'abc123');
});

it('posts the key to the hub only once when create is pressed twice', function () {
    config()->set('panel.plugin.hub_url', 'https://hub.example.com');
    Http::fake(['hub.example.com/*' => Http::response(status: 204)]);

    Livewire::withQueryParams(['memo' => 'Pelican Hub', 'return_url' => 'https://hub.example.com/callback'])
        ->test(CreateApiKey::class)
        ->call('create')
        ->call('create');

    expect(ApiKey::query()->where('memo', 'Pelican Hub')->count())->toBe(1);
    Http::assertSentCount(1);
});

it('never posts the key to a url that is not the hub', function (string $returnUrl) {
    config()->set('panel.plugin.hub_url', 'https://hub.example.com');
    Http::fake();

    Livewire::withQueryParams(['memo' => 'key', 'return_url' => $returnUrl])
        ->test(CreateApiKey::class)
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(ListApiKeys::getUrl());

    Http::assertNothingSent();
})->with([
    'other host' => 'https://evil.example.com/steal',
    'lookalike host' => 'https://hub.example.com.evil.com/steal',
    'plain http' => 'http://hub.example.com/callback',
    'other port' => 'https://hub.example.com:8443/callback',
]);

it('warns when the hub does not accept the key', function () {
    config()->set('panel.plugin.hub_url', 'https://hub.example.com');
    Http::fake(['hub.example.com/*' => Http::response(status: 500)]);

    Livewire::withQueryParams(['memo' => 'key', 'return_url' => 'https://hub.example.com/callback'])
        ->test(CreateApiKey::class)
        ->call('create')
        ->assertNotified(trans('admin/apikey.return_failed', ['host' => 'hub.example.com']));

    expect(ApiKey::query()->where('memo', 'key')->exists())->toBeTrue();
});

it('only lets an admin who can import eggs give a key write access to eggs', function (bool $canImport) {
    $permissions = [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->create(),
        RolePermissionModels::Egg->viewAny(),
        RolePermissionModels::Egg->view(),
        RolePermissionModels::Egg->create(),
        RolePermissionModels::Egg->update(),
        RolePermissionModels::Egg->delete(),
    ];
    if ($canImport) {
        $permissions[] = 'import egg';
    }

    $role = Role::factory()->create(['name' => 'Egg Manager', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), $permissions));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    // A key with write on eggs can also import them.
    $this->actingAs($user);
    $page = livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'egg key', 'permissions_egg' => 3])
        ->call('create');

    $canImport ? $page->assertHasNoFormErrors() : $page->assertHasFormErrors(['permissions_egg']);
    expect(ApiKey::query()->where('memo', 'egg key')->exists())->toBe($canImport);
})->with(['with import' => [true], 'without import' => [false]]);

it('rejects an application api key with an invalid allowed ip', function () {
    livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'bad ip key', 'allowed_ips' => ['127.0.0.1', 'not-an-ip']])
        ->call('create')
        ->assertHasFormErrors(['allowed_ips.1']);

    $this->assertDatabaseMissing('api_keys', ['memo' => 'bad ip key']);
});

it('only lets an admin who can update nodes give a key read access to nodes', function (bool $canUpdate) {
    $permissions = [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->create(),
        RolePermissionModels::Node->viewAny(),
        RolePermissionModels::Node->view(),
    ];
    if ($canUpdate) {
        $permissions[] = RolePermissionModels::Node->update();
    }

    $role = Role::factory()->create(['name' => 'Node Viewer', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), $permissions));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    // A key with read on nodes can download a node's configuration with its daemon token,
    // which panel sessions only see when they can update the node.
    $this->actingAs($user);
    $page = livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'node key', 'permissions_node' => 1])
        ->call('create');

    $canUpdate ? $page->assertHasNoFormErrors() : $page->assertHasFormErrors(['permissions_node']);
    expect(ApiKey::query()->where('memo', 'node key')->exists())->toBe($canUpdate);
})->with(['with update' => [true], 'without update' => [false]]);

it('only shows the start of a key to admins who are not root admins', function () {
    [$owner] = generateTestAccount();
    $otherKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $owner->id,
        'permissions' => ['user' => 3, 'node' => 3],
    ]);

    $role = Role::factory()->create(['name' => 'Key Viewer', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::ApiKey->viewAny(), 'web'));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(ListApiKeys::class)
        ->assertCanSeeTableRecords([$otherKey])
        ->assertTableColumnStateSet('key', substr($otherKey->identifier, 0, ApiKeyResource::VISIBLE_KEY_LENGTH) . '…', $otherKey)
        ->assertDontSee($otherKey->token)
        ->assertDontSee($otherKey->identifier);
});

it('does not list root admins\' keys to admins who are not root admins', function () {
    $rootKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
    ]);
    [$owner] = generateTestAccount();
    $otherKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $owner->id,
    ]);

    $role = Role::factory()->create(['name' => 'Key Viewer', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::ApiKey->viewAny(), 'web'));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(ListApiKeys::class)
        ->assertCanSeeTableRecords([$otherKey])
        ->assertCanNotSeeTableRecords([$rootKey]);

    expect(ApiKeyResource::getEloquentQuery()->pluck('id')->all())->toBe([$otherKey->id]);
});

it('only lets admins who are not root admins delete keys of users they can target', function () {
    $rootKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
    ]);
    [$owner] = generateTestAccount();
    $otherKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $owner->id,
    ]);

    $role = Role::factory()->create(['name' => 'Key Deleter', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->delete(),
    ]));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    expect($user->can('delete', $rootKey))->toBeFalse()
        ->and($user->can('view', $rootKey))->toBeFalse()
        ->and($user->can('delete', $otherKey))->toBeTrue()
        ->and($this->admin->can('delete', $rootKey))->toBeTrue();

    $this->actingAs($user);
    livewire(ListApiKeys::class)
        ->callAction(TestAction::make('delete')->table($otherKey));

    $this->assertDatabaseMissing('api_keys', ['id' => $otherKey->id]);
    $this->assertDatabaseHas('api_keys', ['id' => $rootKey->id]);
});

it('shows the whole key to root admins', function () {
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
    ]);

    livewire(ListApiKeys::class)
        ->assertTableColumnStateSet('key', $apiKey->identifier . $apiKey->token, $apiKey);
});

it('shows a new key once after it is created', function () {
    $role = Role::factory()->create(['name' => 'Key Creator', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->create(),
    ]));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    $page = livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'my key'])
        ->call('create')
        ->assertHasNoFormErrors();

    $apiKey = ApiKey::query()->where('memo', 'my key')->firstOrFail();

    $page->assertNotified(Notification::make()
        ->title(trans('admin/apikey.created'))
        ->body($apiKey->identifier . $apiKey->token)
        ->persistent()
        ->status('success'));
});

it('can edit the permissions, allowed ips and description of an application api key', function () {
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
        'memo' => 'sync key',
        'permissions' => ['user' => 3, 'server' => 0],
    ]);
    $identifier = $apiKey->identifier;
    $token = $apiKey->token;

    livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])
        ->assertSchemaStateSet(['memo' => 'sync key', 'permissions_user' => 3, 'permissions_server' => 0])
        ->fillForm([
            'memo' => 'sync key (servers too)',
            'permissions_server' => 1,
            'allowed_ips' => ['10.0.0.0/8'],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $apiKey->refresh();
    expect($apiKey->permissions['server'])->toBe(1)
        ->and($apiKey->permissions['user'])->toBe(3)
        ->and($apiKey->memo)->toBe('sync key (servers too)')
        ->and($apiKey->allowed_ips)->toBe(['10.0.0.0/8'])
        // The key itself and its owner never change, so integrations keep working.
        ->and($apiKey->identifier)->toBe($identifier)
        ->and($apiKey->token)->toBe($token)
        ->and($apiKey->user_id)->toBe($this->admin->id);
});

it('does not let an admin without the update permission edit api keys', function () {
    // Root admins' keys are hidden from other admins, so use another user's key.
    [$owner] = generateTestAccount();
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $owner->id,
    ]);

    $role = Role::factory()->create(['name' => 'Key Creator', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->view(),
        RolePermissionModels::ApiKey->create(),
    ]));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])->assertForbidden();
});

it('lets a non root admin keep a level they cannot grant, but not raise one', function () {
    $role = Role::factory()->create(['name' => 'Key Editor', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->view(),
        RolePermissionModels::ApiKey->update(),
        RolePermissionModels::Egg->viewAny(),
        RolePermissionModels::Egg->view(),
    ]));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $user->id,
        'memo' => 'old key',
        'permissions' => ['plugin' => 3, 'egg' => 0],
    ]);

    $this->actingAs($user);

    // Plugin write was given before the role changed: it may stay while something else changes.
    livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])
        ->fillForm(['memo' => 'renamed key', 'permissions_egg' => 1])
        ->call('save')
        ->assertHasNoFormErrors();

    $apiKey->refresh();
    expect($apiKey->memo)->toBe('renamed key')
        ->and($apiKey->permissions['plugin'])->toBe(3)
        ->and($apiKey->permissions['egg'])->toBe(1);

    // But no level beyond the role can be newly given.
    livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])
        ->fillForm(['permissions_server' => 1])
        ->call('save')
        ->assertHasFormErrors(['permissions_server']);

    livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])
        ->fillForm(['permissions_egg' => 3])
        ->call('save')
        ->assertHasFormErrors(['permissions_egg']);

    expect($apiKey->refresh()->permissions['egg'])->toBe(1)
        ->and($apiKey->permissions['server'] ?? 0)->toBe(0);
});

it('does not let a root admin raise a key beyond its owner\'s access', function () {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->create(),
        RolePermissionModels::Egg->viewAny(),
        RolePermissionModels::Egg->view(),
    ]));
    [$owner] = generateTestAccount();
    $owner->syncRoles($role);

    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $owner->id,
        'permissions' => ['egg' => 0],
    ]);

    // The owner can still use the key, so it must stay within what they could have created.
    livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])
        ->fillForm(['permissions_server' => 3])
        ->call('save')
        ->assertHasFormErrors(['permissions_server']);

    livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])
        ->fillForm(['permissions_egg' => 1])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($apiKey->refresh()->permissions['egg'])->toBe(1)
        ->and($apiKey->permissions['server'] ?? 0)->toBe(0);
});

it('only saves the fields that were changed, so a stale form does not restore a revoked permission', function () {
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
        'memo' => 'sync key',
        'permissions' => ['plugin' => 3, 'user' => 1],
    ]);

    $page = livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()]);

    // Another admin revokes plugin write while the form is open.
    $apiKey->update(['permissions' => ['plugin' => 0, 'user' => 1]]);

    $page->fillForm(['memo' => 'renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    $apiKey->refresh();
    expect($apiKey->memo)->toBe('renamed')
        ->and($apiKey->permissions['plugin'])->toBe(0)
        ->and($apiKey->permissions['user'])->toBe(1);
});

it('leaves the permissions alone when the set all selection is cleared', function () {
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
        'permissions' => ['user' => 3, 'server' => 1],
    ]);

    livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])
        ->fillForm(['permissions_all' => null])
        ->assertSchemaStateSet(['permissions_user' => 3, 'permissions_server' => 1])
        ->call('save')
        ->assertHasNoFormErrors();
});

it('does not let a non root admin change the allowed ips of a key with more access than theirs', function () {
    $role = Role::factory()->create(['name' => 'Key Editor', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->view(),
        RolePermissionModels::ApiKey->update(),
        RolePermissionModels::Egg->viewAny(),
        RolePermissionModels::Egg->view(),
    ]));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $user->id,
        'permissions' => ['plugin' => 3],
        'allowed_ips' => ['10.0.0.1'],
    ]);

    // Changing where the key can be used from changes the reach of its plugin write too.
    $this->actingAs($user);
    livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])
        ->assertFormFieldDisabled('allowed_ips')
        ->fillForm(['allowed_ips' => []])
        ->call('save');

    expect($apiKey->refresh()->allowed_ips)->toBe(['10.0.0.1']);
});

it('compares against what was last saved when the same form is saved again', function () {
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
        'memo' => '123',
        'permissions' => ['server' => 0],
    ]);

    $page = livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])
        ->fillForm(['permissions_server' => 1])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($apiKey->refresh()->permissions['server'])->toBe(1);

    $page->fillForm(['permissions_server' => 0])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($apiKey->refresh()->permissions['server'])->toBe(0);

    // Another admin revokes it again between two saves of the same form.
    $page->fillForm(['permissions_server' => 1])->call('save');
    expect($apiKey->refresh()->permissions['server'])->toBe(1);
    $apiKey->update(['permissions' => ['server' => 0]]);
    $page->fillForm(['memo' => '0123'])
        ->call('save')
        ->assertHasNoFormErrors();

    $apiKey->refresh();
    expect($apiKey->permissions['server'])->toBe(0)
        // Descriptions are compared as strings, so "0123" is not the same as "123".
        ->and($apiKey->memo)->toBe('0123');
});

it('asks for a reload instead of saving allowed ips someone else changed meanwhile', function () {
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
        'allowed_ips' => ['10.0.0.1', '10.0.0.2'],
    ]);

    $first = livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()]);
    $second = livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()]);

    $first->fillForm(['allowed_ips' => ['10.0.0.2']])
        ->call('save')
        ->assertHasNoFormErrors();

    // The second form still shows both addresses: saving it would restore 10.0.0.1, and merging
    // both removals would leave an empty list, which allows every IP.
    $second->fillForm(['allowed_ips' => ['10.0.0.1']])
        ->call('save')
        ->assertNotified(trans('admin/apikey.whitelist_changed'));

    expect($apiKey->refresh()->allowed_ips)->toBe(['10.0.0.2']);
});

it('does not treat reordered allowed ips as a change by someone else', function () {
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
        'allowed_ips' => ['10.0.0.1', '10.0.0.2'],
    ]);

    $page = livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()]);
    $apiKey->update(['allowed_ips' => ['10.0.0.2', '10.0.0.1']]);

    $page->fillForm(['allowed_ips' => ['10.0.0.1', '10.0.0.2', '10.0.0.3']])
        ->call('save')
        ->assertNotNotified(trans('admin/apikey.whitelist_changed'));

    expect($apiKey->refresh()->allowed_ips)->toBe(['10.0.0.1', '10.0.0.2', '10.0.0.3']);
});

it('still saves a form whose unchanged level was revoked since it was opened', function () {
    $role = Role::factory()->create(['name' => 'Key Editor', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->view(),
        RolePermissionModels::ApiKey->update(),
    ]));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $user->id,
        'memo' => 'sync key',
        'permissions' => ['plugin' => 3],
    ]);

    $this->actingAs($user);
    $page = livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()]);

    // Another admin revokes plugin write while the form is open.
    $apiKey->update(['permissions' => ['plugin' => 0]]);

    $page->fillForm(['memo' => 'renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    $apiKey->refresh();
    expect($apiKey->memo)->toBe('renamed')
        ->and($apiKey->permissions['plugin'])->toBe(0);
});

it('refuses on save a change the editor or owner may not make', function (string $case) {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::ApiKey->viewAny(),
        RolePermissionModels::ApiKey->view(),
        RolePermissionModels::ApiKey->update(),
        RolePermissionModels::Egg->viewAny(),
        RolePermissionModels::Egg->view(),
    ]));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $user->id,
        'permissions' => ['plugin' => $case === 'ips' ? 3 : 0],
        'allowed_ips' => ['10.0.0.1'],
    ]);

    // The root admin edits for the owner case, the limited owner for the other two.
    if ($case !== 'owner') {
        $this->actingAs($user);
    }

    $data = match ($case) {
        'editor', 'owner' => ['permissions_server' => 1],
        'ips' => ['allowed_ips' => []],
    };

    // Call the save step directly, as the form's own checks would already refuse these values.
    $page = livewire(EditApiKey::class, ['record' => $apiKey->getRouteKey()])->instance();
    expect(fn () => (fn () => $this->handleRecordUpdate($this->getRecord(), $data))->call($page))
        ->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(403));

    $apiKey->refresh();
    expect($apiKey->permissions['server'] ?? 0)->toBe(0)
        ->and($apiKey->allowed_ips)->toBe(['10.0.0.1']);
})->with(['editor', 'owner', 'ips']);

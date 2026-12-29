<?php

use App\Enums\RolePermissionModels;
use App\Filament\Admin\Resources\ApiKeys\ApiKeyResource;
use App\Filament\Admin\Resources\ApiKeys\Pages\CreateApiKey;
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

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);
});
afterEach(fn () => Filament::setCurrentPanel(null));

it('can create an application api key', function (): void {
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

it('stores the selected resource permissions on the key', function (): void {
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

it('can delete an api key', function (): void {
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
    ]);

    livewire(ListApiKeys::class)
        ->callAction(TestAction::make('delete')->table($apiKey));

    $this->assertDatabaseMissing('api_keys', ['id' => $apiKey->id]);
});

it('non root admin without permission cannot create api keys', function (): void {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    // Egg permission is on purpose, we check the wrong permissions.
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Egg->viewAny(), 'web'));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(CreateApiKey::class)->assertForbidden();
});

it('limits a non root admin to the key permissions their role holds', function (): void {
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

it('does not let a non root admin create a key with permissions their role does not hold', function (string $resource, int $level): void {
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

it('does not let a node restricted admin create a key with any permissions', function (): void {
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

it('prefills the create form from the query string', function (): void {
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

it('posts the new key back to the hub and still redirects to the key list', function (): void {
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

it('posts the key to the hub only once when create is pressed twice', function (): void {
    config()->set('panel.plugin.hub_url', 'https://hub.example.com');
    Http::fake(['hub.example.com/*' => Http::response(status: 204)]);

    Livewire::withQueryParams(['memo' => 'Pelican Hub', 'return_url' => 'https://hub.example.com/callback'])
        ->test(CreateApiKey::class)
        ->call('create')
        ->call('create');

    expect(ApiKey::query()->where('memo', 'Pelican Hub')->count())->toBe(1);
    Http::assertSentCount(1);
});

it('never posts the key to a url that is not the hub', function (string $returnUrl): void {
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

it('warns when the hub does not accept the key', function (): void {
    config()->set('panel.plugin.hub_url', 'https://hub.example.com');
    Http::fake(['hub.example.com/*' => Http::response(status: 500)]);

    Livewire::withQueryParams(['memo' => 'key', 'return_url' => 'https://hub.example.com/callback'])
        ->test(CreateApiKey::class)
        ->call('create')
        ->assertNotified(trans('admin/apikey.return_failed', ['host' => 'hub.example.com']));

    expect(ApiKey::query()->where('memo', 'key')->exists())->toBeTrue();
});

it('only lets an admin who can import eggs give a key write access to eggs', function (bool $canImport): void {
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

it('rejects an application api key with an invalid allowed ip', function (): void {
    livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'bad ip key', 'allowed_ips' => ['127.0.0.1', 'not-an-ip']])
        ->call('create')
        ->assertHasFormErrors(['allowed_ips.1']);

    $this->assertDatabaseMissing('api_keys', ['memo' => 'bad ip key']);
});

it('only lets an admin who can update nodes give a key read access to nodes', function (bool $canUpdate): void {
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

it('only shows the start of a key to admins who are not root admins', function (): void {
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

it('does not list root admins\' keys to admins who are not root admins', function (): void {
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

it('only lets admins who are not root admins delete keys of users they can target', function (): void {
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

it('shows the whole key to root admins', function (): void {
    $apiKey = ApiKey::factory()->create([
        'key_type' => ApiKey::TYPE_APPLICATION,
        'user_id' => $this->admin->id,
    ]);

    livewire(ListApiKeys::class)
        ->assertTableColumnStateSet('key', $apiKey->identifier . $apiKey->token, $apiKey);
});

it('shows a new key once after it is created', function (): void {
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

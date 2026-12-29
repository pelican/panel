<?php

use App\Enums\RolePermissionModels;
use App\Filament\Admin\Resources\Roles\Pages\CreateRole;
use App\Filament\Admin\Resources\Roles\Pages\EditRole;
use App\Models\Node;
use App\Models\Role;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);
});
afterEach(fn () => Filament::setCurrentPanel(null));

it('can create a role with permissions', function (): void {
    livewire(CreateRole::class)
        ->fillForm([
            'name' => 'Support',
            'user_list' => [RolePermissionModels::User->viewAny()],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $role = Role::findByName('Support');
    expect($role->hasPermissionTo(RolePermissionModels::User->viewAny()))->toBeTrue();
});

it('validates required fields when creating a role', function (): void {
    livewire(CreateRole::class)
        ->fillForm(['name' => null])
        ->call('create')
        ->assertHasFormErrors(['name' => 'required']);
});

it('can edit a role', function (): void {
    $role = Role::factory()->create(['name' => 'Old Name', 'guard_name' => 'web']);

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['name' => 'New Name'])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('roles', ['id' => $role->id, 'name' => 'New Name']);
});

it('limits a role to the selected nodes until it is saved without any', function (): void {
    $node = Node::factory()->create();
    $role = Role::factory()->create(['name' => 'Node Operator', 'guard_name' => 'web']);

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['nodes' => [$node->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->refresh()->restricted_to_nodes)->toBeTrue();

    // The node takes its node_role rows with it, the role stays limited.
    $node->delete();

    expect($role->refresh()->restricted_to_nodes)->toBeTrue()
        ->and($role->nodes()->exists())->toBeFalse();

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->assertSee(trans('admin/role.nodes_deleted_hint'))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->refresh()->restricted_to_nodes)->toBeFalse();
});

it('can save the root admin role', function (): void {
    $role = Role::getRootAdmin();

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('roles', ['id' => $role->id, 'name' => Role::ROOT_ADMIN]);
});

it('cannot rename the root admin role by changing the submitted name', function (): void {
    $role = Role::getRootAdmin();

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->set('data.name', 'Retired')
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('roles', ['id' => $role->id, 'name' => Role::ROOT_ADMIN]);
    expect($this->admin->fresh()->isRootAdmin())->toBeTrue();
});

it('cannot give another role the root admin name', function (): void {
    $role = Role::factory()->create(['name' => 'Old Name', 'guard_name' => 'web']);

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['name' => Role::ROOT_ADMIN])
        ->call('save')
        ->assertHasFormErrors(['name' => 'not_in']);

    $this->assertDatabaseHas('roles', ['id' => $role->id, 'name' => 'Old Name']);
});

it('can delete a role with no users', function (): void {
    $role = Role::factory()->create(['name' => 'Doomed Role', 'guard_name' => 'web']);

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->callAction(DeleteAction::class);

    $this->assertDatabaseMissing('roles', ['id' => $role->id]);
});

it('non root admin without permission cannot create roles', function (): void {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    // Egg permission is on purpose, we check the wrong permissions.
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Egg->viewAny(), 'web'));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(CreateRole::class)->assertForbidden();
});

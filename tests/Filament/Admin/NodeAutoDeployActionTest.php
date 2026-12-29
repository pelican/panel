<?php

use App\Enums\RolePermissionModels;
use App\Filament\Admin\Resources\Nodes\Pages\EditNode;
use App\Models\ApiKey;
use App\Models\Node;
use App\Models\Role;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Http::fake();
    $this->node = Node::factory()->create();
});
afterEach(fn () => Filament::setCurrentPanel(null));

it('lets a root admin open the auto deploy command', function (): void {
    [$admin] = generateTestAccount();
    $admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($admin);

    livewire(EditNode::class, ['record' => $this->node->getKey()])
        ->assertActionEnabled(TestAction::make('exclude_autoDeploy')->schemaComponent(true))
        ->mountAction(TestAction::make('exclude_autoDeploy')->schemaComponent(true))
        ->assertActionMounted(TestAction::make('exclude_autoDeploy')->schemaComponent(true));

    expect(ApiKey::query()->where('user_id', $admin->id)->exists())->toBeTrue();
});

it('disables the auto deploy command for an admin limited to certain nodes', function (): void {
    $role = Role::factory()->create(['name' => 'Node Admin', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::Node->viewAny(),
        RolePermissionModels::Node->view(),
        RolePermissionModels::Node->update(),
        RolePermissionModels::ApiKey->create(),
    ]));
    $role->nodes()->sync([$this->node->id]);
    [$admin] = generateTestAccount();
    $admin->syncRoles($role);
    $this->actingAs($admin);

    livewire(EditNode::class, ['record' => $this->node->getKey()])
        ->assertActionDisabled(TestAction::make('exclude_autoDeploy')->schemaComponent(true))
        ->mountAction(TestAction::make('exclude_autoDeploy')->schemaComponent(true))
        ->assertActionNotMounted(TestAction::make('exclude_autoDeploy')->schemaComponent(true));

    expect(ApiKey::query()->where('user_id', $admin->id)->exists())->toBeFalse();
});

it('disables the auto deploy command for an admin who may not create API keys', function (): void {
    $role = Role::factory()->create(['name' => 'Node Admin', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::Node->viewAny(),
        RolePermissionModels::Node->view(),
        RolePermissionModels::Node->update(),
    ]));
    [$admin] = generateTestAccount();
    $admin->syncRoles($role);
    $this->actingAs($admin);

    livewire(EditNode::class, ['record' => $this->node->getKey()])
        ->assertActionDisabled(TestAction::make('exclude_autoDeploy')->schemaComponent(true))
        ->mountAction(TestAction::make('exclude_autoDeploy')->schemaComponent(true))
        ->assertActionNotMounted(TestAction::make('exclude_autoDeploy')->schemaComponent(true));

    expect(ApiKey::query()->where('user_id', $admin->id)->exists())->toBeFalse();
});

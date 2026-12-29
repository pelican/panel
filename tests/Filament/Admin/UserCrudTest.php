<?php

use App\Enums\RolePermissionModels;
use App\Enums\ServerState;
use App\Facades\Activity;
use App\Filament\Admin\Resources\Users\Pages\CreateUser;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Admin\Resources\Users\Pages\ViewUser;
use App\Filament\Admin\Resources\Users\RelationManagers\ServersRelationManager;
use App\Livewire\UserActivityTable;
use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\Subuser;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);
});
afterEach(fn () => Filament::setCurrentPanel(null));

it('can create a user', function (): void {
    livewire(CreateUser::class)
        ->fillForm([
            'username' => 'newuser',
            'email' => 'new@example.com',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('users', [
        'username' => 'newuser',
        'email' => 'new@example.com',
    ]);
});

it('can create a user with a role', function (): void {
    $role = Role::factory()->create(['name' => 'Support Staff', 'guard_name' => 'web']);

    livewire(CreateUser::class)
        ->fillForm([
            'username' => 'staffuser',
            'email' => 'staff@example.com',
            'roles' => [$role->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::query()->where('username', 'staffuser')->firstOrFail();
    expect($user->hasRole('Support Staff'))->toBeTrue();
});

it('validates required fields when creating a user', function (): void {
    livewire(CreateUser::class)
        ->fillForm(['username' => 'nomail'])
        ->call('create')
        ->assertHasFormErrors(['email' => 'required']);

    $this->assertDatabaseMissing('users', ['username' => 'nomail']);
});

it('can edit a user', function (): void {
    $user = User::factory()->create();

    livewire(EditUser::class, ['record' => $user->getKey()])
        ->fillForm(['username' => 'renameduser'])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('users', ['id' => $user->id, 'username' => 'renameduser']);
});

it('can delete a user', function (): void {
    $user = User::factory()->create();

    livewire(EditUser::class, ['record' => $user->getKey()])
        ->callAction(DeleteAction::class);

    $this->assertDatabaseMissing('users', ['id' => $user->id]);
});

it('non root admin without permission cannot create users', function (): void {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    // Egg permission is on purpose, we check the wrong permissions.
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Egg->viewAny(), 'web'));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(CreateUser::class)->assertForbidden();
});

it('only offers suspend all when the user has unsuspended servers', function (): void {
    [$user, $server] = generateTestAccount();
    $server->forceFill(['status' => ServerState::Suspended])->saveQuietly();
    createServerModel(); // Another user's unsuspended server.

    livewire(ServersRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
        ->assertActionHidden(TestAction::make('exclude_toggle_suspend')->table())
        ->assertActionVisible(TestAction::make('exclude_toggle_unsuspend')->table());
});

it('lists the servers a user owns or is a subuser of', function (): void {
    $user = User::factory()->create();
    $owned = createServerModel(['owner_id' => $user->id]);
    $shared = createServerModel();
    $notShared = createServerModel();

    Subuser::query()->create(['user_id' => $user->id, 'server_id' => $shared->id, 'permissions' => ['control.console', 'file.read']]);
    // Another user's access must not show up.
    Subuser::query()->create(['user_id' => User::factory()->create()->id, 'server_id' => $notShared->id, 'permissions' => ['control.console']]);

    livewire(ServersRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
        ->assertCanSeeTableRecords([$owned, $shared])
        ->assertCanNotSeeTableRecords([$notShared])
        ->assertTableColumnStateSet('access', trans('admin/server.owner'), $owned)
        ->assertTableColumnStateSet('access', trans('admin/user.subuser'), $shared);
});

it('hides servers on nodes a restricted admin cannot access', function (): void {
    $user = User::factory()->create();
    $visible = createServerModel(['owner_id' => $user->id]);
    $hiddenOwned = createServerModel(['owner_id' => $user->id]);
    $hiddenShared = createServerModel();
    Subuser::query()->create(['user_id' => $user->id, 'server_id' => $hiddenShared->id, 'permissions' => ['control.console']]);

    $role = Role::factory()->create(['name' => 'Node Admin', 'guard_name' => 'web']);
    $role->givePermissionTo(collect([RolePermissionModels::User, RolePermissionModels::Server])
        ->flatMap(fn (RolePermissionModels $model) => [$model->viewAny(), $model->view(), $model->update()])
        ->map(fn (string $permission) => Permission::findOrCreate($permission, 'web')));
    $role->nodes()->sync([$visible->node_id]);
    [$admin] = generateTestAccount();
    $admin->syncRoles($role);
    $this->actingAs($admin->fresh());

    livewire(ServersRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
        ->assertCanSeeTableRecords([$visible])
        ->assertCanNotSeeTableRecords([$hiddenOwned, $hiddenShared]);
});

it('only suspends and unsuspends servers on nodes a restricted admin can access', function (): void {
    Http::fake();

    $user = User::factory()->create();
    $accessible = createServerModel(['owner_id' => $user->id]);
    $otherRunning = createServerModel(['owner_id' => $user->id]);
    $otherSuspended = createServerModel(['owner_id' => $user->id]);
    $otherSuspended->forceFill(['status' => ServerState::Suspended])->saveQuietly();

    $role = Role::factory()->create(['name' => 'Node Admin', 'guard_name' => 'web']);
    $role->givePermissionTo(collect([RolePermissionModels::User, RolePermissionModels::Server])
        ->flatMap(fn (RolePermissionModels $model) => [$model->viewAny(), $model->view(), $model->update()])
        ->map(fn (string $permission) => Permission::findOrCreate($permission, 'web')));
    $role->nodes()->sync([$accessible->node_id]);
    [$admin] = generateTestAccount();
    $admin->syncRoles($role);
    $this->actingAs($admin->fresh());

    // The only suspended server is on another node, so there is nothing to unsuspend.
    livewire(ServersRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
        ->assertActionHidden(TestAction::make('exclude_toggle_unsuspend')->table())
        ->callAction(TestAction::make('exclude_toggle_suspend')->table());

    expect($accessible->refresh()->isSuspended())->toBeTrue()
        ->and($otherRunning->refresh()->isSuspended())->toBeFalse();

    livewire(ServersRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
        ->assertActionHidden(TestAction::make('exclude_toggle_suspend')->table())
        ->callAction(TestAction::make('exclude_toggle_unsuspend')->table());

    expect($accessible->refresh()->isSuspended())->toBeFalse()
        ->and($otherSuspended->refresh()->isSuspended())->toBeTrue();
});

it('only lets admins who can update a user unlink their oauth', function (): void {
    $user = User::factory()->create(['oauth' => ['discord' => '123456']]);
    $unlink = TestAction::make('oauth_discord')->schemaComponent('oauth');

    $role = Role::factory()->create(['name' => 'User Viewer', 'guard_name' => 'web']);
    $role->givePermissionTo(collect([RolePermissionModels::User->viewAny(), RolePermissionModels::User->view()])
        ->map(fn (string $permission) => Permission::findOrCreate($permission, 'web')));
    [$viewer] = generateTestAccount();
    $viewer->syncRoles($role);
    $this->actingAs($viewer->fresh());

    // Mounted directly, since a disabled button does not stop a crafted request.
    livewire(ViewUser::class, ['record' => $user->getKey()])
        ->assertActionVisible($unlink)
        ->assertActionDisabled($unlink)
        ->mountAction($unlink)
        ->assertActionNotMounted()
        ->call('callMountedAction');

    expect($user->refresh()->oauth)->toBe(['discord' => '123456']);

    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::User->update(), 'web'));
    $this->actingAs($viewer->fresh());

    livewire(EditUser::class, ['record' => $user->getKey()])
        ->assertActionEnabled($unlink)
        ->callAction($unlink);

    expect($user->refresh()->oauth)->toBeEmpty();
});

it('does not send activity ips on the user pages to admins who cannot see them', function (string $page): void {
    $user = User::factory()->create();
    $log = Activity::event('user:api-key.delete')->actor($this->admin)->subject($user)->property('identifier', 'pacc_test')->log();
    ActivityLog::query()->whereKey($log->id)->update(['ip' => '203.0.113.77']);

    livewire($page, ['record' => $user->getKey()])->assertSee('203.0.113.77');

    $role = Role::factory()->create(['name' => 'User Admin', 'guard_name' => 'web']);
    $role->givePermissionTo(collect([RolePermissionModels::User->viewAny(), RolePermissionModels::User->view(), RolePermissionModels::User->update()])
        ->map(fn (string $permission) => Permission::findOrCreate($permission, 'web')));
    [$admin] = generateTestAccount();
    $admin->syncRoles($role);
    $this->actingAs($admin->fresh());

    $component = livewire($page, ['record' => $user->getKey()])
        ->assertSee('user:api-key.delete')
        ->assertDontSee('203.0.113.77');

    expect($component->html())->not->toContain('203.0.113.77');
})->with(['view' => ViewUser::class, 'edit' => EditUser::class]);

it('can still save a user who has activity', function (): void {
    $user = User::factory()->create();
    Activity::event('user:api-key.delete')->actor($this->admin)->subject($user)->property('identifier', 'pacc_test')->log();

    livewire(EditUser::class, ['record' => $user->getKey()])
        ->fillForm(['username' => 'renamedactive'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->refresh()->username)->toBe('renamedactive');
});

it('stops showing the activity table once access to the user is revoked', function (): void {
    $user = User::factory()->create();
    $component = livewire(UserActivityTable::class, ['record' => $user, 'adminView' => true])->assertSuccessful();

    $this->actingAs(User::factory()->create());

    $component->call('$refresh')->assertForbidden();
});

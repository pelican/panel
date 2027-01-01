<?php

use App\Exceptions\DisplayException;
use App\Filament\Admin\Resources\Roles\Pages\EditRole;
use App\Jobs\RevokeSftpAccessJob;
use App\Models\Role;
use App\Models\User;
use App\Services\Users\UserUpdateService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

function roleWith(string ...$permissions): Role
{
    $role = Role::factory()->create(['name' => 'Role ' . uniqid(), 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), $permissions));

    return $role;
}

beforeEach(function () {
    Bus::fake([RevokeSftpAccessJob::class]);

    [, $this->server] = generateTestAccount();
    [, $this->otherServer] = generateTestAccount();
    $this->role = roleWith('viewList server', 'view server', 'update server');
    $this->user = User::factory()->create();
    $this->user->assignRole($this->role);

    $this->assertRevoked = function (array $nodes) {
        Bus::assertDispatchedTimes(RevokeSftpAccessJob::class, count($nodes));
        foreach ($nodes as $node) {
            Bus::assertDispatched(fn (RevokeSftpAccessJob $job) => $job->user === $this->user->uuid && $job->target->is($node));
        }
    };

    $this->editRole = function (array $state) {
        $admin = User::factory()->create();
        $admin->syncRoles(Role::getRootAdmin());
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        livewire(EditRole::class, ['record' => $this->role->getKey()])
            ->fillForm($state)
            ->call('save')
            ->assertHasNoFormErrors();
    };

    Bus::assertNotDispatched(RevokeSftpAccessJob::class);
});

afterEach(fn () => Filament::setCurrentPanel(null));

it('revokes access on every node when a role is taken away', function (Closure $change) {
    $change($this->user->fresh(), $this->role);

    ($this->assertRevoked)([$this->server->node, $this->otherServer->node]);
})->with([
    'removed' => [fn (User $user, Role $role) => $user->removeRole($role)],
    'synced to none' => [fn (User $user) => $user->syncRoles([])],
    'role deleted' => [fn (User $user, Role $role) => $role->delete()],
    'user deleted' => [fn (User $user) => $user->delete()],
    'password changed' => [fn (User $user) => app(UserUpdateService::class)->handle($user, ['password' => 'new-password'])],
]);

it('revokes access when a root admin is demoted or deleted', function (Closure $change) {
    $this->user->syncRoles(Role::getRootAdmin());
    Bus::assertNotDispatched(RevokeSftpAccessJob::class);

    $change($this->user->fresh());

    ($this->assertRevoked)([$this->server->node, $this->otherServer->node]);
})->with([
    'demoted' => [fn (User $user) => $user->syncRoles([])],
    'deleted' => [fn (User $user) => $user->delete()],
]);

it('keeps the connection when another role gives the same access', function () {
    $this->user->assignRole(roleWith('view server', 'update server'));
    $this->user->removeRole($this->role);

    Bus::assertNotDispatched(RevokeSftpAccessJob::class);
});

it('revokes access on the nodes a new role excludes', function () {
    $limited = roleWith('view server');
    $limited->nodes()->attach($this->server->node);

    $this->user->assignRole($limited);

    ($this->assertRevoked)([$this->otherServer->node]);
});

it('revokes access when a role loses a server permission', function () {
    ($this->editRole)(['server_list' => ['viewList server', 'view server']]);

    ($this->assertRevoked)([$this->server->node, $this->otherServer->node]);
});

it('revokes access when a role is limited to other nodes', function () {
    ($this->editRole)(['nodes' => [$this->server->node_id]]);

    ($this->assertRevoked)([$this->otherServer->node]);
});

it('keeps connections when a role is saved without losing access', function () {
    ($this->editRole)(['name' => 'Renamed']);

    Bus::assertNotDispatched(RevokeSftpAccessJob::class);
});

it('keeps the roles of a user that can not be deleted', function () {
    $this->server->update(['owner_id' => $this->user->id]);

    expect(fn () => $this->user->fresh()->delete())->toThrow(DisplayException::class)
        ->and($this->user->fresh()->hasRole($this->role))->toBeTrue();
    Bus::assertNotDispatched(RevokeSftpAccessJob::class);
});

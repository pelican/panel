<?php

use App\Facades\Activity;
use App\Filament\Admin\Resources\Activities\Pages\ListActivities;
use App\Models\ActivityLog;
use App\Models\Role;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel(Filament::getPanel('admin')));
afterEach(fn () => Filament::setCurrentPanel(null));

it('root admin can see activity from every panel', function (): void {
    [$admin, $server] = generateTestAccount([]);
    $admin = $admin->syncRoles(Role::getRootAdmin());

    Activity::event('auth:success')->actor($admin)->log();
    Activity::event('server:power.start')->subject($server)->log();

    $this->actingAs($admin);
    livewire(ListActivities::class)
        ->assertSuccessful()
        ->assertCountTableRecords(ActivityLog::count())
        ->assertCanSeeTableRecords(ActivityLog::all());
});

it('escapes an unknown event name in the view modal label', function (): void {
    [$admin, $server] = generateTestAccount([]);
    $admin = $admin->syncRoles(Role::getRootAdmin());

    $log = Activity::event('server:<img src=x onerror=alert(1)>')->subject($server)->log();

    expect($log->getLabel())
        ->not->toContain('<img')
        ->toContain('&lt;img');

    $this->actingAs($admin);
    livewire(ListActivities::class)
        ->callAction(TestAction::make('view')->table($log))
        ->assertHasNoActionErrors();
});

it('renders a group event name without throwing', function (): void {
    [$admin, $server] = generateTestAccount([]);
    $admin = $admin->syncRoles(Role::getRootAdmin());

    // A node can name a whole translation group; the lookup must not throw.
    $log = Activity::event('server:backup')->subject($server)->property('foo', 'bar')->log();

    expect($log->getLabel())->toBe('activity.server.backup')
        ->and($log->hasAdditionalMetadata())->toBeTrue();

    $this->actingAs($admin);
    livewire(ListActivities::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$log]);
});

it('event filter narrows the table', function (): void {
    [$admin] = generateTestAccount([]);
    $admin = $admin->syncRoles(Role::getRootAdmin());

    Activity::event('auth:success')->actor($admin)->log();
    Activity::event('auth:fail')->log();

    $this->actingAs($admin);
    livewire(ListActivities::class)
        ->filterTable('event', 'auth:fail')
        ->assertCountTableRecords(1);
});

it('user without view activityLog is forbidden', function (): void {
    $role = Role::factory()->create(['name' => 'IP Viewer', 'guard_name' => 'web']);
    // seeIps alone must not grant access to the viewer.
    $role->givePermissionTo(Permission::findOrCreate('seeIps activityLog', 'web'));
    [$user] = generateTestAccount([]);
    $user = $user->syncRoles($role);

    $this->actingAs($user);
    livewire(ListActivities::class)
        ->assertForbidden();
});

it('user with view activityLog can see the viewer', function (): void {
    $role = Role::factory()->create(['name' => 'Auditor', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate('view activityLog', 'web'));
    [$user] = generateTestAccount([]);
    $user = $user->syncRoles($role);

    Activity::event('auth:success')->log();

    $this->actingAs($user);
    livewire(ListActivities::class)
        ->assertSuccessful()
        ->assertCountTableRecords(ActivityLog::count());
});

it('flattens nested properties for the metadata modal', function (): void {
    [$admin] = generateTestAccount([]);
    $admin = $admin->syncRoles(Role::getRootAdmin());

    // Nested-only properties trip KeyValue's state cast without the flatten.
    $log = Activity::event('settings:update')->property('changes', ['APP_NAME' => ['old' => 'A', 'new' => null]])->log();

    $this->actingAs($admin);
    livewire(ListActivities::class)
        ->mountAction(TestAction::make('view')->table($log))
        ->assertActionDataSet(['properties' => ['changes.APP_NAME.old' => 'A', 'changes.APP_NAME.new' => 'NULL']]);
});

it('user with view activityLog can open the properties modal', function (): void {
    $role = Role::factory()->create(['name' => 'Modal Auditor', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate('view activityLog', 'web'));
    [$user] = generateTestAccount([]);
    $user = $user->syncRoles($role);

    $log = Activity::event('auth:success')->log();

    $this->actingAs($user);
    livewire(ListActivities::class)
        ->callAction(TestAction::make('view')->table($log))
        ->assertHasNoActionErrors();
});

it('subject filter narrows the table by morph alias', function (): void {
    [$admin, $server] = generateTestAccount([]);
    $admin = $admin->syncRoles(Role::getRootAdmin());

    ActivityLog::query()->delete();
    Activity::event('server:power.start')->subject($server)->log();
    Activity::event('auth:success')->actor($admin)->log();

    $this->actingAs($admin);
    livewire(ListActivities::class)
        ->filterTable('subject_type', $server->getMorphClass())
        ->assertCountTableRecords(1);
});

it('does not query per row', function (): void {
    [$admin, $server] = generateTestAccount([]);
    $admin = $admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($admin);

    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        livewire(ListActivities::class)->assertSuccessful();

        return count(DB::getQueryLog());
    };

    Activity::event('server:power.start')->subject($server)->log();
    $count(); // Warm the permission and settings caches.
    $baseline = $count();

    foreach (range(1, 10) as $ignored) {
        Activity::event('server:power.start')->subject($server)->log();
    }

    expect($count())->toBe($baseline);
});

it('hides request IPs in the properties modal without seeIps activityLog', function (): void {
    $role = Role::factory()->create(['name' => 'IP-less Auditor', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate('view activityLog', 'web'));
    [$user] = generateTestAccount([]);
    $user = $user->syncRoles($role);

    $log = Activity::event('auth:success')->withRequestMetadata()->property('ip', '203.0.113.9')->log();

    $this->actingAs($user);
    $data = livewire(ListActivities::class)
        ->mountAction(TestAction::make('view')->table($log))
        ->instance()->mountedActions[0]['data'];

    expect($data['properties'])->not->toHaveKey('ip')
        ->and($data)->not->toHaveKey('ip');
});

it('shows request IPs in the properties modal with seeIps activityLog', function (): void {
    [$admin] = generateTestAccount([]);
    $admin = $admin->syncRoles(Role::getRootAdmin());

    $log = Activity::event('auth:success')->property('ip', '203.0.113.9')->log();

    $this->actingAs($admin);
    livewire(ListActivities::class)
        ->mountAction(TestAction::make('view')->table($log))
        ->assertActionDataSet(['properties' => ['ip' => '203.0.113.9']]);
});

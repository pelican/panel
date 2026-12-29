<?php

use App\Enums\ServerState;
use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Schedules\Pages\EditSchedule;
use App\Filament\Server\Resources\Schedules\RelationManagers\TasksRelationManager;
use App\Models\Schedule;
use App\Models\Server;
use App\Models\Subuser;
use App\Models\Task;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

/**
 * Opens the tasks table on the edit page of a new schedule as a subuser with the given permissions.
 *
 * @param  SubuserPermission[]  $permissions
 * @return array{Testable, User, Server, Schedule, Task}
 */
function openTasksTable(array $permissions): array
{
    [$user, $server] = generateTestAccount($permissions);
    $schedule = Schedule::factory()->create(['server_id' => $server->id]);
    $task = Task::factory()->create(['schedule_id' => $schedule->id, 'sequence_id' => 1, 'action' => 'command', 'payload' => 'say first']);

    test()->actingAs($user);
    Filament::setTenant($server);

    $table = livewire(TasksRelationManager::class, ['ownerRecord' => $schedule, 'pageClass' => EditSchedule::class]);

    return [$table, $user, $server, $schedule, $task];
}

/**
 * Changes the permissions of a subuser, like the server owner would between two requests of the subuser.
 *
 * @param  SubuserPermission[]  $permissions
 */
function changeSubuserPermissions(User $user, Server $server, array $permissions): void
{
    Subuser::query()->where('user_id', $user->id)->where('server_id', $server->id)->firstOrFail()->update(['permissions' => $permissions]);

    // Permissions are remembered for the duration of a request.
    $server->unsetRelation('subusers');
    Context::flush();
}

it('lets a subuser that can update and delete schedules manage the tasks of a schedule', function (): void {
    [$table, , , $schedule, $task] = openTasksTable([SubuserPermission::ScheduleRead, SubuserPermission::ScheduleUpdate, SubuserPermission::ScheduleDelete, SubuserPermission::ControlConsole]);

    $table
        ->assertCanSeeTableRecords([$task])
        ->callAction(TestAction::make('create')->table(), ['action' => 'command', 'payload' => 'say second'])
        ->assertHasNoFormErrors()
        ->callAction(TestAction::make('delete')->table($task));

    $this->assertDatabaseHas('tasks', ['schedule_id' => $schedule->id, 'payload' => 'say second']);
    $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
});

it('does not delete tasks without the permission to delete schedules', function (): void {
    [$table, , , , $task] = openTasksTable([SubuserPermission::ScheduleRead, SubuserPermission::ScheduleUpdate]);

    $table
        ->assertActionVisible(TestAction::make('edit')->table($task))
        ->assertActionHidden(TestAction::make('delete')->table($task))
        ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $task->id])
        ->call('callMountedAction');

    $this->assertDatabaseHas('tasks', ['id' => $task->id]);
});

it('blocks an open tasks table once the permission to read schedules is revoked', function (): void {
    [$table, $user, $server, $schedule] = openTasksTable([SubuserPermission::ScheduleRead, SubuserPermission::ScheduleUpdate, SubuserPermission::ControlConsole]);

    changeSubuserPermissions($user, $server, [SubuserPermission::ControlConsole]);

    $table->call('mountAction', 'create', [], ['table' => true])->assertForbidden();

    expect($schedule->tasks()->count())->toBe(1);
});

it('does not open the tasks of a schedule that belongs to another server', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::ScheduleRead, SubuserPermission::ScheduleUpdate, SubuserPermission::ScheduleDelete]);
    $otherServer = createServerModel();
    $schedule = Schedule::factory()->create(['server_id' => $otherServer->id]);
    $task = Task::factory()->create(['schedule_id' => $schedule->id, 'sequence_id' => 1, 'action' => 'command', 'payload' => 'say other']);

    // Access is checked for the server of the route, which the user can open.
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(TasksRelationManager::class, ['ownerRecord' => $schedule, 'pageClass' => EditSchedule::class])
        ->assertForbidden()
        ->assertDontSee('say other');

    $this->assertDatabaseHas('tasks', ['id' => $task->id]);
});

it('blocks an open tasks table once the server is in a conflict state', function (): void {
    [$table, , $server] = openTasksTable([SubuserPermission::ScheduleRead, SubuserPermission::ScheduleUpdate, SubuserPermission::ControlConsole]);

    $server->update(['status' => ServerState::Suspended]);

    $table->call('$refresh')->assertForbidden();
});

it('does not change tasks from an open tasks table once the permission to update schedules is revoked', function (): void {
    [$table, $user, $server, $schedule, $task] = openTasksTable([SubuserPermission::ScheduleRead, SubuserPermission::ScheduleUpdate, SubuserPermission::ScheduleDelete, SubuserPermission::ControlConsole]);
    $second = Task::factory()->create(['schedule_id' => $schedule->id, 'sequence_id' => 2, 'action' => 'command', 'payload' => 'say second']);

    changeSubuserPermissions($user, $server, [SubuserPermission::ScheduleRead, SubuserPermission::ControlConsole]);

    $table
        ->call('$refresh')
        ->assertCanSeeTableRecords([$task, $second])
        ->assertActionHidden(TestAction::make('create')->table())
        ->assertActionHidden(TestAction::make('edit')->table($task))
        ->assertActionHidden(TestAction::make('delete')->table($task))
        ->call('reorderTable', [(string) $second->id, (string) $task->id])
        ->call('mountAction', 'create', [], ['table' => true])
        ->set('mountedActions.0.data.action', 'command')
        ->set('mountedActions.0.data.payload', 'say third')
        ->call('callMountedAction')
        ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $task->id])
        ->call('callMountedAction');

    expect($schedule->tasks()->orderBy('sequence_id')->pluck('payload')->all())->toBe(['say first', 'say second']);
});

it('tells the edit page when the tasks of a schedule change', function (): void {
    [$table] = openTasksTable([SubuserPermission::ScheduleRead, SubuserPermission::ScheduleUpdate, SubuserPermission::ScheduleDelete, SubuserPermission::ControlConsole]);

    $table
        ->callAction(TestAction::make('create')->table(), ['action' => 'command', 'payload' => 'say second'])
        ->assertDispatched('schedule-tasks-updated');
});

it('enables run now once the first task is added without reloading the page', function (): void {
    [$user, $server] = generateTestAccount();
    $schedule = Schedule::factory()->create(['server_id' => $server->id]);

    $this->actingAs($user);
    Filament::setTenant($server);

    $page = livewire(EditSchedule::class, ['record' => $schedule->getRouteKey()])
        ->assertActionDisabled('run_now');

    Task::factory()->create(['schedule_id' => $schedule->id, 'sequence_id' => 1, 'action' => 'command', 'payload' => 'say hi']);

    $page->dispatch('schedule-tasks-updated')
        ->assertActionEnabled('run_now');
});

it('confirms that run now started the schedule', function (): void {
    Bus::fake();

    [$user, $server] = generateTestAccount();
    $schedule = Schedule::factory()->create(['server_id' => $server->id]);
    Task::factory()->create(['schedule_id' => $schedule->id, 'sequence_id' => 1, 'action' => 'command', 'payload' => 'say hi']);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(EditSchedule::class, ['record' => $schedule->getRouteKey()])
        ->callAction('run_now')
        ->assertNotified(trans('server/schedule.run_now_started'));
});

it('says so when run now skips a schedule because the server is offline', function (): void {
    Bus::fake();

    [$user, $server] = generateTestAccount();
    $schedule = Schedule::factory()->create(['server_id' => $server->id, 'only_when_online' => true]);
    Task::factory()->create(['schedule_id' => $schedule->id, 'sequence_id' => 1, 'action' => 'command', 'payload' => 'say hi']);

    Http::fake(['*' => Http::response(['state' => 'offline'], headers: ['User-Agent' => "Pelican Wings/v1.0.0 (id:{$server->node->daemon_token_id})"])]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(EditSchedule::class, ['record' => $schedule->getRouteKey()])
        ->callAction('run_now')
        ->assertNotified(trans('server/schedule.run_now_skipped'));

    Bus::assertNothingDispatched();
});

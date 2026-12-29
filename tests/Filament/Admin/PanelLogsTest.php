<?php

use App\Filament\Admin\Pages\ListLogs;
use App\Filament\Admin\Pages\ViewLogs;
use App\Models\Role;
use App\Models\User;
use Boquizo\FilamentLogViewer\FilamentLogViewerPlugin;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    // A folder of its own, so the logs already on the machine don't push this one to another page of the table.
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'panel-logs-' . uniqid();
    mkdir($directory);
    config()->set('filament-log-viewer.storage_path', $directory);

    file_put_contents(panelLogPath(), "[2020-01-02 10:00:00] testing.ERROR: An older error\n");
});

afterEach(function (): void {
    if (file_exists(panelLogPath())) {
        unlink(panelLogPath());
    }

    rmdir(config('filament-log-viewer.storage_path'));

    Filament::setCurrentPanel(null);
});

function panelLogPath(): string
{
    return config('filament-log-viewer.storage_path') . DIRECTORY_SEPARATOR . 'laravel-2020-01-02.log';
}

function panelLogRecordKey(): string
{
    return (string) collect(FilamentLogViewerPlugin::get()->getLogsTableRecords())
        ->search(fn (array $record) => $record['date'] === '2020-01-02');
}

/** @param  string[]  $permissions */
function panelLogUser(array $permissions): User
{
    $role = Role::factory()->create(['name' => 'Log Role', 'guard_name' => 'web']);
    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    [$user] = generateTestAccount([]);

    return $user->syncRoles($role);
}

it('offers a delete permission for the panel log', function (): void {
    expect(Role::getPermissionList()['panelLog'])->toContain('view', 'delete');
});

it('user with only view panelLog cannot delete a log from the view page', function (): void {
    $this->actingAs(panelLogUser(['view panelLog']));

    livewire(ViewLogs::class, ['record' => '2020-01-02'])
        ->assertSuccessful()
        ->assertActionHidden('delete')
        ->call('mountAction', 'delete')
        ->call('callMountedAction');

    expect(file_exists(panelLogPath()))->toBeTrue();
});

it('user with only view panelLog cannot delete a log from the list page', function (): void {
    $this->actingAs(panelLogUser(['view panelLog']));

    $key = panelLogRecordKey();

    livewire(ListLogs::class)
        ->assertSuccessful()
        ->assertActionHidden(TestAction::make('delete')->table($key))
        ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $key])
        ->call('callMountedAction');

    expect(file_exists(panelLogPath()))->toBeTrue();
});

it('user with only view panelLog cannot bulk delete logs', function (): void {
    $this->actingAs(panelLogUser(['view panelLog']));

    $key = panelLogRecordKey();

    livewire(ListLogs::class)
        ->assertSuccessful()
        ->assertActionHidden(TestAction::make('exclude_delete')->table()->bulk())
        ->set('selectedTableRecords', [$key])
        ->call('mountAction', 'exclude_delete', [], ['table' => true, 'bulk' => true])
        ->call('callMountedAction');

    expect(file_exists(panelLogPath()))->toBeTrue();
});

it('user with delete panelLog can delete a log from the view page', function (): void {
    $this->actingAs(panelLogUser(['view panelLog', 'delete panelLog']));

    livewire(ViewLogs::class, ['record' => '2020-01-02'])
        ->assertSuccessful()
        ->assertActionVisible('delete')
        ->callAction('delete');

    expect(file_exists(panelLogPath()))->toBeFalse();
});

it('user with delete panelLog can delete a log from the list page', function (): void {
    $this->actingAs(panelLogUser(['view panelLog', 'delete panelLog']));

    livewire(ListLogs::class)
        ->assertSuccessful()
        ->callAction(TestAction::make('delete')->table(panelLogRecordKey()));

    expect(file_exists(panelLogPath()))->toBeFalse();
});

it('user with delete panelLog can bulk delete logs', function (): void {
    $this->actingAs(panelLogUser(['view panelLog', 'delete panelLog']));

    livewire(ListLogs::class)
        ->assertSuccessful()
        ->selectTableRecords([panelLogRecordKey()])
        ->callAction(TestAction::make('exclude_delete')->table()->bulk());

    expect(file_exists(panelLogPath()))->toBeFalse();
});

it('names the log in the delete and download labels on the list page', function (): void {
    $this->actingAs(panelLogUser(['view panelLog', 'delete panelLog']));

    $key = panelLogRecordKey();

    livewire(ListLogs::class)
        ->assertSuccessful()
        ->assertActionHasLabel(TestAction::make('delete')->table($key), 'Delete log January 2, 2020')
        ->assertActionHasLabel(TestAction::make('download')->table($key), 'Download log January 2, 2020')
        ->assertDontSeeHtml(':log');
});

it('names the log in the delete and download labels on the view page', function (): void {
    $this->actingAs(panelLogUser(['view panelLog', 'delete panelLog']));

    livewire(ViewLogs::class, ['record' => '2020-01-02'])
        ->assertSuccessful()
        ->assertActionHasLabel('delete', 'Delete log January 2, 2020')
        ->assertActionHasLabel('download', 'Download log January 2, 2020')
        ->assertDontSeeHtml(':log');
});

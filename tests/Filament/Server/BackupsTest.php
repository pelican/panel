<?php

use App\Filament\Server\Resources\Backups\Pages\ListBackups;
use App\Models\Backup;
use App\Models\BackupHost;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

it('shows the error of the node when it refuses a restore', function () {
    Http::fake(['*' => Http::response(['error' => 'The node refused this download link.'], 400)]);

    [$user, $server] = generateTestAccount();
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'backup_host_id' => BackupHost::factory()->create()->id,
        'is_successful' => true,
        'completed_at' => now(),
    ]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ListBackups::class)
        ->callAction(TestAction::make('exclude_restore')->table($backup), ['truncate' => false])
        ->assertNotified(trans('server/backup.actions.restore.notification_fail'));

    expect($server->refresh()->status)->toBeNull();
});

it('refreshes the backup count in the sidebar after deleting a backup', function () {
    Http::fake(['*' => Http::response(status: 204)]);

    [$user, $server] = generateTestAccount();
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'backup_host_id' => BackupHost::factory()->create()->id,
        'is_successful' => true,
        'completed_at' => now(),
    ]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ListBackups::class)
        ->callAction(TestAction::make('exclude_delete')->table($backup))
        ->assertDispatched('refresh-sidebar');
});

it('only polls the backups table while a backup runs', function () {
    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ListBackups::class)->assertDontSeeHtml('wire:poll');

    Backup::factory()->create(['server_id' => $server->id, 'backup_host_id' => BackupHost::factory()->create()->id, 'completed_at' => null]);

    livewire(ListBackups::class)->assertSeeHtml('wire:poll.5s');
});

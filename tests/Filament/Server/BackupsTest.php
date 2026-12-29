<?php

use App\Filament\Server\Resources\Backups\Pages\ListBackups;
use App\Models\Backup;
use App\Models\BackupHost;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

it('shows the error of the node when it refuses a restore', function (): void {
    [$user, $server] = generateTestAccount();

    // Wings identifies itself, otherwise the refusal is taken for a node that does not match.
    Http::fake(['*' => Http::response(['error' => 'The node refused this download link.'], 400, ['User-Agent' => "Pelican Wings/v1.0.0 (id:{$server->node->daemon_token_id})"])]);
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
        ->assertNotified(Notification::make()
            ->title(trans('server/backup.actions.restore.notification_fail'))
            ->body('The node refused this download link.')
            ->danger());

    expect($server->refresh()->status)->toBeNull();
});

it('refreshes the backup count in the sidebar after deleting a backup', function (): void {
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

it('only polls the backups table while a backup runs', function (): void {
    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ListBackups::class)->assertDontSeeHtml('wire:poll');

    Backup::factory()->create(['server_id' => $server->id, 'backup_host_id' => BackupHost::factory()->create()->id, 'completed_at' => null]);

    livewire(ListBackups::class)->assertSeeHtml('wire:poll.5s');
});

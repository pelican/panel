<?php

use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Allocations\Pages\ListAllocations;
use App\Filament\Server\Resources\Backups\Pages\ListBackups;
use App\Filament\Server\Resources\Databases\Pages\ListDatabases;
use App\Filament\Server\Resources\Files\Pages\ListFiles;
use App\Filament\Server\Resources\Schedules\Pages\CreateSchedule;
use App\Filament\Server\Resources\Subusers\Pages\ListSubusers;
use App\Models\Allocation;
use App\Models\Backup;
use App\Models\BackupHost;
use App\Models\DatabaseHost;
use App\Models\Server;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

function throttledNotificationTitle(): string
{
    return trans('filament-actions::notifications.throttled.title');
}

function inviteTestSubuser(string $email)
{
    return livewire(ListSubusers::class)
        ->callAction(TestAction::make('invite')->table(), ['email' => $email, 'control' => ['console']]);
}

it('throttles subuser invitations per server', function (): void {
    config()->set('http.rate_limit.subuser_create', 2);

    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setTenant($server);

    inviteTestSubuser('first@example.com')->assertNotified(trans('server/user.notification_add'));
    inviteTestSubuser('second@example.com')->assertNotified(trans('server/user.notification_add'));
    inviteTestSubuser('third@example.com')->assertNotified(throttledNotificationTitle());

    expect($server->subusers()->count())->toBe(2)
        ->and(User::query()->where('email', 'third@example.com')->exists())->toBeFalse();

    // Another server of the same user is not affected.
    Filament::setTenant($other = createServerModel(['user_id' => $user->id]));

    inviteTestSubuser('third@example.com')->assertNotified(trans('server/user.notification_add'));

    expect($other->subusers()->count())->toBe(1);
});

it('shares the subuser invitation throttle with the client api', function (): void {
    config()->set('http.rate_limit.subuser_create', 1);

    $invite = fn (Server $server, string $email) => $this->postJson("/api/client/servers/$server->uuid/users", [
        'email' => $email,
        'permissions' => [SubuserPermission::ControlConsole->value],
    ]);

    [$user, $server] = generateTestAccount();
    $other = createServerModel(['user_id' => $user->id]);

    $this->actingAs($user);

    // Used up through the client api, the panel has to refuse.
    $invite($server, 'api@example.com')->assertOk();

    Filament::setTenant($server);
    inviteTestSubuser('panel@example.com')->assertNotified(throttledNotificationTitle());

    expect($server->subusers()->count())->toBe(1);

    // Used up through the panel, the client api has to refuse.
    Filament::setTenant($other);
    inviteTestSubuser('panel@example.com')->assertNotified(trans('server/user.notification_add'));

    $invite($other, 'api@example.com')->assertTooManyRequests();

    expect($other->subusers()->count())->toBe(1);
});

it('throttles database creation', function (): void {
    config()->set('http.rate_limit.database_create', 1);

    [$user, $server] = generateTestAccount();
    $server->update(['database_limit' => 5]);

    $host = DatabaseHost::factory()->create(['host' => '127.0.0.1', 'port' => 1]);
    $host->nodes()->attach($server->node_id);

    $this->actingAs($user);
    Filament::setTenant($server);

    $create = fn () => livewire(ListDatabases::class)
        ->callAction(TestAction::make('new')->table(), ['database_host_id' => $host->id, 'database' => 'test', 'remote' => '%']);

    // There is no database server to connect to, but the attempt counts.
    $create()->assertNotNotified(throttledNotificationTitle());
    $create()->assertNotified(throttledNotificationTitle());
});

it('throttles file pulls', function (): void {
    config()->set('http.rate_limit.file_pull', 1);

    Http::fake(['*/files/pull' => Http::response(status: 204), '*' => Http::response(['data' => []])]);

    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setTenant($server);

    $pull = fn () => livewire(ListFiles::class)
        ->callAction(TestAction::make('uploadURL')->table(), ['url' => 'https://example.com/file.zip']);

    $pull()->assertNotNotified(throttledNotificationTitle());
    $pull()->assertNotified(throttledNotificationTitle());

    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/files/pull')))->toHaveCount(1);
});

it('throttles schedule creation', function (): void {
    config()->set('http.rate_limit.default', 1);

    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setTenant($server);

    $create = fn (string $name) => livewire(CreateSchedule::class)
        ->fillForm([
            'name' => $name,
            'cron_minute' => '*/5',
            'cron_hour' => '*',
            'cron_day_of_month' => '*',
            'cron_month' => '*',
            'cron_day_of_week' => '*',
        ])
        ->call('create');

    $create('first')->assertHasNoFormErrors()->assertNotNotified(throttledNotificationTitle());
    $create('second')->assertNotified(throttledNotificationTitle());

    expect($server->schedules()->pluck('name')->all())->toBe(['first']);
});

it('throttles allocation creation', function (): void {
    config()->set('http.rate_limit.default', 1);
    config()->set('panel.client_features.allocations.enabled', true);
    config()->set('panel.client_features.allocations.range_start', 30000);
    config()->set('panel.client_features.allocations.range_end', 30100);

    [$user, $server] = generateTestAccount();
    $server->update(['allocation_limit' => 5]);

    Allocation::factory()->count(2)->create(['node_id' => $server->node_id]);

    $this->actingAs($user);
    Filament::setTenant($server);

    $add = fn () => livewire(ListAllocations::class)->callAction(TestAction::make('add_allocation')->table());

    $add()->assertNotNotified(throttledNotificationTitle());
    $add()->assertNotified(throttledNotificationTitle());

    expect($server->allocations()->count())->toBe(2);
});

it('throttles backup restores', function (): void {
    config()->set('http.rate_limit.backup_restore', 1);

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

    $restore = fn () => livewire(ListBackups::class)
        ->callAction(TestAction::make('exclude_restore')->table($backup), ['truncate' => false]);

    $restore()->assertNotNotified(throttledNotificationTitle());

    $server->update(['status' => null]);

    $restore()->assertNotified(throttledNotificationTitle());

    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/restore')))->toHaveCount(1);
});

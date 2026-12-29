<?php

use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Subusers\Pages\ListSubusers;
use App\Models\ActivityLog;
use App\Models\Server;
use App\Models\Subuser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

function subuserActivity(string $event, Server $server, string $email): ActivityLog
{
    $log = ActivityLog::query()->where('event', $event)->where('properties->email', $email)->sole();

    expect($log->subjects->pluck('subject_type', 'subject_id')->all())
        ->toContain($server->getMorphClass(), (new User())->getMorphClass());

    return $log;
}

it('logs a panel invite the same way the client api does', function (): void {
    [$user, $server] = generateTestAccount();
    $this->actingAs($user);

    $this->postJson("/api/client/servers/$server->uuid/users", [
        'email' => 'api@example.com',
        'permissions' => [SubuserPermission::ControlConsole->value],
    ])->assertOk();

    $api = subuserActivity('server:subuser.create', $server, 'api@example.com');

    Filament::setTenant($server);
    livewire(ListSubusers::class)
        ->callAction(TestAction::make('invite')->table(), ['email' => 'panel@example.com', 'control' => ['console']])
        ->assertNotified(trans('server/user.notification_add'));

    $panel = subuserActivity('server:subuser.create', $server, 'panel@example.com');

    expect($panel->actor_id)->toBe($user->id)
        ->and($panel->properties->get('email'))->toBe('panel@example.com')
        ->and($panel->properties->get('permissions'))->toBe($api->properties->get('permissions'));
});

it('logs panel subuser updates and deletions', function (): void {
    [$user, $server] = generateTestAccount();
    $subuser = Subuser::factory()->create([
        'server_id' => $server->id,
        'user_id' => User::factory()->create()->id,
        'permissions' => [SubuserPermission::WebsocketConnect->value],
    ]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ListSubusers::class)
        ->callAction(TestAction::make('edit')->table($subuser), ['control' => ['console']])
        ->assertNotified(trans('server/user.notification_edit'));

    expect(subuserActivity('server:subuser.update', $server, $subuser->user->email)->properties->get('new'))
        ->toBe([SubuserPermission::ControlConsole->value, SubuserPermission::WebsocketConnect->value]);

    livewire(ListSubusers::class)
        ->callAction(TestAction::make('delete')->table($subuser))
        ->assertNotified(trans('server/user.notification_delete'));

    expect(subuserActivity('server:subuser.delete', $server, $subuser->user->email)->properties->get('revoked'))->toBeTrue();
});

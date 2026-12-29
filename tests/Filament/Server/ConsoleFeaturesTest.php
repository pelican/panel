<?php

use App\Enums\ServerState;
use App\Enums\SubuserPermission;
use App\Filament\Server\Pages\Console;
use App\Models\ActivityLog;
use App\Models\EggVariable;
use App\Models\Server;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('server');
    Http::fake();
});
afterEach(fn () => Filament::setCurrentPanel(null));

function prepareFeatureServer(Server $server, bool $viewable = true, bool $editable = true): void
{
    $server->egg->forceFill([
        'features' => ['eula', 'java_version', 'gsl_token', 'pid_limit'],
        'docker_images' => ['Java 17' => 'java:17', 'Java 21' => 'java:21'],
    ])->saveOrFail();
    $server->forceFill(['image' => 'java:17'])->saveOrFail();

    EggVariable::factory()->create([
        'egg_id' => $server->egg_id,
        'env_variable' => 'STEAM_ACC',
        'default_value' => 'old-token',
        'rules' => ['required', 'string'],
        'user_viewable' => $viewable,
        'user_editable' => $editable,
    ]);
    $server->ensureVariablesExist();
}

function mountFeature(string $feature): mixed
{
    return livewire(Console::class)->dispatch('mount-feature', data: json_encode(['key' => $feature]));
}

function isRestartRequest(Request $request): bool
{
    return str_ends_with($request->url(), '/power') && $request['action'] === 'restart';
}

dataset('features', [
    'eula' => ['eula', SubuserPermission::FileUpdate],
    'java version' => ['java_version', SubuserPermission::StartupDockerImage],
    'gsl token' => ['gsl_token', SubuserPermission::StartupUpdate],
]);

it('opens a feature popup with its own and the restart permission', function (string $feature, SubuserPermission $permission): void {
    [$user, $server] = generateTestAccount([$permission, SubuserPermission::ControlRestart]);
    prepareFeatureServer($server);

    $this->actingAs($user);
    Filament::setTenant($server);

    mountFeature($feature)->assertActionMounted($feature);
})->with('features');

it('does not offer a feature popup without both permissions', function (string $feature, SubuserPermission $permission, bool $restartOnly): void {
    [$user, $server] = generateTestAccount([$restartOnly ? SubuserPermission::ControlRestart : $permission]);
    prepareFeatureServer($server);

    $this->actingAs($user);
    Filament::setTenant($server);

    mountFeature($feature)
        ->assertActionNotMounted()
        ->assertActionDoesNotExist($feature);
})->with('features')->with(['restart only' => true, 'no restart' => false]);

it('does not offer a feature popup while the server is in a conflict state', function (string $feature, SubuserPermission $permission, ?ServerState $state): void {
    [$user, $server] = generateTestAccount();
    prepareFeatureServer($server);

    if ($state) {
        $server->forceFill(['status' => $state])->saveOrFail();
    } else {
        $server->node->forceFill(['maintenance_mode' => true])->saveOrFail();
    }

    $this->actingAs($user);
    Filament::setTenant($server->refresh());

    mountFeature($feature)
        ->assertActionNotMounted()
        ->assertActionDoesNotExist($feature);
})->with('features')->with([
    'suspended' => ServerState::Suspended,
    'installing' => ServerState::Installing,
    'restoring' => ServerState::RestoringBackup,
    'node maintenance' => null,
]);

it('offers an informational popup without the restart permission, but not on a suspended server', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);
    prepareFeatureServer($server);

    $this->actingAs($user);
    Filament::setTenant($server);

    mountFeature('pid_limit')->assertActionMounted('pid_limit');

    $server->forceFill(['status' => ServerState::Suspended])->saveOrFail();

    mountFeature('pid_limit')
        ->assertActionNotMounted()
        ->assertActionDoesNotExist('pid_limit');
});

it('does not run a feature popup that was open when the server got suspended', function (): void {
    [$user, $server] = generateTestAccount();
    prepareFeatureServer($server);

    $this->actingAs($user);
    Filament::setTenant($server);

    $component = mountFeature('java_version')
        ->assertActionMounted('java_version')
        ->set('mountedActions.0.data.image', 'java:21');

    $server->forceFill(['status' => ServerState::Suspended])->saveOrFail();

    try {
        $component->call('callMountedAction');
    } catch (Throwable) {
        // Filament may refuse to resolve the missing action, what matters is that nothing ran.
    }

    expect($server->refresh()->image)->toBe('java:17');
    Http::assertNotSent(fn (Request $request) => isRestartRequest($request));
});

it('does not offer the gsl token popup when users can not edit the variable', function (bool $viewable, bool $editable): void {
    [$user, $server] = generateTestAccount();
    prepareFeatureServer($server, $viewable, $editable);

    $this->actingAs($user);
    Filament::setTenant($server);

    mountFeature('gsl_token')
        ->assertActionNotMounted()
        ->assertActionDoesNotExist('gsl_token');
})->with([
    'read-only' => [true, false],
    'hidden' => [false, true],
    'hidden and read-only' => [false, false],
]);

it('does not offer the gsl token popup when the server has no such variable', function (): void {
    [$user, $server] = generateTestAccount();
    $server->egg->forceFill(['features' => ['gsl_token']])->saveOrFail();

    $this->actingAs($user);
    Filament::setTenant($server);

    mountFeature('gsl_token')
        ->assertSuccessful()
        ->assertActionNotMounted()
        ->assertActionDoesNotExist('gsl_token');
});

it('stores an editable gsl token and restarts the server', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::StartupUpdate, SubuserPermission::ControlRestart]);
    prepareFeatureServer($server);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Console::class)
        ->callAction('gsl_token', ['gsltoken' => 'new-token'])
        ->assertHasNoFormErrors();

    expect($server->variables()->where('env_variable', 'STEAM_ACC')->first()->server_value)->toBe('new-token')
        ->and(ActivityLog::query()->where('event', 'server:startup.edit')->count())->toBe(1);
    Http::assertSent(fn (Request $request) => isRestartRequest($request));
});

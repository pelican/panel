<?php

use App\Enums\SubuserPermission;
use App\Filament\Server\Pages\Mounts;
use App\Filament\Server\Pages\Settings;
use App\Filament\Server\Pages\Startup;
use App\Models\ServerVariable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([])]);
    Filament::setCurrentPanel('server');
});

afterEach(fn () => Filament::setCurrentPanel(null));

it('does not give the server record to the browser', function (string $page, array $permissions): void {
    [$user, $server] = generateTestAccount($permissions);
    $server->update(['external_id' => 'record-only-value']);

    $this->actingAs($user);
    Filament::setTenant($server);

    $component = livewire($page)->call('getRecord');

    expect(json_encode($component->effects['returns'] ?? []))->not->toContain('record-only-value');
    $component->assertForbidden();
})->with([
    'settings' => [Settings::class, [SubuserPermission::WebsocketConnect]],
    'startup' => [Startup::class, [SubuserPermission::StartupRead]],
    'mounts' => [Mounts::class, [SubuserPermission::MountRead]],
]);

it('does not give hidden startup variables to the browser after a preview', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::StartupRead]);

    $egg = cloneEggAndVariables($server->egg);
    $server->update(['egg_id' => $egg->id, 'startup' => $egg->startup_commands[array_key_first($egg->startup_commands)]]);
    $variable = $egg->variables()->firstOrFail();
    $variable->update(['user_viewable' => false]);
    ServerVariable::query()->updateOrCreate(
        ['server_id' => $server->id, 'variable_id' => $variable->id],
        ['variable_value' => 'hidden-variable-value'],
    );

    $this->actingAs($user);
    Filament::setTenant($server->fresh());

    $component = livewire(Startup::class)
        ->callAction(TestAction::make('hint_preview')->schemaComponent('startup_select', schema: 'form'))
        ->call('getRecord');

    expect(json_encode($component->effects['returns'] ?? []))->not->toContain('hidden-variable-value');
    $component->assertForbidden();
});

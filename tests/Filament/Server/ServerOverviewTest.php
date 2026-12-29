<?php

use App\Filament\Server\Widgets\ServerOverview;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

it('shows the overview of the current server', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ServerOverview::class, ['server' => $server])
        ->assertSuccessful()
        ->assertSee($server->name)
        ->call('$refresh')
        ->assertSuccessful()
        ->assertSee($server->name);
});

it('does not show the overview of a server that is not the current server', function (): void {
    Http::fake(['*' => Http::response(['state' => 'running', 'utilization' => []])]);

    [$user, $server] = generateTestAccount();
    $otherServer = createServerModel(['name' => 'another server']);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ServerOverview::class, ['server' => $otherServer])
        ->assertNotFound()
        ->assertDontSee('another server');

    // Access is only checked for the tenant, so the widget must not keep a server once the tenant is a different one.
    $overview = livewire(ServerOverview::class, ['server' => $server])
        ->assertSuccessful();

    Filament::setTenant($otherServer);
    $server->update(['name' => 'renamed afterwards']);

    $overview->call('$refresh')
        ->assertNotFound()
        ->assertDontSee('renamed afterwards');
});

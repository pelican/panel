<?php

use App\Exceptions\DisplayException;
use App\Filament\Server\Resources\Allocations\Pages\ListAllocations;
use App\Models\ActivityLog;
use App\Models\Allocation;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel('server');

    config()->set('panel.client_features.allocations.enabled', true);
    config()->set('panel.client_features.allocations.range_start', 30000);
    config()->set('panel.client_features.allocations.range_end', 30100);

    [$user, $this->server] = generateTestAccount();
    $this->server->update(['allocation_limit' => 2]);

    $this->actingAs($user);
    Filament::setTenant($this->server);
});

afterEach(fn () => Filament::setCurrentPanel(null));

it('adds an allocation and logs it once', function () {
    livewire(ListAllocations::class)->callAction(TestAction::make('add_allocation')->table());

    expect($this->server->allocations()->count())->toBe(2)
        ->and(ActivityLog::query()->where('event', 'server:allocation.create')->count())->toBe(1);
});

it('refuses an allocation when another one was added in the meantime', function () {
    $page = livewire(ListAllocations::class);

    onNextTransaction(fn () => Allocation::factory()->create(['node_id' => $this->server->node_id, 'server_id' => $this->server->id]));

    try {
        $page->callAction(TestAction::make('add_allocation')->table());
    } catch (DisplayException $exception) {
        expect($exception->getMessage())->toBe(trans('server/network.limit'));
    }

    // Only the primary one: the other allocation is rolled back along with the refused transaction.
    expect($this->server->allocations()->count())->toBe(1)
        ->and(ActivityLog::query()->where('event', 'server:allocation.create')->count())->toBe(0);
});

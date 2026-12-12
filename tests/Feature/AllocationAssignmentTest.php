<?php

use App\Exceptions\Service\Allocation\PortOutOfRangeException;
use App\Exceptions\Service\Allocation\TooManyPortsInRangeException;
use App\Models\Allocation;
use App\Models\Node;
use App\Services\Allocations\AssignmentService;

it('rejects port ranges over the limit in either direction', function (string $range) {
    $node = Node::factory()->create();

    expect(fn () => app(AssignmentService::class)->handle($node, ['allocation_ip' => '10.0.0.1', 'allocation_ports' => [$range]]))
        ->toThrow(TooManyPortsInRangeException::class)
        ->and(Allocation::query()->where('node_id', $node->id)->count())->toBe(0);
})->with(['1024-65535', '65535-1024']);

it('rejects out of range ports in either direction', function (string $range) {
    $node = Node::factory()->create();

    expect(fn () => app(AssignmentService::class)->handle($node, ['allocation_ip' => '10.0.0.1', 'allocation_ports' => [$range]]))
        ->toThrow(PortOutOfRangeException::class)
        ->and(Allocation::query()->where('node_id', $node->id)->count())->toBe(0);
})->with(['1000-1024', '1024-1000', '65535-66000', '66000-65535']);

it('creates every port of a descending range', function () {
    $node = Node::factory()->create();

    $ids = app(AssignmentService::class)->handle($node, ['allocation_ip' => '10.0.0.1', 'allocation_ports' => ['25567-25565']]);

    expect(Allocation::query()->whereIn('id', $ids)->pluck('port')->sort()->values()->all())->toBe([25565, 25566, 25567]);
});

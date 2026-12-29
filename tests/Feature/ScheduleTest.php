<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;

beforeEach(fn () => app(Kernel::class)->bootstrap());

/** Commands that work on each server's own files or cache, so they run on every server. */
const PER_SERVER_COMMANDS = [
    'p:maintenance:clean-service-backups',
    'schedule-check-heartbeat',
    'health:queue-check-heartbeat',
    'health:check',
];

function isPerServer(Event $event): bool
{
    return collect(PER_SERVER_COMMANDS)->contains(fn (string $command): bool => str_contains($event->command ?? '', $command));
}

it('runs shared scheduled tasks on one server at a time', function () {
    $events = collect(app(Schedule::class)->events())->reject(fn (Event $event): bool => isPerServer($event));

    expect($events)->not->toBeEmpty()
        ->and($events->every(fn (Event $event) => $event->onOneServer))->toBeTrue();
});

it('runs per-server tasks on every server', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => isPerServer($event));

    expect($events)->toHaveCount(count(PER_SERVER_COMMANDS))
        ->and($events->contains(fn (Event $event) => $event->onOneServer))->toBeFalse();
});

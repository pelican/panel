<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;

beforeEach(fn () => app(Kernel::class)->bootstrap());

it('runs scheduled tasks on one server at a time', function () {
    $events = collect(app(Schedule::class)->events())
        ->reject(fn (Event $event) => str_contains($event->command ?? '', 'p:maintenance:clean-service-backups'));

    expect($events)->not->toBeEmpty()
        ->and($events->every(fn (Event $event) => $event->onOneServer))->toBeTrue();
});

it('cleans local service backup files on every server', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event) => str_contains($event->command ?? '', 'p:maintenance:clean-service-backups'));

    expect($event)->not->toBeNull()
        ->and($event->onOneServer)->toBeFalse();
});

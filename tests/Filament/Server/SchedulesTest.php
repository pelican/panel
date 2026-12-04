<?php

use App\Enums\ScheduleFrequency;
use App\Filament\Server\Resources\Schedules\Pages\CreateSchedule;
use App\Filament\Server\Resources\Schedules\Pages\EditSchedule;
use App\Models\Schedule;
use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel('server');

    /** @var User $user */
    /** @var Server $server */
    [$user, $server] = generateTestAccount();
    $user->update(['timezone' => 'UTC']);

    $this->actingAs($user);
    Filament::setTenant($server);

    $this->server = $server;
});

afterEach(fn () => Filament::setCurrentPanel(null));

function scheduleCron(Schedule $schedule): string
{
    return implode(' ', [$schedule->cron_minute, $schedule->cron_hour, $schedule->cron_day_of_month, $schedule->cron_month, $schedule->cron_day_of_week]);
}

it('creates a schedule through each frequency', function (array $form, string $cron) {
    livewire(CreateSchedule::class)
        ->fillForm(['name' => 'Test schedule', ...$form])
        ->call('create')
        ->assertHasNoFormErrors();

    $schedule = Schedule::query()->where('server_id', $this->server->id)->sole();

    expect(scheduleCron($schedule))->toBe($cron)
        ->and($schedule->timezone)->toBe('UTC');
})->with([
    'every few minutes' => [['frequency' => ScheduleFrequency::Minutes, 'interval_minutes' => 15], '*/15 * * * *'],
    'every minute' => [['frequency' => ScheduleFrequency::Minutes, 'interval_minutes' => 1], '* * * * *'],
    'hourly' => [['frequency' => ScheduleFrequency::Hourly, 'interval_hours' => 1, 'at_minute' => 30], '30 * * * *'],
    'every 6 hours' => [['frequency' => ScheduleFrequency::Hourly, 'interval_hours' => 6, 'at_minute' => 0], '0 */6 * * *'],
    'daily' => [['frequency' => ScheduleFrequency::Daily, 'time' => '04:30'], '30 4 * * *'],
    'weekly' => [['frequency' => ScheduleFrequency::Weekly, 'days' => ['0', '6'], 'time' => '03:00'], '0 3 * * 6,0'],
    'monthly' => [['frequency' => ScheduleFrequency::Monthly, 'day_of_month' => 15, 'time' => '12:00'], '0 12 15 * *'],
    'custom' => [['frequency' => ScheduleFrequency::Custom, 'cron_minute' => '0', 'cron_hour' => '9', 'cron_day_of_month' => '*', 'cron_month' => '*', 'cron_day_of_week' => '1-5'], '0 9 * * 1-5'],
]);

it('keeps the default of every 5 minutes for a new schedule', function () {
    livewire(CreateSchedule::class)
        ->assertSchemaStateSet(['frequency' => ScheduleFrequency::Minutes, 'interval_minutes' => 5]);
});

it('opens an existing schedule in the matching frequency', function (string $cron, array $state) {
    [$minute, $hour, $dayOfMonth, $month, $dayOfWeek] = explode(' ', $cron);

    $schedule = Schedule::factory()->create([
        'server_id' => $this->server->id,
        'cron_minute' => $minute,
        'cron_hour' => $hour,
        'cron_day_of_month' => $dayOfMonth,
        'cron_month' => $month,
        'cron_day_of_week' => $dayOfWeek,
    ]);

    livewire(EditSchedule::class, ['record' => $schedule->getRouteKey()])
        ->assertSchemaStateSet($state);
})->with([
    'every 5 minutes' => ['*/5 * * * *', ['frequency' => ScheduleFrequency::Minutes, 'interval_minutes' => 5]],
    'every minute' => ['* * * * *', ['frequency' => ScheduleFrequency::Minutes, 'interval_minutes' => 1]],
    'hourly' => ['15 * * * *', ['frequency' => ScheduleFrequency::Hourly, 'interval_hours' => 1, 'at_minute' => 15]],
    'every 6 hours' => ['0 */6 * * *', ['frequency' => ScheduleFrequency::Hourly, 'interval_hours' => 6, 'at_minute' => 0]],
    'daily' => ['30 4 * * *', ['frequency' => ScheduleFrequency::Daily, 'time' => '04:30']],
    'weekly' => ['0 0 * * 1', ['frequency' => ScheduleFrequency::Weekly, 'days' => ['1'], 'time' => '00:00']],
    'weekly with Sunday as 7' => ['0 6 * * 1,7', ['frequency' => ScheduleFrequency::Weekly, 'days' => ['1', '0'], 'time' => '06:00']],
    'monthly' => ['0 0 1 * *', ['frequency' => ScheduleFrequency::Monthly, 'day_of_month' => 1, 'time' => '00:00']],
    'every 2 days' => ['0 0 */2 * *', ['frequency' => ScheduleFrequency::Custom]],
    'every 3 months' => ['0 0 1 */3 *', ['frequency' => ScheduleFrequency::Custom]],
    'weekdays range' => ['0 9 * * 1-5', ['frequency' => ScheduleFrequency::Weekly, 'days' => ['1', '2', '3', '4', '5'], 'time' => '09:00']],
    'mixed days with Sunday as 7' => ['0 9 * * 5-7', ['frequency' => ScheduleFrequency::Weekly, 'days' => ['5', '6', '0'], 'time' => '09:00']],
    'backwards range' => ['0 9 * * 5-1', ['frequency' => ScheduleFrequency::Custom]],
    'every 6 hours on weekends' => ['0 */6 * * 0,6', ['frequency' => ScheduleFrequency::Custom]],
    'minute list' => ['0,30 * * * *', ['frequency' => ScheduleFrequency::Custom]],
    'uneven minute step' => ['*/45 * * * *', ['frequency' => ScheduleFrequency::Custom, 'cron_minute' => '*/45']],
    'uneven hour step' => ['0 */7 * * *', ['frequency' => ScheduleFrequency::Custom, 'cron_hour' => '*/7']],
    'range ending on Sunday as 0' => ['0 9 * * 5-0', ['frequency' => ScheduleFrequency::Weekly, 'days' => ['5', '6', '0'], 'time' => '09:00']],
    'Sunday to Sunday range is every day' => ['0 9 * * 0-0', ['frequency' => ScheduleFrequency::Weekly, 'days' => ['0', '1', '2', '3', '4', '5', '6'], 'time' => '09:00']],
]);

it('does not change the stored cron when an existing schedule is saved untouched', function (string $cron) {
    [$minute, $hour, $dayOfMonth, $month, $dayOfWeek] = explode(' ', $cron);

    $schedule = Schedule::factory()->create([
        'server_id' => $this->server->id,
        'cron_minute' => $minute,
        'cron_hour' => $hour,
        'cron_day_of_month' => $dayOfMonth,
        'cron_month' => $month,
        'cron_day_of_week' => $dayOfWeek,
    ]);

    livewire(EditSchedule::class, ['record' => $schedule->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(scheduleCron($schedule->refresh()))->toBe($cron);
})->with([
    'custom' => '0 */6 * * 0,6',
    'uneven minute step' => '*/45 * * * *',
    'uneven hour step' => '0 */7 * * *',
    'weekday range' => '0 9 * * 1-5',
]);

it('rewrites the cron when an existing schedule switches frequency', function () {
    $schedule = Schedule::factory()->create([
        'server_id' => $this->server->id,
        'cron_minute' => '*/5',
        'cron_hour' => '*',
        'cron_day_of_month' => '*',
        'cron_month' => '*',
        'cron_day_of_week' => '*',
    ]);

    livewire(EditSchedule::class, ['record' => $schedule->getRouteKey()])
        ->fillForm(['frequency' => ScheduleFrequency::Daily, 'time' => '23:15'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(scheduleCron($schedule->refresh()))->toBe('15 23 * * *');
});

it('carries the current cron into custom mode', function () {
    livewire(CreateSchedule::class)
        ->fillForm(['frequency' => ScheduleFrequency::Weekly, 'days' => ['1', '3'], 'time' => '06:00'])
        ->fillForm(['frequency' => ScheduleFrequency::Custom])
        ->assertSchemaStateSet([
            'cron_minute' => '0',
            'cron_hour' => '6',
            'cron_day_of_month' => '*',
            'cron_month' => '*',
            'cron_day_of_week' => '1,3',
        ]);
});

it('rejects invalid custom cron fields', function (string $field, string $value) {
    livewire(CreateSchedule::class)
        ->fillForm(['name' => 'Test schedule', 'frequency' => 'custom', $field => $value])
        ->call('create')
        ->assertHasFormErrors([$field]);

    expect(Schedule::query()->where('server_id', $this->server->id)->exists())->toBeFalse();
})->with([
    'minute out of range' => ['cron_minute', '60'],
    'hour out of range' => ['cron_hour', '25'],
    'day of month zero' => ['cron_day_of_month', '0'],
    'month out of range' => ['cron_month', '13'],
    'day of week out of range' => ['cron_day_of_week', '8'],
    'not cron syntax' => ['cron_minute', 'every'],
]);

it('rejects invalid friendly fields', function (array $form, string $field) {
    livewire(CreateSchedule::class)
        ->fillForm(['name' => 'Test schedule', ...$form])
        ->call('create')
        ->assertHasFormErrors([$field]);
})->with([
    'zero minutes' => [['frequency' => ScheduleFrequency::Minutes, 'interval_minutes' => 0], 'interval_minutes'],
    'too many hours' => [['frequency' => ScheduleFrequency::Hourly, 'interval_hours' => 24], 'interval_hours'],
    'uneven minutes' => [['frequency' => ScheduleFrequency::Minutes, 'interval_minutes' => 45], 'interval_minutes'],
    'uneven hours' => [['frequency' => ScheduleFrequency::Hourly, 'interval_hours' => 7], 'interval_hours'],
    'no days' => [['frequency' => ScheduleFrequency::Weekly, 'days' => []], 'days'],
]);

it('describes the schedule in plain words', function (array $form, string $summary) {
    livewire(CreateSchedule::class)
        ->fillForm($form)
        ->assertSee($summary);
})->with([
    'minutes' => [['frequency' => ScheduleFrequency::Minutes, 'interval_minutes' => 10], 'Runs every 10 minutes.'],
    'hourly' => [['frequency' => ScheduleFrequency::Hourly, 'interval_hours' => 1, 'at_minute' => 5], 'Runs every hour at minute 5.'],
    'hourly at minute 1' => [['frequency' => ScheduleFrequency::Hourly, 'interval_hours' => 2, 'at_minute' => 1], 'Runs every 2 hours at minute 1.'],
    'never runs' => [['frequency' => ScheduleFrequency::Custom, 'cron_minute' => '0', 'cron_hour' => '0', 'cron_day_of_month' => '31', 'cron_month' => '2'], 'This schedule never runs. Check the fields above.'],
    'every 6 hours on the hour' => [['frequency' => ScheduleFrequency::Hourly, 'interval_hours' => 6, 'at_minute' => 0], 'Runs every 6 hours, on the hour.'],
    'invalid custom' => [['frequency' => ScheduleFrequency::Custom, 'cron_hour' => '25'], 'This schedule is not valid yet. Check the fields above.'],
    'weekly' => [['frequency' => ScheduleFrequency::Weekly, 'days' => ['0', '1'], 'time' => '06:00'], 'Runs every week on Monday, Sunday at 6:00 AM.'],
    'custom' => [['frequency' => ScheduleFrequency::Custom, 'cron_hour' => '*/2'], 'Runs on a custom cron schedule: */5 */2 * * *'],
]);

it('flags an invalid custom cron field as soon as it changes', function () {
    livewire(CreateSchedule::class)
        ->fillForm(['frequency' => ScheduleFrequency::Custom, 'cron_hour' => '25'])
        ->assertHasFormErrors(['cron_hour'])
        ->fillForm(['cron_hour' => '23'])
        ->assertHasNoFormErrors(['cron_hour']);
});

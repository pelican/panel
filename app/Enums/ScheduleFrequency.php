<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The friendly frequencies the schedule form offers on top of the raw cron fields.
 *
 * The cron_* columns stay the source of truth: fromCron() reads a stored expression back
 * into a frequency (or Custom when nothing fits) and toCron() turns the form back into cron.
 */
enum ScheduleFrequency: string implements HasLabel
{
    case Minutes = 'minutes';
    case Hourly = 'hourly';
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Custom = 'custom';

    public function getLabel(): string
    {
        return trans('server/schedule.frequency.' . $this->value);
    }

    /**
     * @return array{frequency: self, interval_minutes: int, interval_hours: int, at_minute: int, time: string, days: list<string>, day_of_month: int}
     */
    public static function fromCron(string $minute, string $hour, string $dayOfMonth, string $month, string $dayOfWeek): array
    {
        $state = [
            'frequency' => self::Custom,
            'interval_minutes' => 5,
            'interval_hours' => 1,
            'at_minute' => 0,
            'time' => '00:00',
            'days' => ['1'],
            'day_of_month' => 1,
        ];

        $minute = trim($minute);
        $hour = trim($hour);
        $dayOfMonth = trim($dayOfMonth);
        $month = trim($month);
        $dayOfWeek = trim($dayOfWeek);

        if ($month !== '*') {
            return $state;
        }

        $isMinute = self::isNumberIn($minute, 0, 59);
        $isHour = self::isNumberIn($hour, 0, 23);
        $everyDay = $dayOfMonth === '*' && $dayOfWeek === '*';

        if ($everyDay && $hour === '*' && ($minute === '*' || self::isStepIn($minute, 1, 59))) {
            return ['frequency' => self::Minutes, 'interval_minutes' => $minute === '*' ? 1 : self::step($minute)] + $state;
        }

        if ($everyDay && $isMinute && ($hour === '*' || self::isStepIn($hour, 1, 23))) {
            return ['frequency' => self::Hourly, 'interval_hours' => $hour === '*' ? 1 : self::step($hour), 'at_minute' => (int) $minute] + $state;
        }

        if (!$isMinute || !$isHour) {
            return $state;
        }

        $time = sprintf('%02d:%02d', $hour, $minute);

        if ($everyDay) {
            return ['frequency' => self::Daily, 'time' => $time] + $state;
        }

        if ($dayOfMonth === '*' && preg_match('/^[0-7](-[0-7])?(,[0-7](-[0-7])?)*$/', $dayOfWeek)) {
            $days = [];

            foreach (explode(',', $dayOfWeek) as $part) {
                [$from, $to] = array_pad(explode('-', $part), 2, $part);

                if ((int) $from > (int) $to) {
                    return $state;
                }

                foreach (range((int) $from, (int) $to) as $day) {
                    $days[] = (string) ($day % 7);
                }
            }

            return ['frequency' => self::Weekly, 'time' => $time, 'days' => array_values(array_unique($days))] + $state;
        }

        if ($dayOfWeek === '*' && self::isNumberIn($dayOfMonth, 1, 31)) {
            return ['frequency' => self::Monthly, 'time' => $time, 'day_of_month' => (int) $dayOfMonth] + $state;
        }

        return $state;
    }

    /**
     * Builds the five cron fields for a friendly frequency. Returns null for Custom,
     * where the cron fields are edited directly.
     *
     * @param  array<string, mixed>  $state
     * @return array{cron_minute: string, cron_hour: string, cron_day_of_month: string, cron_month: string, cron_day_of_week: string}|null
     */
    public function toCron(array $state): ?array
    {
        [$hour, $minute] = array_map('intval', array_pad(explode(':', (string) ($state['time'] ?? '00:00')), 2, 0));

        $cron = match ($this) {
            self::Minutes => [self::every((int) ($state['interval_minutes'] ?? 5)), '*', '*', '*', '*'],
            self::Hourly => [(string) (int) ($state['at_minute'] ?? 0), self::every((int) ($state['interval_hours'] ?? 1)), '*', '*', '*'],
            self::Daily => [(string) $minute, (string) $hour, '*', '*', '*'],
            self::Weekly => [(string) $minute, (string) $hour, '*', '*', self::dayList($state['days'] ?? [])],
            self::Monthly => [(string) $minute, (string) $hour, (string) (int) ($state['day_of_month'] ?? 1), '*', '*'],
            self::Custom => null,
        };

        if ($cron === null) {
            return null;
        }

        return array_combine(['cron_minute', 'cron_hour', 'cron_day_of_month', 'cron_month', 'cron_day_of_week'], $cron);
    }

    private static function every(int $interval): string
    {
        return $interval <= 1 ? '*' : '*/' . $interval;
    }

    /** @param  array<int|string>|mixed  $days */
    private static function dayList(mixed $days): string
    {
        $days = array_unique(array_map('intval', is_array($days) ? $days : []));

        // Monday first, Sunday last, to match the order of the day buttons.
        usort($days, fn (int $a, int $b) => ($a + 6) % 7 <=> ($b + 6) % 7);

        return implode(',', $days);
    }

    private static function isNumberIn(string $value, int $min, int $max): bool
    {
        return ctype_digit($value) && (int) $value >= $min && (int) $value <= $max;
    }

    private static function isStepIn(string $value, int $min, int $max): bool
    {
        return preg_match('/^\*\/(\d+)$/', $value, $matches) === 1 && (int) $matches[1] >= $min && (int) $matches[1] <= $max;
    }

    private static function step(string $value): int
    {
        return (int) substr($value, 2);
    }
}

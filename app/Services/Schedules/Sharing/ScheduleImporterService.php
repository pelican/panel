<?php

namespace App\Services\Schedules\Sharing;

use App\Exceptions\Http\HttpForbiddenException;
use App\Exceptions\Service\InvalidFileUploadException;
use App\Extensions\Tasks\TaskService;
use App\Helpers\Utilities;
use App\Models\Schedule;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Services\Helpers\ExternalUrlFetcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use JsonException;
use Spatie\TemporaryDirectory\TemporaryDirectory;

class ScheduleImporterService
{
    /** The largest schedule file that is downloaded from a link. */
    public const MAX_DOWNLOAD_BYTES = 1024 * 1024;

    /** How many redirects of a link are followed, GitHub's raw links redirect once. */
    public const MAX_REDIRECTS = 3;

    public function __construct(
        protected ConnectionInterface $connection,
        protected TaskService $taskService,
        protected ExternalUrlFetcher $externalUrlFetcher,
    ) {}

    public function fromFile(UploadedFile $file, Server $server, User $user): Schedule
    {
        throw_if($file->getError() !== UPLOAD_ERR_OK, new InvalidFileUploadException('The selected file was not uploaded successfully'));

        try {
            $parsed = json_decode($file->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidFileUploadException('Could not read JSON file: ' . $exception->getMessage());
        }

        return $this->connection->transaction(function () use ($server, $user, $parsed) {
            $minute = Arr::get($parsed, 'cron_minute', '0');
            $hour = Arr::get($parsed, 'cron_hour', '0');
            $dayOfMonth = Arr::get($parsed, 'cron_day_of_month', '*');
            $month = Arr::get($parsed, 'cron_month', '*');
            $dayOfWeek = Arr::get($parsed, 'cron_day_of_week', '*');
            $timezone = Arr::get($parsed, 'timezone') ?? 'UTC';

            $schedule = Schedule::create([
                'server_id' => $server->id,
                'name' => Arr::get($parsed, 'name'),
                'is_active' => Arr::get($parsed, 'is_active'),
                'only_when_online' => Arr::get($parsed, 'only_when_online'),
                'cron_minute' => $minute,
                'cron_hour' => $hour,
                'cron_day_of_month' => $dayOfMonth,
                'cron_month' => $month,
                'cron_day_of_week' => $dayOfWeek,
                'timezone' => $timezone,
                'next_run_at' => Utilities::getScheduleNextRunDate($minute, $hour, $dayOfMonth, $month, $dayOfWeek, $timezone),
            ]);

            foreach (Arr::get($parsed, 'tasks', []) as $task) {
                $action = Arr::get($task, 'action');
                $payload = Arr::get($task, 'payload');
                $taskSchema = is_string($action) ? $this->taskService->get($action) : null;

                throw_unless($taskSchema, new InvalidFileUploadException('Invalid task action provided: ' . json_encode($action)));
                throw_unless(is_string($payload) || is_null($payload), new InvalidFileUploadException('Invalid task payload provided'));
                throw_unless($taskSchema->canCreate($schedule, $user, $payload), new HttpForbiddenException(trans('server/schedule.tasks.no_permission')));

                Task::create([
                    'schedule_id' => $schedule->id,
                    'sequence_id' => Arr::get($task, 'sequence_id'),
                    'action' => $action,
                    'payload' => $payload,
                    'time_offset' => Arr::get($task, 'time_offset'),
                    'continue_on_failure' => Arr::get($task, 'continue_on_failure'),
                ]);
            }

            return $schedule;
        });
    }

    public function fromUrl(string $url, Server $server, User $user): Schedule
    {
        $basename = pathinfo($url, PATHINFO_BASENAME);
        $tmpDir = TemporaryDirectory::make()->deleteWhenDestroyed();
        $tmpPath = $tmpDir->path($basename);

        // Users enter these links, so they may not point at the Panel's own network.
        throw_unless($this->externalUrlFetcher->isPublicUrl($url), new InvalidFileUploadException(trans('server/schedule.import_action.no_local_ip')));

        // One byte past the limit tells a file that is too large from one that fits.
        $fileContents = $this->externalUrlFetcher->fetch($url, self::MAX_DOWNLOAD_BYTES + 1, self::MAX_REDIRECTS, deadline: 5);

        throw_if($fileContents === null || strlen($fileContents) > self::MAX_DOWNLOAD_BYTES, new InvalidFileUploadException(trans('server/schedule.import_action.invalid_url')));

        throw_if(!file_put_contents($tmpPath, $fileContents), new InvalidFileUploadException('Could not write temporary file.'));

        return $this->fromFile(new UploadedFile($tmpPath, $basename, 'application/json'), $server, $user);
    }
}

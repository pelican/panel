<?php

namespace App\Console;

use App\Console\Commands\Egg\CheckEggUpdatesCommand;
use App\Console\Commands\Egg\UpdateEggIndexCommand;
use App\Console\Commands\Maintenance\CleanServiceBackupFilesCommand;
use App\Console\Commands\Maintenance\PruneImagesCommand;
use App\Console\Commands\Maintenance\PruneOrphanedBackupsCommand;
use App\Console\Commands\Schedule\ProcessRunnableCommand;
use App\Console\Commands\Server\AdvanceTransferBatchesCommand;
use App\Models\ActivityLog;
use App\Models\UserSession;
use App\Models\Webhook;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Console\PruneCommand;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Spatie\Health\Commands\DispatchQueueCheckJobsCommand;
use Spatie\Health\Commands\RunHealthChecksCommand;
use Spatie\Health\Commands\ScheduleCheckHeartbeatCommand;

class Kernel extends ConsoleKernel
{
    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');
    }

    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Tasks use onOneServer() so they run once when several app servers share a cache.
        if (config('cache.default') === 'redis') {
            // https://laravel.com/docs/10.x/upgrade#redis-cache-tags
            // This only needs to run when using redis. anything else throws an error.
            $schedule->command('cache:prune-stale-tags')->hourly()->onOneServer();
        }

        // Execute scheduled commands for servers every minute, as if there was a normal cron running.
        $schedule->command(ProcessRunnableCommand::class)->everyMinute()->withoutOverlapping(10)->onOneServer();

        $schedule->command(AdvanceTransferBatchesCommand::class)->everyMinute()->onOneServer();

        // Local files, so this one runs on every app server.
        $schedule->command(CleanServiceBackupFilesCommand::class)->daily();
        $schedule->command(PruneImagesCommand::class)->daily()->onOneServer();

        $schedule->command(CheckEggUpdatesCommand::class)->daily()->onOneServer();
        $schedule->command(UpdateEggIndexCommand::class)->daily()->onOneServer();

        if (config('backups.prune_age')) {
            // Every 30 minutes, run the backup pruning command so that any abandoned backups can be deleted.
            $schedule->command(PruneOrphanedBackupsCommand::class)->everyThirtyMinutes()->onOneServer();
        }

        if (config('activity.prune_days')) {
            $schedule->command(PruneCommand::class, ['--model' => [ActivityLog::class]])->daily()->onOneServer();
        }

        if (config('panel.webhook.prune_days')) {
            $schedule->command(PruneCommand::class, ['--model' => [Webhook::class]])->daily()->onOneServer();
        }

        // Clean up signed-in devices that expired or were inactive for too long.
        $schedule->command(PruneCommand::class, ['--model' => [UserSession::class]])->daily()->onOneServer();

        // Health results and heartbeats live in each server's local cache, so these run everywhere.
        $schedule->command(ScheduleCheckHeartbeatCommand::class)->everyMinute();
        $schedule->command(DispatchQueueCheckJobsCommand::class)->everyMinute();
        $schedule->command(RunHealthChecksCommand::class)->everyFiveMinutes();
    }
}

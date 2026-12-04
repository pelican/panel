<?php

namespace App\Console\Commands\Environment;

use App\Services\Environment\InstallationHealthService;
use App\Traits\Commands\DisplaysHealthResults;
use App\Traits\EnvironmentWriterTrait;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\App;

class AppSettingsCommand extends Command
{
    use DisplaysHealthResults;
    use EnvironmentWriterTrait;

    protected $description = 'Configure basic environment settings for the Panel.';

    protected $signature = 'p:environment:setup
                        {--url= : The URL that this Panel is running on.}';

    /**
     * Configure the application, warning about (but not stopping on) failed preflight checks.
     */
    public function handle(InstallationHealthService $health): int
    {
        $results = $health->systemRequirements();
        $this->displayHealthResults($results);

        if ($health->hasFailures($results)) {
            $this->warn(trans('commands.environment_check.preflight_warning'));
        }

        $path = App::environmentFilePath();
        if (!file_exists($path)) {
            $this->comment('Copying example .env file');

            if (!copy(base_path('.env.example'), $path)) {
                return 1;
            }
        }

        if (!$this->handleAppUrl()) {
            return 1;
        }

        if (!config('app.key')) {
            $this->comment('Generating app key');
            $return = $this->call('key:generate');
            if ($return !== 0) {
                return $return;
            }
        }

        $this->comment('Creating storage link');
        $return = $this->call('storage:link');
        if ($return !== 0) {
            return $return;
        }

        $this->comment('Caching components & icons');
        $return = $this->call('filament:optimize');
        if ($return !== 0) {
            return $return;
        }

        return 0;
    }

    private function handleAppUrl(): bool
    {
        $appUrl = $this->option('url');

        if (blank($appUrl) && $this->input->isInteractive()) {
            $appUrl = $this->ask('Application URL', config('app.url'));
        }

        if (blank($appUrl)) {
            $this->error('Application URL is required.');

            return false;
        }

        $url = is_string($appUrl) ? parse_url($appUrl) : false;
        if (
            !is_array($url)
            || !in_array($url['scheme'] ?? null, ['http', 'https'], true)
            || blank($url['host'] ?? null)
        ) {
            $this->error('Application URL must be a valid HTTP or HTTPS URL.');

            return false;
        }

        try {
            $this->comment('Writing APP_URL to .env file');
            $this->writeToEnvironment(['APP_URL' => $appUrl]);

            return true;
        } catch (Exception $exception) {
            $this->error('Could not write .env file: ' . $exception->getMessage());

            return false;
        }
    }
}

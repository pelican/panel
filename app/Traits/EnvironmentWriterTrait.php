<?php

namespace App\Traits;

use Illuminate\Support\Env;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

trait EnvironmentWriterTrait
{
    /**
     * Whether the panel may change the .env file. It can be turned off on purpose
     * (for setups where .env is managed elsewhere) with PANEL_ENV_READ_ONLY.
     */
    public function environmentIsWritable(): bool
    {
        if (config('panel.env_read_only')) {
            return false;
        }

        return is_writable(App::environmentFilePath());
    }

    /**
     * Update the .env file for the application using the passed in values.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws RuntimeException
     */
    public function writeToEnvironment(array $values = []): void
    {
        if (config('panel.env_read_only')) {
            throw new RuntimeException('The .env file is read only (PANEL_ENV_READ_ONLY is set).');
        }

        Env::writeVariables($values, App::environmentFilePath(), true);
        Artisan::call('config:clear');
    }
}

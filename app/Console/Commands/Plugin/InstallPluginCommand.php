<?php

namespace App\Console\Commands\Plugin;

use App\Enums\PluginStatus;
use App\Models\Plugin;
use App\Services\Helpers\PluginService;
use Exception;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('p:plugin:install {id?}')]
#[Description('Installs a plugin')]
class InstallPluginCommand extends Command
{
    public function handle(PluginService $pluginService): void
    {
        $id = $this->argument('id') ?? $this->choice('Plugin', Plugin::pluck('name', 'id')->toArray());

        $plugin = Plugin::find(str($id)->lower()->toString());

        if (!$plugin) {
            $this->error('Plugin does not exist!');

            return;
        }

        if ($plugin->status !== PluginStatus::NotInstalled) {
            $this->error('Plugin is already installed!');

            return;
        }

        try {
            $pluginService->installPlugin($plugin);

            $this->info('Plugin installed and enabled.');
        } catch (Exception $exception) {
            $this->error('Could not install plugin: ' . $exception->getMessage());
        }
    }
}

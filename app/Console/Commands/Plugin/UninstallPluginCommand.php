<?php

namespace App\Console\Commands\Plugin;

use App\Enums\PluginStatus;
use App\Models\Plugin;
use App\Services\Helpers\PluginService;
use Exception;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('p:plugin:uninstall {id?} {--delete : Delete the plugin files}')]
#[Description('Uninstalls a plugin')]
class UninstallPluginCommand extends Command
{
    public function handle(PluginService $pluginService): void
    {
        $id = $this->argument('id') ?? $this->choice('Plugin', Plugin::pluck('name', 'id')->toArray());

        $plugin = Plugin::find(str($id)->lower()->toString());

        if (!$plugin) {
            $this->error('Plugin does not exist!');

            return;
        }

        if ($plugin->status === PluginStatus::NotInstalled) {
            $this->error('Plugin is not installed!');

            return;
        }

        $deleteFiles = $this->option('delete');
        if ($this->input->isInteractive() && !$deleteFiles) {
            $deleteFiles = $this->confirm('Do you also want to delete the plugin files?');
        }

        try {
            $pluginService->uninstallPlugin($plugin, $deleteFiles);

            $this->info('Plugin uninstalled' . ($deleteFiles ? ' and files deleted' : '') . '.');
        } catch (Exception $exception) {
            $this->error('Could not uninstall plugin: ' . $exception->getMessage());
        }
    }
}

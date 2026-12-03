<?php

namespace App\Console\Commands\Plugin;

use App\Models\Plugin;
use App\Services\Helpers\PluginService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('p:plugin:disable {id?}')]
#[Description('Disables a plugin')]
class DisablePluginCommand extends Command
{
    public function handle(PluginService $pluginService): void
    {
        $id = $this->argument('id') ?? $this->choice('Plugin', Plugin::pluck('name', 'id')->toArray());

        $plugin = Plugin::find(str($id)->lower()->toString());

        if (!$plugin) {
            $this->error('Plugin does not exist!');

            return;
        }

        if (!$plugin->canDisable()) {
            $this->error("Plugin can't be disabled!");

            return;
        }

        $pluginService->disablePlugin($plugin);

        $this->info('Plugin disabled.');
    }
}

<?php

namespace App\Console\Commands\Plugin;

use App\Services\Helpers\PluginService;
use Exception;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('p:plugin:composer')]
#[Description('Makes sure the needed composer packages for all installed plugins are available.')]
class ComposerPluginsCommand extends Command
{
    public function handle(PluginService $pluginService): void
    {
        try {
            $pluginService->manageComposerPackages();
        } catch (Exception $exception) {
            report($exception);

            $this->error($exception->getMessage());
        }
    }
}

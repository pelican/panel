<?php

namespace App\Console\Commands\Plugin;

use App\Models\Plugin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('p:plugin:list')]
#[Description('List all installed plugins')]
class ListPluginsCommand extends Command
{
    public function handle(): void
    {
        $plugins = Plugin::query()->get(['name', 'author', 'status', 'version', 'panels', 'category']);

        if (count($plugins) < 1) {
            $this->warn('No plugins installed');

            return;
        }

        $this->table(['Name', 'Author', 'Status', 'Version', 'Panels', 'Category'], $plugins->toArray());

        $this->output->newLine();
    }
}

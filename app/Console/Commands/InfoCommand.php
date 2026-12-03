<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Displays the application, database, email and backup configurations along with the panel version.')]
#[Signature('p:info')]
class InfoCommand extends Command
{
    public function handle(): void
    {
        $this->call('about');
    }
}

<?php

namespace App\Console\Commands\Egg;

use Exception;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

#[Signature('p:egg:update-index')]
class UpdateEggIndexCommand extends Command
{
    public function handle(): int
    {
        try {
            $data = Http::timeout(5)->connectTimeout(1)->get(config('panel.cdn.egg_index_url'))->throw()->json();
        } catch (Exception $exception) {
            $this->error($exception->getMessage());

            return 1;
        }

        $index = [];
        foreach ($data['nests'] as $nest) {
            $nestName = $nest['nest_type'];

            $this->info("Nest: $nestName");

            $nestEggs = [];
            foreach ($nest['Eggs'] as $egg) {
                $eggName = $egg['egg']['name'];

                $this->comment("Egg: $eggName");

                $nestEggs[$egg['download_url']] = $eggName;
            }
            $index[$nestName] = $nestEggs;

            $this->info('');
        }

        cache()->forever('eggs.index', $index);

        return 0;
    }
}

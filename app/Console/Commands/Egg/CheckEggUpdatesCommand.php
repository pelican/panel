<?php

namespace App\Console\Commands\Egg;

use App\Enums\EggFormat;
use App\Models\Egg;
use App\Services\Eggs\Sharing\EggExporterService;
use App\Services\Eggs\Sharing\EggImporterService;
use Exception;
use Illuminate\Console\Command;
use Symfony\Component\Yaml\Yaml;

class CheckEggUpdatesCommand extends Command
{
    protected $signature = 'p:egg:check-updates';

    public function handle(EggExporterService $exporterService, EggImporterService $importerService): void
    {
        $eggs = Egg::all();
        foreach ($eggs as $egg) {
            try {
                $this->check($egg, $exporterService, $importerService);
            } catch (Exception $exception) {
                $this->error("$egg->name: Error ({$exception->getMessage()})");
            }
        }
    }

    /** @throws Exception */
    private function check(Egg $egg, EggExporterService $exporterService, EggImporterService $importerService): void
    {
        if (is_null($egg->update_url)) {
            $this->comment("$egg->name: Skipping (no update url set)");

            return;
        }

        $extension = strtolower(pathinfo(parse_url($egg->update_url, PHP_URL_PATH), PATHINFO_EXTENSION));

        throw_if(empty($extension), new Exception('Unsupported file format.'));

        $isYaml = in_array($extension, ['yaml', 'yml']);

        $local = $isYaml
            ? Yaml::parse($exporterService->handle($egg->id, EggFormat::YAML))
            : json_decode($exporterService->handle($egg->id, EggFormat::JSON), true);

        // Downloaded the same way as an import, so the link may not point at the Panel's own network.
        $remote = $importerService->download($egg->update_url);
        $remote = $isYaml ? Yaml::parse($remote) : json_decode($remote, true);

        unset($local['exported_at'], $remote['exported_at']);

        $localHash = md5(json_encode($local, JSON_THROW_ON_ERROR));
        $remoteHash = md5(json_encode($remote, JSON_THROW_ON_ERROR));

        $status = $localHash === $remoteHash ? 'Up-to-date' : 'Found update';
        $this->{($localHash === $remoteHash) ? 'info' : 'warn'}("$egg->name: $status");

        cache()->put("eggs.$egg->uuid.update", $localHash !== $remoteHash, now()->addHour());
    }
}

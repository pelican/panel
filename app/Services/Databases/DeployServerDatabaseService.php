<?php

namespace App\Services\Databases;

use App\Exceptions\Service\Database\NoSuitableDatabaseHostException;
use App\Models\Database;
use App\Models\DatabaseHost;
use App\Models\Server;
use Webmozart\Assert\Assert;

readonly class DeployServerDatabaseService
{
    public function __construct(private DatabaseManagementService $managementService) {}

    /**
     * @param  array{database?: string, remote?: string}  $data
     */
    public function handle(Server $server, array $data): Database
    {
        Assert::notEmpty($data['database'] ?? null);
        Assert::notEmpty($data['remote'] ?? null);

        $hosts = DatabaseHost::query()->get();
        throw_if($hosts->isEmpty(), new NoSuitableDatabaseHostException());

        $nodeHosts = $server->node->databaseHosts()->get();
        // TODO: @areyouscared remove allow random feature for database hosts
        throw_if($nodeHosts->isEmpty() && !config('panel.client_features.databases.allow_random'), new NoSuitableDatabaseHostException());

        // Prefer hosts that have not reached their own limit. If every candidate is full, still pass one on so
        // the management service reports the server's own limit first, and the host's limit otherwise.
        $candidates = $nodeHosts->isEmpty() ? $hosts : $nodeHosts;
        $availableHosts = $candidates->reject(fn (DatabaseHost $host): bool => $host->isFull());

        return $this->managementService->create($server, [
            'database_host_id' => ($availableHosts->isEmpty() ? $candidates : $availableHosts)->random()->id,
            'database' => DatabaseManagementService::generateUniqueDatabaseName($data['database'], $server->id),
            'remote' => $data['remote'],
        ]);
    }
}

<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ResolvesServers;
use App\Models\User;
use App\Repositories\Daemon\DaemonServerRepository;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Live state (running, offline...) and resource usage of a server: CPU, memory, disk, network and uptime, next to its limits.')]
class GetServerResources extends Tool
{
    use ResolvesServers;

    protected string $name = 'get_server_resources';

    public function handle(Request $request, Repository $cache, DaemonServerRepository $repository): Response
    {
        $request->validate(['server' => ['required', 'string']]);

        /** @var User $user */
        $user = $request->user();
        $server = $this->resolveServer($request, $user);

        // Same 20 second cache as the client API, so polling assistants do not flood the node.
        $stats = $cache->remember("resources:$server->uuid", Carbon::now()->addSeconds(20), fn () => $repository->setServer($server)->getDetails());

        return Response::json([
            'server' => $server->name,
            'state' => Arr::get($stats, 'state', 'unknown'),
            'cpu_percent' => round((float) Arr::get($stats, 'utilization.cpu_absolute', 0), 2),
            'cpu_limit_percent' => $server->cpu ?: null,
            'memory_mb' => round(Arr::get($stats, 'utilization.memory_bytes', 0) / 1048576, 1),
            'memory_limit_mb' => $server->memory ?: null,
            'disk_mb' => round(Arr::get($stats, 'utilization.disk_bytes', 0) / 1048576, 1),
            'disk_limit_mb' => $server->disk ?: null,
            'network_rx_mb' => round(Arr::get($stats, 'utilization.network.rx_bytes', 0) / 1048576, 2),
            'network_tx_mb' => round(Arr::get($stats, 'utilization.network.tx_bytes', 0) / 1048576, 2),
            'uptime_seconds' => intdiv((int) Arr::get($stats, 'utilization.uptime', 0), 1000),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'server' => $schema->string()->description('Server id from list_servers (short id or uuid).')->required(),
        ];
    }
}

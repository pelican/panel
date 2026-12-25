<?php

namespace App\Mcp\Tools;

use App\Enums\SubuserPermission;
use App\Mcp\Tools\Concerns\ResolvesServers;
use App\Models\Allocation;
use App\Models\User;
use App\Services\Servers\StartupCommandService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Details of one server: status, node, egg, docker image, limits, feature limits, allocations, startup command (with the startup permission) and the permissions the user has on it.')]
class GetServer extends Tool
{
    use ResolvesServers;

    protected string $name = 'get_server';

    public function handle(Request $request, StartupCommandService $startup): Response
    {
        $request->validate(['server' => ['required', 'string']]);

        /** @var User $user */
        $user = $request->user();
        $server = $this->resolveServer($request, $user, anyState: true);
        $server->loadMissing(['node', 'egg', 'allocation', 'allocations']);

        return Response::json($this->serverSummary($server, $user) + [
            'docker_image' => $server->image,
            'feature_limits' => [
                'databases' => $server->database_limit,
                'allocations' => $server->allocation_limit,
                'backups' => $server->backup_limit,
            ],
            'allocations' => $user->can(SubuserPermission::AllocationRead, $server)
                ? $server->allocations->map(fn (Allocation $allocation) => [
                    'address' => $allocation->display_address,
                    'is_primary' => $allocation->id === $server->allocation_id,
                    'notes' => $allocation->notes,
                ])->values()->all()
                : null,
            'startup_command' => $user->can(SubuserPermission::StartupRead, $server) ? $startup->handle($server) : null,
            'your_permissions' => collect(SubuserPermission::cases())
                ->filter(fn (SubuserPermission $permission) => $user->can($permission, $server))
                ->map(fn (SubuserPermission $permission) => $permission->value)
                ->values()
                ->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'server' => $schema->string()->description('Server id from list_servers (short id or uuid).')->required(),
        ];
    }
}

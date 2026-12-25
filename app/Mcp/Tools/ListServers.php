<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ResolvesServers;
use App\Models\Server;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List the servers the user owns or is a subuser of (admins can add the ones they manage), with their short id, status, node, egg, address and limits. The "id" field is the "server" argument of the other tools.')]
class ListServers extends Tool
{
    use ResolvesServers;

    protected string $name = 'list_servers';

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:191'],
            'include_admin' => ['nullable', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();

        // Like the client API: the user's own servers, plus the ones an admin manages when asked.
        $query = !empty($validated['include_admin']) && $user->can('viewAny', Server::class)
            ? $user->accessibleServers()
            : $user->directAccessibleServers();

        if (isset($validated['search']) && $validated['search'] !== '') {
            $search = '%' . str_replace(['%', '_'], ['\%', '\_'], $validated['search']) . '%';
            $query->where(fn (Builder $builder) => $builder->where('servers.name', 'like', $search)
                ->when(config('panel.editable_server_descriptions'), fn (Builder $builder) => $builder->orWhere('servers.description', 'like', $search)));
        }

        /** @var Collection<int, Server> $servers */
        $servers = $query->with(['node', 'egg', 'allocation'])->orderBy('servers.name')->limit(200)->get();

        return Response::json([
            'count' => $servers->count(),
            'servers' => $servers->map(fn (Server $server) => $this->serverSummary($server, $user))->values()->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Optional filter on the name or description.'),
            'include_admin' => $schema->boolean()->description('Admins only: also list the servers you manage but do not own. Default false.'),
        ];
    }
}

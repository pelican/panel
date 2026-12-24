<?php

namespace App\Mcp\Tools\Concerns;

use App\Enums\SubuserPermission;
use App\Models\Server;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;

trait ResolvesServers
{
    /**
     * Finds the server given in the "server" argument (short id or uuid) with the same access
     * rules as the client API: owner, subuser, or an admin allowed to view it. An optional
     * subuser permission is then required on top.
     *
     * @throws AuthorizationException
     */
    protected function resolveServer(Request $request, User $user, ?SubuserPermission $permission = null): Server
    {
        $identifier = trim((string) $request->get('server'));

        /** @var Server|null $server */
        $server = $identifier === '' ? null : Server::query()
            ->where(fn (Builder $query) => $query->where('uuid_short', $identifier)->orWhere('uuid', $identifier))
            ->first();

        $allowed = $server && ($user->id === $server->owner_id
            || $user->can('view', $server)
            || $user->can('update', $server)
            || $server->subusers->contains('user_id', $user->id));

        // Same answer whether the server does not exist or the user cannot see it.
        throw_unless($allowed, new AuthorizationException(trans('exceptions.api.resource_not_found')));

        if ($permission) {
            throw_unless($user->can($permission, $server), new AuthorizationException("You are missing the \"$permission->value\" permission on this server."));
        }

        return $server;
    }

    /**
     * @return array<string, mixed>
     */
    protected function serverSummary(Server $server, User $user): array
    {
        return [
            'id' => $server->uuid_short,
            'uuid' => $server->uuid,
            'name' => $server->name,
            'description' => $server->description ?: null,
            'node' => $server->node->name,
            'egg' => $server->egg->name,
            'status' => $server->status->value ?? 'installed',
            'is_owner' => $server->owner_id === $user->id,
            'address' => $server->allocation?->display_address,
            'limits' => [
                'memory_mb' => $server->memory,
                'swap_mb' => $server->swap,
                'disk_mb' => $server->disk,
                'cpu_percent' => $server->cpu,
            ],
        ];
    }
}

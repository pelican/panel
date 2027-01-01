<?php

namespace App\Services\Users;

use App\Jobs\RevokeSftpAccessJob;
use App\Models\Node;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Disconnects users from websockets and SFTP on nodes where they lose server access they had through a role.
 */
class RoleAccessRevocationService
{
    /** The role permissions that open a console or SFTP session on a server of someone else. */
    private const array PERMISSIONS = ['view server', 'update server'];

    /**
     * The server permissions a user has through their roles, by the id of each node they apply to.
     *
     * @return array<int, string[]>
     */
    public function getAccess(User $user): array
    {
        $permissions = array_values(array_filter(self::PERMISSIONS, fn (string $permission) => $user->can($permission)));

        if ($permissions === []) {
            return [];
        }

        return array_fill_keys($user->accessibleNodes()->whereHas('servers')->pluck('id')->all(), $permissions);
    }

    /**
     * Take this before a change to roles and pass it to revokeLostAccess() after it.
     *
     * @param  iterable<User>  $users
     * @return array<int, array<int, string[]>>
     */
    public function snapshot(iterable $users): array
    {
        $snapshot = [];

        foreach ($users as $user) {
            $snapshot[$user->id] = $this->getAccess($user);
        }

        return array_filter($snapshot);
    }

    /**
     * The same for everyone who has the given role.
     *
     * @return array<int, array<int, string[]>>
     */
    public function snapshotRole(Role $role): array
    {
        return $this->snapshot(User::query()->whereHas('roles', fn (Builder $query) => $query->whereKey($role->id))->with('roles')->get());
    }

    /** @param  array<int, array<int, string[]>>  $snapshot */
    public function revokeLostAccess(array $snapshot): void
    {
        if ($snapshot === []) {
            return;
        }

        // Loaded again, because the models may still hold the old roles and node limits.
        foreach (User::query()->whereKey(array_keys($snapshot))->with('roles')->get() as $user) {
            $access = $this->getAccess($user);

            $lostNodeIds = array_keys(array_filter(
                $snapshot[$user->id],
                fn (array $permissions, int $nodeId) => array_diff($permissions, $access[$nodeId] ?? []) !== [],
                ARRAY_FILTER_USE_BOTH,
            ));

            foreach (Node::query()->whereKey($lostNodeIds)->get() as $node) {
                // Not before the change is saved, or the user could connect again with the old access.
                RevokeSftpAccessJob::dispatch($user->uuid, $node)->afterCommit();
            }
        }
    }
}

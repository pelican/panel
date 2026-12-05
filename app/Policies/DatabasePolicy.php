<?php

namespace App\Policies;

use App\Enums\RolePermissionModels;
use App\Enums\SubuserPermission;
use App\Models\Database;
use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

/**
 * In the server panel (a server tenant) the subuser permissions apply, in the admin
 * panel the admin's role permissions.
 */
class DatabasePolicy
{
    public function before(User $user, string $ability, string|Database $database): ?bool
    {
        // For "viewAny" and "create" the $database param is the class name
        if (is_string($database) || Filament::getTenant()) {
            return null;
        }

        // Node-restricted admins only reach the databases of servers on their nodes.
        return $user->canTarget($database->server->node) ? null : false;
    }

    public function viewAny(User $user): bool
    {
        return $this->check($user, SubuserPermission::DatabaseRead, RolePermissionModels::Database->viewAny());
    }

    public function view(User $user, Model $model): bool
    {
        return $this->check($user, SubuserPermission::DatabaseRead, RolePermissionModels::Database->view());
    }

    public function create(User $user): bool
    {
        return $this->check($user, SubuserPermission::DatabaseCreate, RolePermissionModels::Database->create());
    }

    public function update(User $user, Model $model): bool
    {
        return $this->check($user, SubuserPermission::DatabaseUpdate, RolePermissionModels::Database->update());
    }

    public function delete(User $user, Model $model): bool
    {
        return $this->check($user, SubuserPermission::DatabaseDelete, RolePermissionModels::Database->delete());
    }

    private function check(User $user, SubuserPermission $subuserPermission, string $adminPermission): bool
    {
        /** @var ?Server $server */
        $server = Filament::getTenant();

        return $server ? $user->can($subuserPermission, $server) : $user->can($adminPermission);
    }
}

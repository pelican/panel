<?php

namespace App\Policies;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class RolePolicy
{
    use DefaultAdminPolicies {
        update as defaultUpdate;
        delete as defaultDelete;
    }

    protected string $modelName = 'role';

    public function update(User $user, Model $model): bool
    {
        return $user->canTarget($model) && $this->defaultUpdate($user, $model);
    }

    /**
     * Deleting a role the user holds could lift their own node limit.
     *
     * @param  Role  $model
     */
    public function delete(User $user, Model $model): bool
    {
        return $user->canTarget($model) && !$user->roles->contains($model) && $this->defaultDelete($user, $model);
    }
}

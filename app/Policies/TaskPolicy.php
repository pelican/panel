<?php

namespace App\Policies;

use App\Enums\SubuserPermission;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

/**
 * Tasks have no permissions of their own, they use the permissions of the
 * schedule they belong to, the same way the client API does.
 */
class TaskPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(SubuserPermission::ScheduleRead, Filament::getTenant());
    }

    public function view(User $user, Model $model): bool
    {
        return $user->can(SubuserPermission::ScheduleRead, Filament::getTenant());
    }

    public function create(User $user): bool
    {
        return $user->can(SubuserPermission::ScheduleUpdate, Filament::getTenant());
    }

    public function update(User $user, Model $model): bool
    {
        return $user->can(SubuserPermission::ScheduleUpdate, Filament::getTenant());
    }

    public function delete(User $user, Model $model): bool
    {
        return $user->can(SubuserPermission::ScheduleDelete, Filament::getTenant());
    }

    public function reorder(User $user): bool
    {
        return $user->can(SubuserPermission::ScheduleUpdate, Filament::getTenant());
    }
}

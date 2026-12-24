<?php

namespace App\Policies;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ApiKeyPolicy
{
    use DefaultAdminPolicies {
        view as defaultView;
        update as defaultUpdate;
        delete as defaultDelete;
    }

    protected string $modelName = 'apiKey';

    /**
     * A key carries its owner's access, so admins may only manage the keys of
     * users they can target, never a root admin's.
     */
    private function canTargetOwner(User $user, Model $model): bool
    {
        return $model instanceof ApiKey && $model->user !== null && $user->canTarget($model->user);
    }

    public function view(User $user, Model $model): bool
    {
        return $this->canTargetOwner($user, $model) && $this->defaultView($user, $model);
    }

    public function update(User $user, Model $model): bool
    {
        return $this->canTargetOwner($user, $model) && $this->defaultUpdate($user, $model);
    }

    public function delete(User $user, Model $model): bool
    {
        return $this->canTargetOwner($user, $model) && $this->defaultDelete($user, $model);
    }
}

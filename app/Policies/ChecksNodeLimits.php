<?php

namespace App\Policies;

use App\Contracts\LimitedToNodes;
use App\Models\User;

/**
 * For policies of models implementing LimitedToNodes.
 */
trait ChecksNodeLimits
{
    public function before(User $user, string $ability, string|LimitedToNodes $model): ?bool
    {
        // For "viewAny" and "create" the $model param is the class name
        if (is_string($model)) {
            return null;
        }

        $nodes = $model->linkedNodes();

        // Records whose nodes are all accessible are left to the role's permissions.
        if ($nodes->isNotEmpty() && $nodes->every(fn ($node): bool => $user->canTarget($node))) {
            return null;
        }

        // A record without nodes serves every node (see LimitedToNodes::globalAppliesTo()),
        // and one linked to a node outside a restricted admin's reach serves that node, so
        // only admins without node restrictions may change either.
        if (!$user->isNodeRestricted()) {
            return null;
        }

        // A restricted admin may only view such a record, and only when it may serve one
        // of their nodes.
        $applies = $model::everyRecordAppliesTo($user)
            || ($nodes->isEmpty() && $model::globalAppliesTo($user));

        return $ability === 'view' && $applies ? null : false;
    }
}

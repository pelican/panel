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

        // A record without nodes serves every node (see LimitedToNodes::globalAppliesTo()),
        // including nodes outside a restricted admin's reach, so only admins without node
        // restrictions may change it. A restricted admin may only view it, and only when it
        // serves one of their nodes.
        if ($nodes->isEmpty()) {
            if (!$user->isNodeRestricted()) {
                return null;
            }

            return $ability === 'view' && $model::globalAppliesTo($user) ? null : false;
        }

        foreach ($nodes as $node) {
            if (!$user->canTarget($node)) {
                return false;
            }
        }

        return null;
    }
}

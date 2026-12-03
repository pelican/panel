<?php

namespace App\Policies;

use App\Models\BackupHost;
use App\Models\User;

class BackupHostPolicy
{
    use DefaultAdminPolicies;

    protected string $modelName = 'backupHost';

    public function before(User $user, string $ability, string|BackupHost $backupHost): ?bool
    {
        // For "viewAny" the $backupHost param is the class name
        if (is_string($backupHost)) {
            return null;
        }

        // A backup host without nodes serves every node that has no host of its own,
        // including nodes outside a restricted admin's reach, so only admins without
        // node restrictions may change it. A restricted admin may only view it, and
        // only when it serves one of their nodes.
        if ($backupHost->nodes->isEmpty()) {
            if (!$user->isNodeRestricted()) {
                return null;
            }

            return $ability === 'view' && BackupHost::globalAppliesTo($user) ? null : false;
        }

        foreach ($backupHost->nodes as $node) {
            if (!$user->canTarget($node)) {
                return false;
            }
        }

        return null;
    }
}

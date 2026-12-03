<?php

namespace App\Policies;

class BackupHostPolicy
{
    use ChecksNodeLimits;
    use DefaultAdminPolicies;

    protected string $modelName = 'backupHost';
}

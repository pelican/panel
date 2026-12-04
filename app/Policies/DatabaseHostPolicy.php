<?php

namespace App\Policies;

class DatabaseHostPolicy
{
    use ChecksNodeLimits;
    use DefaultAdminPolicies;

    protected string $modelName = 'databaseHost';
}

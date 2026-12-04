<?php

namespace App\Policies;

class MountPolicy
{
    use ChecksNodeLimits;
    use DefaultAdminPolicies;

    protected string $modelName = 'mount';
}

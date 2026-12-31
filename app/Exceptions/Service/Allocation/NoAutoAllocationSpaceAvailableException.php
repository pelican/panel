<?php

namespace App\Exceptions\Service\Allocation;

use App\Exceptions\DisplayException;

class NoAutoAllocationSpaceAvailableException extends DisplayException
{
    public function __construct()
    {
        parent::__construct(
            'Cannot assign additional allocation: no more space available on node.'
        );
    }
}

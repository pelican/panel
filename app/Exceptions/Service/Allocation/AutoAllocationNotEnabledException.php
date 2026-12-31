<?php

namespace App\Exceptions\Service\Allocation;

use App\Exceptions\DisplayException;

class AutoAllocationNotEnabledException extends DisplayException
{
    public function __construct()
    {
        parent::__construct(
            'Server auto-allocation is not enabled for this instance.'
        );
    }
}

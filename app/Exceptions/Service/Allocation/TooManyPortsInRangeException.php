<?php

namespace App\Exceptions\Service\Allocation;

use App\Exceptions\DisplayException;

class TooManyPortsInRangeException extends DisplayException
{
    public function __construct()
    {
        parent::__construct(trans('exceptions.allocations.too_many_ports'));
    }
}

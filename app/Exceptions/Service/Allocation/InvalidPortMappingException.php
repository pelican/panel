<?php

namespace App\Exceptions\Service\Allocation;

use App\Exceptions\DisplayException;

class InvalidPortMappingException extends DisplayException
{
    public function __construct(mixed $port)
    {
        parent::__construct(trans('exceptions.allocations.invalid_mapping', ['port' => $port]));
    }
}

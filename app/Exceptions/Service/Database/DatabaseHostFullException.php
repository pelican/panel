<?php

namespace App\Exceptions\Service\Database;

use App\Exceptions\DisplayException;

class DatabaseHostFullException extends DisplayException
{
    public function __construct()
    {
        parent::__construct('Operation aborted: creating a new database would put this database host over the defined limit.');
    }
}

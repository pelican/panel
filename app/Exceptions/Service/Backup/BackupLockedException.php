<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\DisplayException;

class BackupLockedException extends DisplayException
{
    public function __construct()
    {
        parent::__construct('Cannot delete a backup that is marked as locked.');
    }
}

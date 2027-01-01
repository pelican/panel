<?php

namespace App\Tests\Traits\Integration;

use Illuminate\Support\Facades\DB;
use Mockery;
use PDOException;

trait RefusesDatabaseHostConnections
{
    /**
     * Fails connections to database hosts right away. A refused connection is only reported
     * instantly on Linux, Windows retries each one for several seconds first.
     */
    protected function refuseDatabaseHostConnections(): void
    {
        // DatabaseHost::buildConnection is the only caller of DB::build, every other method stays real.
        $manager = Mockery::mock(DB::getFacadeRoot());
        $manager->allows('build')->andThrow(new PDOException('SQLSTATE[HY000] [2002] Connection refused'));
        DB::swap($manager);
    }
}

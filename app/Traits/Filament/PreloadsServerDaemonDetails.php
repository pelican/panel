<?php

namespace App\Traits\Filament;

use App\Models\Server;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Collection;

/**
 * For pages listing servers: asks each node once about the visible servers before the rows render.
 */
trait PreloadsServerDaemonDetails
{
    public function getTableRecords(): Collection|Paginator|CursorPaginator
    {
        // The table asks for its records many times per request, one preload covers them all.
        $isFirstLoad = !$this->cachedTableRecords;

        $records = parent::getTableRecords();

        if ($isFirstLoad && $this->shouldPreloadDaemonDetails()) {
            Server::preloadDaemonDetails($records instanceof Collection ? $records : $records->items());
        }

        return $records;
    }

    protected function shouldPreloadDaemonDetails(): bool
    {
        return true;
    }
}

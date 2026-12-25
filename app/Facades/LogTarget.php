<?php

namespace App\Facades;

use App\Services\Activity\ActivityLogTargetableService;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void setVia(?string $via)
 * @method static ?string via()
 */
class LogTarget extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ActivityLogTargetableService::class;
    }
}

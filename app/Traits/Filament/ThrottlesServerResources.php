<?php

namespace App\Traits\Filament;

use App\Enums\ResourceLimit;
use App\Models\Server;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

trait ThrottlesServerResources
{
    /**
     * Applies the same per-server resource throttle the client API uses to an
     * action in the server panel. Both share the same attempts.
     *
     * @throws Halt
     */
    protected static function throttle(ResourceLimit $limit, Server $server): void
    {
        try {
            $limit->hit($server);
        } catch (TooManyRequestsHttpException $exception) {
            Notification::make()
                ->title(trans('filament-actions::notifications.throttled.title'))
                ->body(trans('filament-actions::notifications.throttled.body', ['seconds' => $exception->getHeaders()['Retry-After'] ?? 1]))
                ->danger()
                ->send();

            throw new Halt();
        }
    }
}

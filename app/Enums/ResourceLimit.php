<?php

namespace App\Enums;

use App\Models\Server;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Webmozart\Assert\Assert;

/**
 * A basic resource throttler for individual servers. This is applied in addition
 * to existing rate limits and allows the code to slow down speedy users that might
 * be creating resources a little too quickly for comfort. This throttle generally
 * only applies to creation flows, and not general view/edit/delete flows.
 */
enum ResourceLimit: string
{
    case Websocket = 'websocket';
    case AllocationCreate = 'allocation-create';
    case BackupRestore = 'backup-restore';
    case DatabaseCreate = 'database-create';
    case ScheduleCreate = 'schedule-create';
    case SubuserCreate = 'subuser-create';
    case FilePull = 'file-pull';

    public function throttleKey(): string
    {
        return "api.client:server-resource:{$this->name}";
    }

    /**
     * Returns a middleware that will throttle the specific resource by server. This
     * throttle applies to any user making changes to that resource on the specific
     * server, it is NOT per-user. Users that lack the permission for the resource
     * are the exception, see "boot" below.
     */
    public function middleware(): string
    {
        return ThrottleRequests::using($this->throttleKey());
    }

    /**
     * Throttles the specific resource for the given server when the change is not made
     * through a route using the middleware above, e.g. an action in the server panel.
     * The attempts are shared with the middleware, so the limit stays per-server.
     *
     * @throws TooManyRequestsHttpException
     */
    public function hit(Server $server): void
    {
        $limit = $this->limit();

        // This has to be the same key ThrottleRequests builds for the named limiter.
        $key = md5($this->throttleKey() . $server->uuid);

        throw_if(RateLimiter::tooManyAttempts($key, $limit->maxAttempts), new TooManyRequestsHttpException(RateLimiter::availableIn($key), 'Too Many Attempts.'));

        RateLimiter::hit($key, $limit->decaySeconds);
    }

    public function limit(): Limit
    {
        return match ($this) {
            self::Websocket => Limit::perMinutes(config('http.rate_limit.websocket_period'), config('http.rate_limit.websocket')),
            self::BackupRestore => Limit::perMinutes(config('http.rate_limit.backup_restore_period'), config('http.rate_limit.backup_restore')),
            self::DatabaseCreate => Limit::perMinutes(config('http.rate_limit.database_create_period'), config('http.rate_limit.database_create')),
            self::SubuserCreate => Limit::perMinutes(config('http.rate_limit.subuser_create_period'), config('http.rate_limit.subuser_create')),
            self::FilePull => Limit::perMinutes(config('http.rate_limit.file_pull_period'), config('http.rate_limit.file_pull')),
            default => Limit::perMinutes(config('http.rate_limit.default_period'), config('http.rate_limit.default')),
        };
    }

    /**
     * The permission a user needs on the server to use the resource, this has to
     * match what the request class (or controller) of the throttled route checks.
     */
    public function permission(): SubuserPermission
    {
        return match ($this) {
            self::Websocket => SubuserPermission::WebsocketConnect,
            self::AllocationCreate => SubuserPermission::AllocationCreate,
            self::BackupRestore => SubuserPermission::BackupRestore,
            self::DatabaseCreate => SubuserPermission::DatabaseCreate,
            self::ScheduleCreate => SubuserPermission::ScheduleCreate,
            self::SubuserCreate => SubuserPermission::UserCreate,
            self::FilePull => SubuserPermission::FileCreate,
        };
    }

    public static function boot(): void
    {
        foreach (self::cases() as $case) {
            RateLimiter::for($case->throttleKey(), function (Request $request) use ($case) {
                Assert::isInstanceOf($server = $request->route()->parameter('server'), Server::class);

                // The throttle runs before the request is authorized. A user that is going to be
                // rejected for lacking the permission must not use up the limit that is shared by
                // everyone on the server, so those users are throttled on their own instead.
                $user = $request->user();
                if (!$user?->can($case->permission(), $server)) {
                    return $case->limit()->by($server->uuid . ':' . ($user?->uuid ?: $request->ip()));
                }

                return $case->limit()->by($server->uuid);
            });
        }
    }
}

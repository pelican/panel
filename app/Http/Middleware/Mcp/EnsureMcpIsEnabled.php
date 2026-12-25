<?php

namespace App\Http\Middleware\Mcp;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EnsureMcpIsEnabled
{
    /**
     * The MCP endpoint does not exist until an admin turns it on.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        throw_unless(config('panel.mcp.enabled'), new NotFoundHttpException());

        return $next($request);
    }
}

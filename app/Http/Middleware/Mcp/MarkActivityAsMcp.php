<?php

namespace App\Http\Middleware\Mcp;

use App\Facades\LogTarget;
use Closure;
use Illuminate\Http\Request;

class MarkActivityAsMcp
{
    /**
     * Marks everything logged during the request as done through MCP. Runs before the
     * API key checks, so a key refused because of its allowed IPs is marked too.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        LogTarget::setVia('mcp');

        return $next($request);
    }
}

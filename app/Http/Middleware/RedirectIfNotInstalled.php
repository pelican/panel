<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectIfNotInstalled
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('app.installed')) {
            return $next($request);
        }

        if ($request->routeIs('installer')) {
            return $next($request);
        }

        // Root admins stay in the panel, where a banner tells them about the flag.
        if (user()?->isRootAdmin()) {
            return $next($request);
        }

        return redirect()->route('installer');
    }
}

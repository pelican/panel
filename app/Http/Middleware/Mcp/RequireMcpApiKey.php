<?php

namespace App\Http\Middleware\Mcp;

use App\Facades\LogTarget;
use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class RequireMcpApiKey
{
    /**
     * MCP clients sign in with an account API key. A browser session is not accepted, so
     * a page cannot make an assistant act in the user's name, and application keys are
     * refused because the MCP tools act as the user.
     *
     * Everything logged during the request is marked as done through MCP.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $token = $request->user()?->currentAccessToken();

        throw_unless($token instanceof ApiKey && $token->key_type === ApiKey::TYPE_ACCOUNT, new AccessDeniedHttpException('The MCP endpoint requires an account API key.'));

        LogTarget::setVia('mcp');

        return $next($request);
    }
}

<?php

use App\Http\Middleware\Mcp\EnsureMcpIsEnabled;
use App\Http\Middleware\Mcp\RequireMcpApiKey;
use App\Mcp\Servers\PelicanServer;
use Laravel\Mcp\Facades\Mcp;

// The MCP endpoint for AI assistants. It uses the panel's account API keys and checks the
// user's permissions on every tool call, exactly like the client API.
Mcp::web('/mcp', PelicanServer::class)
    ->middleware([EnsureMcpIsEnabled::class, 'api', RequireMcpApiKey::class, 'throttle:api.mcp'])
    ->name('mcp');

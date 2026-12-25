<?php

use App\Http\Middleware\Mcp\EnsureMcpIsEnabled;
use App\Http\Middleware\Mcp\MarkActivityAsMcp;
use App\Http\Middleware\Mcp\RequireMcpApiKey;
use App\Mcp\Servers\PelicanServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// The MCP endpoint for AI assistants. It uses the panel's account API keys and checks the
// user's permissions on every tool call, exactly like the client API. The group covers the
// GET and DELETE routes laravel/mcp registers next to the POST one.
Route::middleware(EnsureMcpIsEnabled::class)->group(function () {
    Mcp::web('/mcp', PelicanServer::class)
        ->middleware([MarkActivityAsMcp::class, 'api', RequireMcpApiKey::class, 'throttle:api.mcp'])
        ->name('mcp');
});

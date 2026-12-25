<?php

namespace App\Mcp\Tools;

use App\Models\ApiKey;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('The panel account behind this connection: username, email, whether it is an admin, the API key in use and how many servers it can reach.')]
class Whoami extends Tool
{
    protected string $name = 'whoami';

    public function handle(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $key = $user->currentAccessToken();

        return Response::json([
            'username' => $user->username,
            'email' => $user->email,
            'is_admin' => $user->isAdmin(),
            'is_root_admin' => $user->isRootAdmin(),
            'api_key' => $key instanceof ApiKey ? ['identifier' => $key->identifier, 'memo' => $key->memo ?: null, 'expires_at' => $key->expires_at?->toAtomString()] : null,
            'servers' => $user->accessibleServers()->count('servers.id'),
        ]);
    }
}

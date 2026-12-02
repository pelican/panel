<?php

namespace App\Http\Controllers\Api\Application\Nodes;

use App\Http\Controllers\Api\Application\ApplicationApiController;
use App\Http\Requests\Api\Application\Nodes\GetNodeRequest;
use App\Models\Node;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Laravel\Sanctum\TransientToken;

#[Group('Node', weight: 1)]
class NodeConfigurationController extends ApplicationApiController
{
    /**
     * Get node configuration
     *
     * Returns the configuration information for a node. This allows for automated deployments
     * to remote machines so long as an API key is provided to the machine to make the request
     * with, and the node is known.
     *
     * Panel sessions act with the permissions of their roles, and viewing a node doesn't grant
     * its daemon token. Like the view page of the node, they get it masked unless they may
     * update the node. API keys follow their own permissions instead.
     */
    public function __invoke(GetNodeRequest $request, Node $node): JsonResponse
    {
        $user = $request->user();
        $redacted = $user->currentAccessToken() instanceof TransientToken && $user->cannot('update', $node);

        return new JsonResponse($node->getConfiguration($redacted));
    }
}

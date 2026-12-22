<?php

namespace App\Services\Nodes;

use App\Exceptions\Model\DataValidationException;
use App\Models\ApiKey;
use App\Models\Node;
use App\Services\Acl\Api\AdminAcl;
use App\Services\Api\KeyCreationService;
use Illuminate\Http\Request;

class NodeAutoDeployService
{
    /**
     * NodeAutoDeployService constructor.
     */
    public function __construct(
        private readonly KeyCreationService $keyCreationService
    ) {}

    /**
     * Returns a deployment command for a node, using an application API key of the logged-in
     * user that may only read nodes, and creating one if they have none yet.
     *
     * Read on nodes lets a key download every node's configuration with its daemon token, so
     * only users who may grant that permission get a key, and never one owned by someone else.
     *
     * @throws DataValidationException
     */
    public function handle(Request $request, Node $node, ?bool $docker = false): ?string
    {
        $user = $request->user();

        if (!$user || !AdminAcl::canGrant($user, Node::RESOURCE_NAME, AdminAcl::READ)) {
            return null;
        }

        // Only reuse a key that can do nothing but read nodes, since it ends up in a shell command,
        // and that has no IP restrictions, since Wings would be refused if its host is not allowed.
        /** @var ApiKey|null $key */
        $key = ApiKey::query()
            ->where('key_type', ApiKey::TYPE_APPLICATION)
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get()
            ->first(fn (ApiKey $key) => empty($key->allowed_ips) && array_filter($key->permissions) === [Node::RESOURCE_NAME => AdminAcl::READ]);

        if (!$key) {
            $key = $this->keyCreationService->setKeyType(ApiKey::TYPE_APPLICATION)->handle([
                'memo' => 'Automatically generated node deployment key.',
                'user_id' => $user->id,
                'permissions' => [Node::RESOURCE_NAME => AdminAcl::READ],
            ]);
        }

        $token = $key->identifier . $key->token;

        if (!$token) {
            return null;
        }

        return sprintf(
            '%s wings configure --panel-url %s --token %s --node %d%s',
            $docker ? 'docker compose exec -it $(docker ps --filter "name=wings" --format "{{.Names}}")' : 'sudo',
            config('app.url'),
            $token,
            $node->id,
            $request->isSecure() ? '' : ' --allow-insecure'
        );
    }
}

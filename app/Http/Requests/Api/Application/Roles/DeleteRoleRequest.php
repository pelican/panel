<?php

namespace App\Http\Requests\Api\Application\Roles;

use App\Http\Requests\Api\Application\ApplicationApiRequest;
use App\Models\Role;
use App\Services\Acl\Api\AdminAcl;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class DeleteRoleRequest extends ApplicationApiRequest
{
    protected ?string $resource = Role::RESOURCE_NAME;

    protected int $permission = AdminAcl::WRITE;

    protected array $rolePermissions = ['delete'];

    public function authorize(): bool
    {
        if (!parent::authorize()) {
            return false;
        }

        $role = $this->parameter('role', Role::class);
        $user = $this->user();

        // Deleting a role the user holds could lift their own node limit
        throw_unless(
            $user->isRootAdmin() || ($user->canTarget($role) && !$user->roles->contains($role)),
            new AccessDeniedHttpException('You cannot delete your own role or one with more access than you have yourself.')
        );

        return true;
    }
}

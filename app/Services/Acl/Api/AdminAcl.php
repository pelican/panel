<?php

namespace App\Services\Acl\Api;

use App\Enums\RolePermissionModels;
use App\Models\ApiKey;
use App\Models\Database;
use App\Models\DatabaseHost;
use App\Models\Node;
use App\Models\Role;
use App\Models\User;

class AdminAcl
{
    /**
     * The different types of permissions available for API keys. This
     * implements a read/write/none permissions scheme for all endpoints.
     */
    public const NONE = 0;

    public const READ = 1;

    public const WRITE = 2;

    /**
     * API resources whose name differs from the role permission model they map to.
     */
    private const ROLE_PERMISSION_MODELS = [
        Database::RESOURCE_NAME => RolePermissionModels::Database->value,
        DatabaseHost::RESOURCE_NAME => RolePermissionModels::DatabaseHost->value,
    ];

    /**
     * Determine if an API key has permission to perform a specific read/write operation.
     */
    public static function can(int $permission, int $action = self::READ): bool
    {
        if ($permission & $action) {
            return true;
        }

        return false;
    }

    /**
     * Determine if an API Key model has permission to access a given resource
     * at a specific action level.
     */
    public static function check(ApiKey $key, string $resource, int $action = self::READ): bool
    {
        return self::can($key->getPermission($resource), $action);
    }

    /**
     * Determine if a user's role permissions cover a resource at an action level. Reading needs
     * "viewList" and "view", writing needs the given role permissions, by default "update".
     * Prefixes the resource's role model doesn't define are skipped (plugins have no "view").
     *
     * @param  string[]  $writePermissions
     */
    public static function checkRole(User $user, string $resource, int $action = self::READ, array $writePermissions = ['update']): bool
    {
        $prefixes = match ($action) {
            default => [],
            self::READ => ['viewList', 'view'],
            self::WRITE => $writePermissions,
        };

        $model = self::ROLE_PERMISSION_MODELS[$resource] ?? $resource;
        $prefixes = array_intersect($prefixes, Role::getPermissionList()[$model] ?? []);

        return !empty($prefixes) && collect($prefixes)->every(fn (string $prefix): bool => $user->can("$prefix $model"));
    }

    /**
     * Determine if a user's own application API access may reach a resource at an action level.
     * Root admins always may. Users limited to certain nodes never may, since the application
     * API cannot narrow its models and lists down to those nodes.
     *
     * @param  string[]  $writePermissions
     */
    public static function allowsUser(User $user, string $resource, int $action = self::READ, array $writePermissions = ['update']): bool
    {
        if ($user->isRootAdmin()) {
            return true;
        }

        if ($user->isNodeRestricted()) {
            return false;
        }

        return self::checkRole($user, $resource, $action, $writePermissions);
    }

    /**
     * Determine if a user may give an application key the given permission for a resource. A key
     * is checked against its own permissions when it is used, so it must never be created with
     * more than its creator's own access. Write lets a key create, update, delete and, for eggs,
     * import, so granting it needs every one of those role permissions the resource has.
     *
     * Read on nodes also needs "update": it lets a key download a node's configuration with
     * its daemon token, which panel sessions only see when they may update the node.
     */
    public static function canGrant(User $user, string $resource, int $permission): bool
    {
        foreach ([self::READ, self::WRITE] as $action) {
            if (self::can($permission, $action) && !self::allowsUser($user, $resource, $action, ['create', 'update', 'delete', 'import'])) {
                return false;
            }
        }

        if ($resource === Node::RESOURCE_NAME && self::can($permission, self::READ) && !self::allowsUser($user, $resource, self::WRITE)) {
            return false;
        }

        return true;
    }
}

<?php

namespace App\Http\Requests\Api\Application\Roles;

use App\Models\Role;
use Illuminate\Validation\Validator;

class UpdateRoleRequest extends StoreRoleRequest
{
    protected array $rolePermissions = ['update'];

    /**
     * The root admin role is matched by its name, so it can never be renamed.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $role = $this->route()?->parameter('role');

            if ($role instanceof Role && $role->isRootAdmin()) {
                $validator->errors()->add('name', 'The root admin role cannot be updated.');
            }
        });
    }
}

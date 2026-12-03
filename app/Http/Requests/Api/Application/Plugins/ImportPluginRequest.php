<?php

namespace App\Http\Requests\Api\Application\Plugins;

class ImportPluginRequest extends WritePluginRequest
{
    protected array $rolePermissions = ['create'];
}

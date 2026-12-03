<?php

namespace App\Http\Requests\Api\Application\Plugins;

class ImportPluginRequest extends WritePluginRequest
{
    /**
     * An import whose plugin ID already exists replaces that plugin's files and reinstalls it,
     * so importing needs update as well as create.
     */
    protected array $rolePermissions = ['create', 'update'];
}

<?php

namespace App\Http\Requests\Api\Application\Servers;

class DeleteServerRequest extends ServerWriteRequest
{
    protected array $rolePermissions = ['delete'];
}

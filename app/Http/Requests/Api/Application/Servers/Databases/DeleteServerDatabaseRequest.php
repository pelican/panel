<?php

namespace App\Http\Requests\Api\Application\Servers\Databases;

class DeleteServerDatabaseRequest extends ServerDatabaseWriteRequest
{
    protected array $rolePermissions = ['delete'];
}

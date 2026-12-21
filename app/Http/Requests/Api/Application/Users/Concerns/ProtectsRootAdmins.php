<?php

namespace App\Http\Requests\Api\Application\Users\Concerns;

use App\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

trait ProtectsRootAdmins
{
    /**
     * Root admins are never editable through the application API, regardless of who owns the key.
     * Other users are only editable by someone with at least the same access, since changing their
     * email or password takes over the account.
     */
    protected function denyIfTargetIsProtected(): void
    {
        $target = $this->parameter('user', User::class);

        throw_if(
            $target->isRootAdmin(),
            new AccessDeniedHttpException('Root admins cannot be edited via the application API.')
        );

        throw_unless(
            $this->user()->canTarget($target),
            new AccessDeniedHttpException('You cannot edit a user with more access than you have yourself.')
        );
    }
}

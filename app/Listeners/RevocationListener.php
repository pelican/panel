<?php

namespace App\Listeners;

use App\Events\User\Deleting;
use App\Events\User\PasswordChanged;
use App\Jobs\RevokeSftpAccessJob;
use App\Models\Node;
use App\Services\Users\RoleAccessRevocationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class RevocationListener
{
    public function __construct(private readonly RoleAccessRevocationService $roleAccess) {}

    public function handle(Deleting|PasswordChanged $event): void
    {
        $user = $event->user;

        // Look at all of the nodes that a user is associated with, directly or through a role, and trigger a job
        // that disconnects them from websockets and SFTP.
        Node::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('nodes.id', $user->directAccessibleServers()->select('servers.node_id')->distinct())
                ->orWhereIn('nodes.id', array_keys($this->roleAccess->getAccess($user))))
            ->chunk(50, function (Collection $nodes) use ($user) {
                $nodes->each(fn (Node $node) => RevokeSftpAccessJob::dispatch($user->uuid, $node));
            });
    }
}

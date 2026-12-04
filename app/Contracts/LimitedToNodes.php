<?php

namespace App\Contracts;

use App\Models\Node;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * A model that is linked to nodes, and applies to every node when it is linked to none
 * (a "global" record), like backup hosts, database hosts and mounts.
 */
interface LimitedToNodes
{
    /**
     * The nodes the record is linked to, none for a global record.
     *
     * @return Collection<int, Node>
     */
    public function linkedNodes(): Collection;

    /**
     * Whether a global record serves any node the user can access.
     */
    public static function globalAppliesTo(User $user): bool;

    /**
     * Whether any record, whatever nodes it is linked to, may serve the nodes the user
     * can access, so a node-restricted user may view (but not change) every record.
     */
    public static function everyRecordAppliesTo(User $user): bool;
}

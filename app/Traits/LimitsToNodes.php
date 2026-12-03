<?php

namespace App\Traits;

use App\Models\Node;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * For models implementing LimitedToNodes, with a "nodes" relation.
 */
trait LimitsToNodes
{
    /**
     * @return Collection<int, Node>
     */
    public function linkedNodes(): Collection
    {
        return $this->nodes;
    }

    /**
     * A global record serves every node, unless the model says otherwise.
     */
    public static function globalAppliesTo(User $user): bool
    {
        return $user->accessibleNodes()->exists();
    }

    /**
     * Records the user may see, like ChecksNodeLimits. A node-restricted user sees the
     * records whose nodes are all accessible to them, and the global records (without
     * nodes) only when they serve one of the user's nodes.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeAccessibleBy(Builder $query, ?User $user): Builder
    {
        if ($user && !$user->isNodeRestricted()) {
            return $query;
        }

        $nodes = $user ? $user->accessibleNodes()->pluck('id')->all() : [];

        return $query->where(function (Builder $query) use ($user, $nodes) {
            $query->whereHas('nodes')
                ->whereDoesntHave('nodes', fn (Builder $query) => $query->whereNotIn('nodes.id', $nodes));

            if ($user && static::globalAppliesTo($user)) {
                $query->orDoesntHave('nodes');
            }
        });
    }
}

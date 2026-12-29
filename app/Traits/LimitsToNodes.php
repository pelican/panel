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
     * Names of the linked nodes the user may see, plus how many others it is linked to,
     * so a node-restricted user learns a record is shared without learning where.
     *
     * @return array{0: string[], 1: int}
     */
    public function linkedNodeNamesFor(?User $user): array
    {
        $visible = $user?->isNodeRestricted()
            ? $this->nodes->whereIn('id', $user->accessibleNodes()->pluck('id'))
            : $this->nodes;

        return [$visible->pluck('name')->all(), $this->nodes->count() - $visible->count()];
    }

    /**
     * A global record serves every node, unless the model says otherwise.
     */
    public static function globalAppliesTo(User $user): bool
    {
        return $user->accessibleNodes()->exists();
    }

    /**
     * A record linked to nodes only serves those nodes, unless the model says otherwise.
     */
    public static function everyRecordAppliesTo(User $user): bool
    {
        return false;
    }

    /**
     * Records the user may see, like ChecksNodeLimits. A node-restricted user sees the
     * records whose nodes are all accessible to them, and the global records (without
     * nodes) only when they serve one of the user's nodes. When every record may serve
     * the user's nodes, they see all of them.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeAccessibleBy(Builder $query, ?User $user): Builder
    {
        if ($user && (!$user->isNodeRestricted() || static::everyRecordAppliesTo($user))) {
            return $query;
        }

        $nodes = $user ? $user->accessibleNodes()->pluck('id')->all() : [];

        return $query->where(function (Builder $query) use ($user, $nodes): void {
            $query->whereHas('nodes')
                ->whereDoesntHave('nodes', fn (Builder $query) => $query->whereNotIn('nodes.id', $nodes));

            if ($user && static::globalAppliesTo($user)) {
                $query->orDoesntHave('nodes');
            }
        });
    }
}

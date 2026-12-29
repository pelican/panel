<?php

namespace App\Models\Filters;

use App\Enums\SubuserPermission;
use App\Models\Subuser;
use App\Models\User;
use BadMethodCallException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * @template-implements Filter<Model>
 */
class MultiFieldServerFilter implements Filter
{
    /**
     * If we detect that the value matches an IPv4 address we will use a different type of filtering
     * to look at the allocations.
     */
    private const IPV4_REGEX = '/^(?:[0-9]{1,3}\.){3}[0-9]{1,3}(\:\d{1,5})?$/';

    public function __construct(private readonly User $user) {}

    /**
     * A multi-column filter for the servers table that allows you to pass in a single value and
     * search across multiple columns. This allows us to provide a very generic search ability for
     * the frontend.
     *
     * @param  string  $value
     */
    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        throw_if($query->getQuery()->from !== 'servers', new BadMethodCallException('Cannot use the MultiFieldServerFilter against a non-server model.'));

        if (preg_match(self::IPV4_REGEX, $value) || preg_match('/^:\d{1,5}$/', $value)) {
            $query
                // Only select the server values, otherwise you'll end up merging the allocation and
                // server objects together, resulting in incorrect behavior and returned values.
                ->select('servers.*')
                ->join('allocations', 'allocations.server_id', '=', 'servers.id')
                // Without the allocation.read permission only the primary allocation of a server is
                // returned to the user, so the other ones must not be searchable either. This mirrors
                // User::hasPermission(): owner, admin that can update the server or subuser permission.
                ->where(function (Builder $builder): void {
                    $builder->whereColumn('allocations.id', 'servers.allocation_id')
                        ->orWhere('servers.owner_id', $this->user->id)
                        ->orWhereIn('servers.id', Subuser::query()->select('server_id')
                            ->where('user_id', $this->user->id)
                            ->whereJsonContains('permissions', SubuserPermission::AllocationRead->value))
                        ->when($this->user->can('update server'), function (Builder $builder): void {
                            $builder->orWhereIn('servers.node_id', $this->user->accessibleNodes()->pluck('id'));
                        });
                })
                ->where(function (Builder $builder) use ($value): void {
                    $parts = explode(':', $value);

                    $builder->when(
                        !Str::startsWith($value, ':'),
                        // When the string does not start with a ":" it means we're looking for an IP or IP:Port
                        // combo, so use a query to handle that.
                        function (Builder $builder) use ($parts): void {
                            $builder->orWhere('allocations.ip', $parts[0]);
                            if (!is_null($parts[1] ?? null)) {
                                $builder->where('allocations.port', 'LIKE', "{$parts[1]}%");
                            }
                        },
                        // Otherwise, just try to search for that specific port in the allocations.
                        function (Builder $builder) use ($value): void {
                            $builder->orWhere('allocations.port', 'LIKE', substr($value, 1) . '%');
                        }
                    );
                })
                ->groupBy('servers.id');

            return;
        }

        $query
            ->where(function (Builder $builder) use ($value): void {
                $builder->where('servers.uuid', $value)
                    ->orWhere('servers.uuid', 'LIKE', "$value%")
                    ->orWhere('servers.uuid_short', $value)
                    ->orWhere('servers.external_id', $value)
                    ->orWhereRaw('LOWER(servers.name) LIKE ?', ["%$value%"]);
            });
    }
}

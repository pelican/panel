<?php

namespace App\Http\Controllers\Api\Client;

use App\Data\Api\Client\ActivityLogData;
use App\Http\Requests\Api\Client\ClientApiRequest;
use App\Models\Filters\LimitedPartialFilter;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class ActivityLogController extends ClientApiController
{
    /**
     * List activity logs
     *
     * Returns a paginated set of the user's activity logs.
     *
     * @return array<array-key, mixed>
     */
    public function __invoke(ClientApiRequest $request): array
    {
        $query = $request->user()->activity()
            ->visibleEvents()
            ->when(config('activity.hide_admin_activity'), fn (Builder $builder) => $builder->hideAdminActivityOnServers());

        $activity = QueryBuilder::for($query)
            ->allowedFilters(AllowedFilter::custom('event', new LimitedPartialFilter()))
            ->allowedSorts('timestamp')
            ->with('actor')
            ->paginate(min($request->query('per_page', '25'), 100))
            ->appends($request->query());

        return $this->response->collection($activity)
            ->transformWith(ActivityLogData::class)
            ->toArray();
    }
}

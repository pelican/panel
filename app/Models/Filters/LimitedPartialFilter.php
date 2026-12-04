<?php

namespace App\Models\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\QueryBuilder\Filters\FiltersPartial;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @extends FiltersPartial<Model>
 */
class LimitedPartialFilter extends FiltersPartial
{
    /**
     * The maximum amount of values a single request may pass for the filter.
     */
    public const MAX_VALUES = 10;

    /**
     * A partial filter that limits how many values can be passed at once, either comma separated
     * or as an array. Every value becomes its own "LIKE" term that the database has to evaluate
     * for each row, so without a limit a tiny request can keep the database busy for a long time.
     *
     * @throws BadRequestHttpException
     */
    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        throw_if(
            is_array($value) && count($value) > self::MAX_VALUES,
            new BadRequestHttpException(sprintf('The "%s" filter accepts at most %d values.', $property, self::MAX_VALUES))
        );

        parent::__invoke($query, $value, $property);
    }
}

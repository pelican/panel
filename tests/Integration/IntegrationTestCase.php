<?php

namespace App\Tests\Integration;

use App\Data\Api\ApiResource;
use App\Events\ActivityLogged;
use App\Tests\Assertions\AssertsActivityLogged;
use App\Tests\TestCase;
use App\Tests\Traits\Integration\CreatesTestModels;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\WithCachedConfig;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

abstract class IntegrationTestCase extends TestCase
{
    use AssertsActivityLogged;
    use CreatesTestModels;
    use DatabaseTruncation;
    use WithCachedConfig;
    use WithCachedRoutes;

    protected $seed = true;

    protected $defaultHeaders = [
        'Accept' => 'application/json',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake(ActivityLogged::class);
    }

    /**
     * Return an ISO-8601 formatted timestamp to use in the API response.
     */
    protected function formatTimestamp(string $timestamp): string
    {
        return CarbonImmutable::createFromFormat(CarbonInterface::DEFAULT_TO_STRING_FORMAT, $timestamp)
            ->setTimezone(ApiResource::RESPONSE_TIMEZONE)
            ->toAtomString();
    }

    /**
     * The test database is thrown away, so do not wait for every write to reach the disk.
     */
    protected function beforeTruncatingDatabase(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('pragma synchronous = off');
        }
    }

    /**
     * The database connections that should have transactions.
     *
     * @return array
     */
    protected function connectionsToTransact()
    {
        return [DB::getDriverName()];
    }
}

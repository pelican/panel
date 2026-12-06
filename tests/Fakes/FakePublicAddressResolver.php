<?php

namespace App\Tests\Fakes;

use App\Services\Helpers\PublicAddressResolver;

/**
 * Answers host name lookups without DNS, so tests don't depend on the network.
 * Every host name has a public address, except localhost.
 */
class FakePublicAddressResolver extends PublicAddressResolver
{
    public const PUBLIC_ADDRESS = '93.184.215.14';

    /** @var array<string, string[]> */
    public array $records = ['localhost' => ['127.0.0.1']];

    protected function lookup(string $host): array
    {
        return $this->records[strtolower($host)] ?? [self::PUBLIC_ADDRESS];
    }
}

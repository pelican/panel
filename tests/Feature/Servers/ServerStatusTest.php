<?php

use App\Enums\ContainerStatus;
use App\Models\Node;
use App\Models\Server;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

function wingsResponse(Node $node, ?array $body, int $status = 200): Closure
{
    return fn () => Http::response($body, $status, ['User-Agent' => "Pelican Wings/v1.0.0 (id:$node->daemon_token_id)"]);
}

it('returns the state the daemon reports', function () {
    $server = createServerModel();
    Http::fake(["{$server->node->fqdn}*" => wingsResponse($server->node, ['state' => 'running'])]);

    expect($server->retrieveStatus())->toBe(ContainerStatus::Running);
});

it('asks an unreachable node only once for all of its servers', function () {
    $node = Node::factory()->create();
    $servers = collect(range(1, 3))->map(fn () => createServerModel(['node_id' => $node->id]));
    Http::fake(['*' => Http::failedConnection()]);

    foreach ($servers as $server) {
        expect($server->retrieveStatus())->toBe(ContainerStatus::Missing);
    }

    Http::assertSentCount(1);
    expect($node->isUnreachable())->toBeTrue();
});

it('keeps asking other nodes while one is unreachable', function () {
    $down = createServerModel();
    $up = createServerModel();
    Http::fake([
        "{$down->node->fqdn}*" => Http::failedConnection(),
        "{$up->node->fqdn}*" => wingsResponse($up->node, ['state' => 'offline']),
    ]);

    expect($down->retrieveStatus())->toBe(ContainerStatus::Missing)
        ->and($up->retrieveStatus())->toBe(ContainerStatus::Offline);
    Http::assertSentCount(2);
});

it('asks the node again once its backoff ends', function () {
    $server = createServerModel();
    $server->node->markUnreachable();
    Http::fake(["{$server->node->fqdn}*" => wingsResponse($server->node, ['state' => 'running'])]);

    expect($server->retrieveStatus())->toBe(ContainerStatus::Missing);
    Http::assertSentCount(0);

    // The skipped lookup above must not have been cached for this server.
    cache()->forget("nodes.{$server->node->id}.unreachable");

    expect($server->retrieveStatus())->toBe(ContainerStatus::Running);
    Http::assertSentCount(1);
});

it('applies the backoff to resource lookups too', function () {
    $node = Node::factory()->create();
    $servers = collect(range(1, 3))->map(fn () => createServerModel(['node_id' => $node->id]));
    Http::fake(['*' => Http::failedConnection()]);

    foreach ($servers as $server) {
        expect($server->retrieveResources())->toBe([])
            ->and($server->retrieveStatus())->toBe(ContainerStatus::Missing);
    }

    Http::assertSentCount(1);
});

it('returns the utilization the daemon reports', function () {
    $server = createServerModel();
    Http::fake(["{$server->node->fqdn}*" => wingsResponse($server->node, ['state' => 'running', 'utilization' => ['memory_bytes' => 1024]])]);

    expect($server->retrieveResources())->toBe(['memory_bytes' => 1024]);
});

it('does not mark a node unreachable when it only lacks the server', function () {
    $node = Node::factory()->create();
    [$missing, $other] = [createServerModel(['node_id' => $node->id]), createServerModel(['node_id' => $node->id])];
    Http::fake(["$node->fqdn*" => Http::sequence()
        ->pushResponse(Http::response(null, 404, ['User-Agent' => "Pelican Wings/v1.0.0 (id:$node->daemon_token_id)"]))
        ->pushResponse(Http::response(['state' => 'running'], 200, ['User-Agent' => "Pelican Wings/v1.0.0 (id:$node->daemon_token_id)"])),
    ]);

    expect($missing->retrieveStatus())->toBe(ContainerStatus::Missing)
        ->and($node->isUnreachable())->toBeFalse()
        ->and($other->retrieveStatus())->toBe(ContainerStatus::Running);
});

/**
 * @param  iterable<Server>  $servers  the servers the node lists
 * @return list<array<string, mixed>>
 */
function wingsServerList(iterable $servers, string $state = 'running'): array
{
    return collect($servers)->map(fn (Server $server) => [
        'configuration' => ['uuid' => $server->uuid],
        'state' => $state,
        'utilization' => ['memory_bytes' => $server->id],
    ])->values()->all();
}

/** @return Collection<int, Server> */
function serversOnOneNode(int $count): Collection
{
    $node = Node::factory()->create();

    return collect(range(1, $count))->map(fn () => createServerModel(['node_id' => $node->id]));
}

it('preloads the servers of each node with one request', function () {
    [$first, $second] = [serversOnOneNode(2), serversOnOneNode(3)];
    $connectTimeouts = [];

    Http::fake(function (Request $request, array $options) use ($first, $second, &$connectTimeouts) {
        $connectTimeouts[] = $options['connect_timeout'];
        [$servers, $state] = str_contains($request->url(), $first[0]->node->fqdn) ? [$first, 'running'] : [$second->take(2), 'starting'];

        return wingsResponse($servers[0]->node, wingsServerList($servers, $state))();
    });

    Server::preloadDaemonDetails($first->concat($second));

    foreach ($first as $server) {
        expect($server->retrieveStatus())->toBe(ContainerStatus::Running)
            ->and($server->retrieveResources())->toBe(['memory_bytes' => $server->id]);
    }

    expect($second[0]->retrieveStatus())->toBe(ContainerStatus::Starting)
        // The node doesn't list this one.
        ->and($second[2]->retrieveStatus())->toBe(ContainerStatus::Missing)
        ->and($second[2]->retrieveResources())->toBe([])
        ->and($connectTimeouts)->toBe([1, 1]);
    Http::assertSentCount(2);
});

it('does not fetch a whole node for a single server', function () {
    Http::fake();

    Server::preloadDaemonDetails(serversOnOneNode(1));

    Http::assertNothingSent();
});

it('expires preloaded details 15 seconds after they were requested, even if the node was slow', function () {
    $servers = serversOnOneNode(2);
    Http::fake(function () use ($servers) {
        $this->travel(4)->seconds();

        return wingsResponse($servers[0]->node, wingsServerList($servers))();
    });

    Server::preloadDaemonDetails($servers);

    $this->travel(10)->seconds();
    expect(cache()->has("servers.{$servers[0]->uuid}.status"))->toBeTrue();

    $this->travel(2)->seconds();
    expect(cache()->has("servers.{$servers[0]->uuid}.status"))->toBeFalse()
        ->and(cache()->has("servers.{$servers[0]->uuid}.resources"))->toBeFalse();
});

it('does not extend node details by reusing them', function () {
    $servers = serversOnOneNode(4);
    Http::fake(['*' => wingsResponse($servers[0]->node, wingsServerList($servers))]);

    Server::preloadDaemonDetails($servers->take(2));
    $this->travel(14)->seconds();
    Server::preloadDaemonDetails($servers->skip(2));

    expect(cache()->has("servers.{$servers[3]->uuid}.status"))->toBeTrue();
    Http::assertSentCount(1);

    $this->travel(2)->seconds();
    expect(cache()->has("servers.{$servers[3]->uuid}.status"))->toBeFalse();
});

it('does not write preloaded details once they have expired', function () {
    $servers = serversOnOneNode(4);
    Http::fake(['*' => wingsResponse($servers[0]->node, wingsServerList($servers))]);
    Server::preloadDaemonDetails($servers->take(2));
    $this->travel(14)->seconds();
    // The details run out while the first of the two remaining servers is being written.
    Event::listen(function (WritingKey $event) use ($servers) {
        if ($event->key === "servers.{$servers[2]->uuid}.status") {
            $this->travel(1)->seconds();
        }
    });

    Server::preloadDaemonDetails($servers->skip(2));

    expect(cache()->has("servers.{$servers[3]->uuid}.status"))->toBeFalse()
        ->and(cache()->has("servers.{$servers[3]->uuid}.resources"))->toBeFalse();
});

it('does not replace a newer status with preloaded details', function () {
    $servers = serversOnOneNode(2);
    Http::fake(['*' => wingsResponse($servers[0]->node, wingsServerList($servers, 'offline'))]);
    cache()->put("servers.{$servers[0]->uuid}.status", ContainerStatus::Running, now()->addMinute());

    Server::preloadDaemonDetails($servers);

    expect($servers[0]->retrieveStatus())->toBe(ContainerStatus::Running)
        ->and($servers[1]->retrieveStatus())->toBe(ContainerStatus::Offline);
});

it('does not restore a status that was forgotten while the node details were on their way', function () {
    $servers = serversOnOneNode(2);
    Http::fake(function () use ($servers) {
        $servers[0]->forgetStatus();

        return wingsResponse($servers[0]->node, wingsServerList($servers, 'offline'))();
    });

    Server::preloadDaemonDetails($servers);
    // The stale details are cached by now, and must still not be used for this server.
    Server::preloadDaemonDetails($servers);

    expect(cache()->has("servers.{$servers[0]->uuid}.status"))->toBeFalse()
        ->and($servers[1]->retrieveStatus())->toBe(ContainerStatus::Offline);
});

it('does not restore a status that was forgotten just as it was being written', function () {
    $servers = serversOnOneNode(2);
    Http::fake(['*' => wingsResponse($servers[0]->node, wingsServerList($servers, 'offline'))]);
    Event::listen(function (WritingKey $event) use ($servers) {
        if ($event->key === "servers.{$servers[0]->uuid}.status") {
            $servers[0]->forgetStatus();
        }
    });

    Server::preloadDaemonDetails($servers);

    expect(cache()->has("servers.{$servers[0]->uuid}.status"))->toBeFalse()
        ->and(cache()->has("servers.{$servers[1]->uuid}.status"))->toBeTrue();
});

it('preloads fresh node details after a status was forgotten', function () {
    $servers = serversOnOneNode(2);
    Http::fake(['*' => Http::sequence()
        ->pushResponse(wingsResponse($servers[0]->node, wingsServerList($servers, 'offline'))())
        ->pushResponse(wingsResponse($servers[0]->node, wingsServerList($servers, 'starting'))()),
    ]);
    Server::preloadDaemonDetails($servers);

    $servers[0]->forgetStatus();
    $this->travel(1)->seconds();
    Server::preloadDaemonDetails($servers);

    expect($servers[0]->retrieveStatus())->toBe(ContainerStatus::Starting);
    Http::assertSentCount(2);
});

it('marks a node unreachable when it does not answer with a server list', function (mixed $body) {
    $servers = serversOnOneNode(2);
    Http::fake(['*' => wingsResponse($servers[0]->node, $body)]);

    Server::preloadDaemonDetails($servers);

    expect($servers[0]->node->isUnreachable())->toBeTrue()
        ->and($servers[0]->retrieveStatus())->toBe(ContainerStatus::Missing);
    Http::assertSentCount(1);
})->with([
    'a single server' => [['state' => 'running', 'utilization' => []]],
    'no body' => [null],
]);

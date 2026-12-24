<?php

use App\Events\Node\HeartbeatReceived;
use App\Models\Node;
use App\Models\WebhookConfiguration;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->node = Node::factory()->create(['updated_at' => now()->subDay()]);
});

function sendHeartbeat(Node $node, ?string $token = null)
{
    return test()
        ->withHeader('Authorization', "Bearer $node->daemon_token_id." . ($token ?? $node->daemon_token))
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->postJson('/api/remote/heartbeat');
}

it('records when and from where a node last reported in', function () {
    $this->freezeSecond();
    Event::fake([HeartbeatReceived::class]);
    $other = Node::factory()->create();

    sendHeartbeat($this->node)->assertOk()->assertExactJson(['ip' => '203.0.113.9']);

    $fresh = $this->node->fresh();
    expect($fresh->last_heartbeat_at->equalTo(now()))->toBeTrue()
        ->and($fresh->last_heartbeat_ip)->toBe('203.0.113.9')
        ->and($fresh->fqdn)->toBe($this->node->fqdn)
        ->and($fresh->updated_at->equalTo($this->node->updated_at))->toBeTrue()
        ->and($other->fresh()->last_heartbeat_at)->toBeNull();

    Event::assertDispatched(HeartbeatReceived::class, fn ($event) => $event->node->is($this->node));
});

it('sends the address to webhooks', function () {
    $webhook = WebhookConfiguration::factory()->create(['events' => [HeartbeatReceived::class]]);
    Http::preventStrayRequests();
    Http::fake([$webhook->endpoint => Http::response()]);

    sendHeartbeat($this->node)->assertOk();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['data']['ip'] === '203.0.113.9'
        && $request['data']['node']['id'] === $this->node->id
        && !array_key_exists('daemon_token', $request['data']['node']));
});

it('refuses a heartbeat without the token of the node', function () {
    sendHeartbeat($this->node, 'wrong')->assertForbidden();

    expect($this->node->fresh()->last_heartbeat_at)->toBeNull();
});

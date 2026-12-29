<?php

use App\Livewire\NodeClientConnectivity;
use App\Models\Role;

use function Pest\Livewire\livewire;

// The browser decodes entities in attribute values before Alpine compiles x-data, so the
// assertions run against the decoded attribute, which is the JavaScript Alpine evaluates.
function decodedXData(string $html): string
{
    preg_match('/x-data="(.*?)"\s+x-init=/s', $html, $matches);

    expect($matches)->toHaveKey(1);

    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
}

it('encodes the node address as javascript string literals', function (): void {
    [$admin, $server] = generateTestAccount([]);
    $admin->syncRoles(Role::getRootAdmin());

    $node = $server->node;
    $node->forceFill(['fqdn' => "node.example.com'x", 'scheme' => 'https'])->saveQuietly();

    $this->actingAs($admin);

    $js = decodedXData(livewire(NodeClientConnectivity::class, ['node' => $node])->html());

    // A quote reaches the JavaScript as the escape sequence backslash-u-0027.
    $encoded = 'node.example.com' . '\\' . 'u0027x';

    // Both the http check and the websocket check use the address.
    expect($js)
        ->not->toContain("node.example.com'x")
        ->toContain('new WebSocket(')
        ->and(substr_count($js, $encoded))->toBe(2);
});

it('renders the same urls for an ordinary node', function (): void {
    [$admin, $server] = generateTestAccount([]);
    $admin->syncRoles(Role::getRootAdmin());

    $node = $server->node;
    $node->forceFill(['fqdn' => 'node.example.com', 'scheme' => 'https', 'daemon_connect' => 8080])->saveQuietly();

    $this->actingAs($admin);

    $js = decodedXData(livewire(NodeClientConnectivity::class, ['node' => $node])->html());

    expect($js)
        ->toContain("fetch('https:\/\/node.example.com:8080'")
        ->toContain("new WebSocket('wss:\/\/node.example.com:8080\/api\/servers\/{$server->uuid}\/ws')");
});

it('checks reachability with a cors request and treats gateway errors as offline', function (): void {
    [$admin, $server] = generateTestAccount([]);
    $admin->syncRoles(Role::getRootAdmin());

    $this->actingAs($admin);

    $js = decodedXData(livewire(NodeClientConnectivity::class, ['node' => $server->node])->html());

    // A no-cors request is blocked by Cross-Origin-Resource-Policy and hides the status code.
    expect($js)
        ->not->toContain("mode: 'no-cors'")
        ->toContain('[502, 503, 504].includes(response.status)');
});

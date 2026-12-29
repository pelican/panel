<?php

use App\Models\Node;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

it('only keeps a failed system information lookup for a few seconds', function (): void {
    $node = Node::factory()->create();
    $up = false;

    Http::fake(['*/api/system*' => function () use (&$up) {
        if (!$up) {
            throw new ConnectionException('down');
        }

        return Http::response(['architecture' => 'amd64', 'cpu_count' => 1, 'kernel_version' => '1', 'os' => 'linux', 'version' => '1.0.0'], headers: ['User-Agent' => 'Pelican Wings']);
    }]);

    expect($node->systemInformation())->toHaveKey('exception');

    $up = true;

    // Still within the few seconds a failure is kept.
    expect($node->systemInformation())->toHaveKey('exception');

    $this->travel(6)->seconds();

    expect($node->systemInformation())->toMatchArray(['version' => '1.0.0']);
});

it('does not keep a failed lookup longer when it is read again', function (): void {
    $node = Node::factory()->create();
    $up = false;

    Http::fake(['*/api/system*' => function () use (&$up) {
        if (!$up) {
            throw new ConnectionException('down');
        }

        return Http::response(['architecture' => 'amd64', 'cpu_count' => 1, 'kernel_version' => '1', 'os' => 'linux', 'version' => '1.0.0'], headers: ['User-Agent' => 'Pelican Wings']);
    }]);

    expect($node->systemInformation())->toHaveKey('exception');

    $up = true;

    // Reads every few seconds must not keep the failure around.
    $this->travel(3)->seconds();
    expect($node->systemInformation())->toHaveKey('exception');

    $this->travel(3)->seconds();
    expect($node->systemInformation())->toMatchArray(['version' => '1.0.0']);
});

<?php

use App\Helpers\OutboundUrlGuard;
use App\Services\Helpers\ExternalUrlFetcher;
use Illuminate\Support\Facades\Http;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Process\Process;

it('does not fetch links to internal addresses', function (string $url): void {
    Http::fake();
    $fetcher = app(ExternalUrlFetcher::class);

    expect($fetcher->isPublicUrl($url))->toBeFalse()
        ->and($fetcher->fetch($url, 1024, 3))->toBeNull();

    Http::assertNothingSent();
})->with([
    'loopback' => 'http://127.0.0.1/icon.png',
    'private' => 'http://10.0.0.5/schedule.json',
    'private 172' => 'http://172.31.50.30:8983/solr/customers/select;.png',
    'shared (CGNAT)' => 'http://100.64.0.10/schedule.json',
    'benchmarking' => 'http://198.18.0.1/icon.png',
    'link-local' => 'http://169.254.169.254/latest',
    'unspecified' => 'http://0.0.0.0/icon.png',
    'IPv6 loopback' => 'http://[::1]/icon.png',
    'IPv6 unique local' => 'http://[fc00::1]/icon.png',
    'IPv4-mapped private' => 'http://[::ffff:172.31.50.30]/icon.png',
    'IPv4-mapped loopback' => 'http://[::ffff:127.0.0.1]/icon.png',
    'SIIT translated' => 'http://[::ffff:0:ac1f:321e]/icon.png',
    'NAT64 of a private address' => 'http://[64:ff9b::ac1f:321e]/icon.png',
    'local-use NAT64' => 'http://[64:ff9b:1::808:808]/icon.png',
]);

it('does not fetch links that are not http or carry credentials', function (string $url): void {
    Http::fake();
    $fetcher = app(ExternalUrlFetcher::class);

    expect($fetcher->isPublicUrl($url))->toBeFalse()
        ->and($fetcher->fetch($url, 1024))->toBeNull();

    Http::assertNothingSent();
})->with([
    'file' => 'file:///etc/passwd',
    'gopher' => 'gopher://93.184.215.14/x',
    'no host' => 'http:///icon.png',
    'credentials' => 'http://user:pass@93.184.215.14/icon.png',
    'username only' => 'http://user@93.184.215.14/icon.png',
]);

it('accepts public addresses', function (string $url): void {
    expect(app(ExternalUrlFetcher::class)->isPublicUrl($url))->toBeTrue();
})->with([
    'IPv4' => 'https://93.184.215.14/icon.png',
    'IPv6' => 'https://[2606:4700:4700::1111]/icon.png',
    'NAT64 of a public address' => 'http://[64:ff9b::808:808]/icon.png',
]);

it('reads a public link', function (): void {
    Http::fake(['https://93.184.215.14/schedule.json' => Http::response('{"name":"Test"}')]);

    expect(app(ExternalUrlFetcher::class)->fetch('https://93.184.215.14/schedule.json', 1024))->toBe('{"name":"Test"}');
});

it('cuts a download off at the limit', function (): void {
    Http::fake(['*' => Http::response(str_repeat('a', 4096))]);

    expect(app(ExternalUrlFetcher::class)->fetch('https://93.184.215.14/big', 100))->toHaveLength(100);
});

it('does not follow redirects unless asked to', function (): void {
    Http::fake([
        'https://93.184.215.14/*' => Http::response('', 302, ['Location' => 'https://1.1.1.1/icon.png']),
        '*' => Http::response('should not be requested'),
    ]);

    expect(app(ExternalUrlFetcher::class)->fetch('https://93.184.215.14/icon.png', 1024))->toBeNull();

    Http::assertSentCount(1);
});

it('does not follow a redirect to an internal address', function (): void {
    Http::fake([
        'https://93.184.215.14/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1:9123/after-redirect']),
        '*' => Http::response('should not be requested'),
    ]);

    expect(app(ExternalUrlFetcher::class)->fetch('https://93.184.215.14/redirect.json', 1024, 3))->toBeNull();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));
});

it('gives nothing for an error response', function (): void {
    Http::fake(['*' => Http::response('Not Found', 404)]);

    expect(app(ExternalUrlFetcher::class)->fetch('https://93.184.215.14/missing.json', 1024))->toBeNull();
});

describe('a download that breaks off', function (): void {
    beforeEach(function (): void {
        // A server that promises 1000 bytes and sends 10, so cURL fails after the headers.
        $this->serverDir = TemporaryDirectory::make();
        file_put_contents($this->serverDir->path('router.php'), '<?php header("Content-Length: 1000"); echo str_repeat("a", 10); flush(); exit;');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->server = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", $this->serverDir->path('router.php')]);
        $this->server->start();
        $this->url = "http://127.0.0.1:$port/file";

        $deadline = microtime(true) + 5;
        while (!@fsockopen('127.0.0.1', $port) && microtime(true) < $deadline) {
            usleep(50_000);
        }

        // Only this test server is let through, the address checks are tested above.
        $this->app->bind(OutboundUrlGuard::class, fn () => new class extends OutboundUrlGuard
        {
            public function resolve(string $url, array $allowed = []): ?array
            {
                return [];
            }
        });
    });

    afterEach(function (): void {
        $this->server->stop();
        $this->serverDir->delete();
    });

    it('gives nothing for it', function (): void {
        expect(app(ExternalUrlFetcher::class)->fetch($this->url, 1024))->toBeNull();
    });

    it('gives what arrived when the caller can use a partial download', function (): void {
        expect(app(ExternalUrlFetcher::class)->fetch($this->url, 1024, allowPartial: true))->toBe(str_repeat('a', 10));
    });

    it('gives the start of a download it stopped at the limit', function (): void {
        expect(app(ExternalUrlFetcher::class)->fetch($this->url, 5))->toBe('aaaaa');
    });
});

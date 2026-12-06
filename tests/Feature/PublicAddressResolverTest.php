<?php

use App\Services\Helpers\PublicAddressResolver;

it('pins a host name to the address that was checked', function () {
    expect(app(PublicAddressResolver::class)->resolve('https://example.com/hook'))
        ->toBe(['example.com:443:93.184.215.14']);
});

it('needs no pin for a public address', function (string $url) {
    expect(app(PublicAddressResolver::class)->resolve($url))->toBe([]);
})->with([
    'ipv4' => ['http://93.184.215.14/hook'],
    'ipv6' => ['http://[2606:4700::1111]:8080/hook'],
]);

it('refuses links that are not public', function (string $url) {
    expect(app(PublicAddressResolver::class)->resolve($url))->toBeNull();
})->with([
    'loopback' => ['http://127.0.0.1/hook'],
    'ipv6 loopback' => ['http://[::1]/hook'],
    'localhost' => ['http://localhost/hook'],
    'not http' => ['ftp://93.184.215.14/file'],
]);

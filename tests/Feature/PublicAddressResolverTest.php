<?php

use App\Services\Helpers\PublicAddressResolver;
use App\Tests\Fakes\FakePublicAddressResolver;

it('pins a host name to the address that was checked', function () {
    expect(app(PublicAddressResolver::class)->resolve('https://example.com/hook'))
        ->toBe(['example.com:443:93.184.215.14']);
});

it('pins a host name to every address that was checked', function () {
    $resolver = new FakePublicAddressResolver();
    $resolver->records['multi.example'] = ['93.184.215.14', '2606:4700::1111'];

    expect($resolver->resolve('https://multi.example/hook'))
        ->toBe(['multi.example:443:93.184.215.14,[2606:4700::1111]']);
});

it('refuses a host name when any of its addresses is not public', function () {
    $resolver = new FakePublicAddressResolver();
    $resolver->records['mixed.example'] = ['93.184.215.14', '10.0.0.1'];

    expect($resolver->resolve('https://mixed.example/hook'))->toBeNull();
});

it('accepts the scheme in any case', function () {
    expect(app(PublicAddressResolver::class)->resolve('HTTPS://example.com/hook'))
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
    'encoded host' => ['https://%65xample.com/hook'],
    'unicode host' => ['https://exämple.com/hook'],
    'trailing dot' => ['https://example.com./hook'],
    'ipv6 zone' => ['http://[fe80::1%25eth0]/hook'],
]);

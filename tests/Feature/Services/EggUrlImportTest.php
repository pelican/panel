<?php

use App\Exceptions\Service\InvalidFileUploadException;
use App\Models\Egg;
use App\Services\Eggs\Sharing\EggImporterService;
use Illuminate\Support\Facades\Http;

it('imports an egg from a public link, following its redirects', function (): void {
    Http::fake([
        'https://93.184.215.14/pelican/panel/raw/main/egg-bungeecord.yaml' => Http::response('', 302, ['Location' => 'https://1.1.1.1/egg-bungeecord.yaml']),
        'https://1.1.1.1/egg-bungeecord.yaml' => Http::response(file_get_contents(base_path('tests/_fixtures/egg-bungeecord.yaml'))),
    ]);

    $egg = app(EggImporterService::class)->fromUrl('https://93.184.215.14/pelican/panel/raw/main/egg-bungeecord.yaml');

    expect($egg->exists)->toBeTrue()
        ->and($egg->name)->not->toBeEmpty();
});

it('does not import eggs from internal addresses', function (string $url): void {
    Http::fake();

    expect(fn () => app(EggImporterService::class)->fromUrl($url))
        ->toThrow(InvalidFileUploadException::class, trans('admin/egg.import.egg_host_not_allowed'));

    Http::assertNothingSent();
})->with([
    'http://127.0.0.1:9123/egg.json',
    'http://10.0.0.5/egg.yaml',
    'http://100.64.0.10/egg.json',
    'http://[::ffff:127.0.0.1]/egg.json',
]);

it('imports eggs from internal hosts listed in APP_EGG_ALLOWED_HOSTS', function (): void {
    config(['panel.eggs.allowed_hosts' => ['10.0.0.0/8']]);
    Http::fake([
        'http://10.0.0.5/egg-bungeecord.yaml' => Http::response(file_get_contents(base_path('tests/_fixtures/egg-bungeecord.yaml'))),
    ]);

    $egg = app(EggImporterService::class)->fromUrl('http://10.0.0.5/egg-bungeecord.yaml');

    expect($egg->exists)->toBeTrue();

    // Other internal addresses stay refused.
    expect(fn () => app(EggImporterService::class)->fromUrl('http://127.0.0.1:9123/egg.json'))
        ->toThrow(InvalidFileUploadException::class, trans('admin/egg.import.egg_host_not_allowed'));
});

it('does not follow a redirect of an egg link to an internal address', function (): void {
    Http::fake([
        'https://93.184.215.14/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1:9123/egg.json']),
        '*' => Http::response('should not be requested'),
    ]);

    expect(fn () => app(EggImporterService::class)->fromUrl('https://93.184.215.14/egg.json'))
        ->toThrow(InvalidFileUploadException::class, trans('admin/egg.import.invalid_url'));

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));
});

it('does not check internal update links for egg updates', function (): void {
    Http::fake();
    $egg = Egg::factory()->create(['update_url' => 'http://127.0.0.1:9123/egg.json']);

    $this->artisan('p:egg:check-updates')
        ->expectsOutputToContain("$egg->name: Error (" . trans('admin/egg.import.egg_host_not_allowed') . ')')
        ->assertSuccessful();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));
});

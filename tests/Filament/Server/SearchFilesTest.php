<?php

use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Files\Pages\SearchFiles;
use App\Models\File;
use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('server');

    // Every server has a single file, named after the server.
    Http::fake(function (Request $request) {
        if (!preg_match('#/api/servers/([^/]+)/files/search#', $request->url(), $matches)) {
            return Http::response();
        }

        return Http::response([[
            'name' => "config-$matches[1].yml",
            'created' => '2026-01-01T00:00:00Z',
            'modified' => '2026-01-01T00:00:00Z',
            'mode' => '-rw-r--r--',
            'mode_bits' => '644',
            'size' => 1,
            'directory' => false,
            'file' => true,
            'symlink' => false,
            'mime' => 'text/plain',
        ]]);
    });
});

afterEach(fn () => Filament::setCurrentPanel(null));

/** @return string[] */
function searchFileNames(User $user, Server $server): array
{
    // The rows are loaded once per request, when the model boots.
    File::clearBootedModels();
    test()->actingAs($user);
    Filament::setTenant($server);

    return livewire(SearchFiles::class, ['searchTerm' => 'config'])
        ->loadTable()
        ->instance()
        ->getTableRecords()
        ->pluck('name')
        ->all();
}

it('does not show the search results of another server', function (): void {
    [$userA, $serverA] = generateTestAccount([SubuserPermission::FileRead]);
    [$userB, $serverB] = generateTestAccount([SubuserPermission::FileRead]);

    expect(searchFileNames($userA, $serverA))->toBe(["config-$serverA->uuid.yml"])
        ->and(searchFileNames($userB, $serverB))->toBe(["config-$serverB->uuid.yml"]);
});

it('caches a repeated search on the same server', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::FileRead]);

    expect(searchFileNames($user, $server))->toBe(["config-$server->uuid.yml"])
        ->and(searchFileNames($user, $server))->toBe(["config-$server->uuid.yml"]);

    $searches = Http::recorded(fn (Request $request) => str($request->url())->contains("/api/servers/$server->uuid/files/search"));

    expect($searches)->toHaveCount(1);
});

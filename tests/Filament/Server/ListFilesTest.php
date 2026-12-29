<?php

use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Files\Pages\EditFiles;
use App\Filament\Server\Resources\Files\Pages\ListFiles;
use App\Models\File;
use App\Models\Server;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

/**
 * Opens the file manager of a server that contains a single archive, as a subuser with the given permissions.
 *
 * @param  SubuserPermission[]  $permissions
 * @return array{Testable, File, Server}
 */
function listFilesWithArchive(array $permissions): array
{
    [$user, $server] = generateTestAccount($permissions);

    Http::fake(fn (Request $request) => str($request->url())->contains('/files/list-directory') ? Http::response([[
        'name' => 'world.zip',
        'created' => '2026-01-01T00:00:00Z',
        'modified' => '2026-01-01T00:00:00Z',
        'mode' => '-rw-r--r--',
        'mode_bits' => '644',
        'size' => 1,
        'directory' => false,
        'file' => true,
        'symlink' => false,
        'mime' => 'application/zip',
    ]]) : Http::response());

    // The rows are loaded once per request, when the model boots.
    File::clearBootedModels();
    test()->actingAs($user);
    Filament::setTenant($server);

    $page = livewire(ListFiles::class)->loadTable();

    return [$page, $page->instance()->getTableRecords()->first(), $server];
}

it('waits for the deferred table load to list the directory on the node', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::FileRead]);

    Http::fake(fn () => Http::response([]));

    // A listing left over from earlier in the process, as another request or test would leave it.
    File::get($server, '/other')->get();
    File::clearBootedModels();
    $sentBefore = Http::recorded()->count();

    $this->actingAs($user);
    Filament::setTenant($server);

    $page = livewire(ListFiles::class)->assertOk();

    expect(Http::recorded())->toHaveCount($sentBefore);

    $page->loadTable();

    // Only the requests the deferred load sent, not the leftover listing of /other.
    $listed = Http::recorded()->slice($sentBefore)
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => str($request->url())->contains("/api/servers/$server->uuid/files/list-directory"))
        ->map(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['directory'] ?? null;
        });

    expect($listed->values()->all())->toBe(['/']);
});

it('does not let a subuser without file.create unarchive files', function (): void {
    [$page, $archive] = listFilesWithArchive([SubuserPermission::FileRead, SubuserPermission::FileArchive]);

    $page->assertActionHidden(TestAction::make('fm_unarchive')->table($archive));

    Http::assertNotSent(fn (Request $request) => str($request->url())->contains('/files/decompress'));
});

it('lets a subuser with file.create unarchive files', function (): void {
    [$page, $archive, $server] = listFilesWithArchive([SubuserPermission::FileRead, SubuserPermission::FileCreate]);

    $page
        ->assertActionVisible(TestAction::make('fm_unarchive')->table($archive))
        ->callAction(TestAction::make('fm_unarchive')->table($archive));

    Http::assertSent(fn (Request $request) => str($request->url())->endsWith("/api/servers/$server->uuid/files/decompress")
        && $request['file'] === 'world.zip');
});

it('tells the user when the node starts downloading a file from a url', function (): void {
    [$user, $server] = generateTestAccount();

    Http::fake(['*' => Http::response([])]);
    File::clearBootedModels();
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ListFiles::class)
        ->callAction(TestAction::make('uploadURL')->table(), ['url' => 'https://example.com/file.zip'])
        ->assertNotified(trans('server/file.actions.upload.pull_started'));
});

it('shows the error of the node when it refuses to download a file from a url', function (): void {
    [$user, $server] = generateTestAccount();

    Http::fake(fn (Request $request) => str($request->url())->contains('/files/pull')
        ? Http::response(['error' => 'The node may not download from this address.'], 400, ['User-Agent' => "Pelican Wings/v1.0.0 (id:{$server->node->daemon_token_id})"])
        : Http::response([]));
    File::clearBootedModels();
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ListFiles::class)
        ->callAction(TestAction::make('uploadURL')->table(), ['url' => 'https://example.com/file.zip'])
        ->assertNotified(Notification::make()
            ->title(trans('server/file.actions.upload.pull_failed'))
            ->body('The node may not download from this address.')
            ->danger())
        ->assertNoRedirect();

    $this->assertDatabaseMissing('activity_logs', ['event' => 'server:file.pull']);
});

it('names the edited file in the page title', function (): void {
    [$user, $server] = generateTestAccount();

    Http::fake(['*' => Http::response('hello')]);
    $this->actingAs($user);
    Filament::setTenant($server);

    $page = livewire(EditFiles::class, ['path' => 'config/server.properties'])
        ->assertSuccessful();

    expect($page->instance()->getTitle())->toBe('server.properties');
});

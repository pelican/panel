<?php

use App\Filament\Admin\Resources\Eggs\Pages\ListEggs;
use App\Filament\Admin\Resources\Plugins\Pages\ListPlugins;
use App\Filament\Server\Pages\Settings;
use App\Filament\Server\Resources\Schedules\Pages\ListSchedules;
use App\Models\Role;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([])]);

    $this->storedFile = 'stored-' . Str::random(12) . '.txt';
    Storage::disk('local')->put($this->storedFile, 'stored');
});

afterEach(function () {
    Storage::disk('local')->delete($this->storedFile);
    Filament::setCurrentPanel(null);
});

/** Puts a path the field did not upload in its state and returns the link the field gives for it. */
function uploadFieldLinkFor(string $page, TestAction $action, string $field, string $path): ?string
{
    $component = Livewire::test($page)
        ->mountAction($action)
        ->set("mountedActions.0.data.$field", ['file' => $path])
        ->call('callSchemaComponentMethod', "mountedActionSchema0.$field", 'getUploadedFiles');

    return $component->effects['returns'][0]['file']['url'] ?? null;
}

it('does not link server users to stored files they did not upload', function (string $page, TestAction $action, string $field) {
    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setCurrentPanel('server');
    Filament::setTenant($server);

    expect(uploadFieldLinkFor($page, $action, $field, $this->storedFile))->toBeNull();
})->with([
    'icon upload' => [Settings::class, fn () => TestAction::make('upload_icon')->schemaComponent(schema: 'form'), 'icon'],
    'schedule import' => [ListSchedules::class, fn () => TestAction::make('import')->table(), 'files'],
]);

it('does not link admins to stored files they did not upload', function (string $page, TestAction $action, string $field, array $permissions) {
    $role = Role::factory()->create(['name' => 'Limited ' . Str::random(6), 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), $permissions));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    Filament::setCurrentPanel('admin');
    // So the page does not download the egg list.
    cache()->put('eggs.index', ['Example' => ['https://example.com/egg.json' => 'Example']]);

    expect(uploadFieldLinkFor($page, $action, $field, $this->storedFile))->toBeNull();
})->with([
    'egg import' => [ListEggs::class, fn () => TestAction::make('import')->table(), 'files', ['viewList egg', 'import egg']],
    'plugin import' => [ListPlugins::class, fn () => TestAction::make('import_from_file')->table(), 'file', ['viewList plugin', 'create plugin']],
]);

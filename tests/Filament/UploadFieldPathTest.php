<?php

use App\Filament\Admin\Resources\Eggs\Pages\ListEggs;
use App\Filament\Admin\Resources\Plugins\Pages\ListPlugins;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Server\Pages\Settings;
use App\Filament\Server\Resources\Schedules\Pages\ListSchedules;
use App\Models\Role;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([])]);

    $this->storedFile = 'stored-' . Str::random(12) . '.txt';
    Storage::disk('local')->put($this->storedFile, 'stored');
});

afterEach(function (): void {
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

it('does not link server users to stored files they did not upload', function (string $page, TestAction $action, string $field): void {
    [$user, $server] = generateTestAccount();

    $this->actingAs($user);
    Filament::setCurrentPanel('server');
    Filament::setTenant($server);

    expect(uploadFieldLinkFor($page, $action, $field, $this->storedFile))->toBeNull();
})->with([
    'icon upload' => [Settings::class, fn () => TestAction::make('upload_icon')->schemaComponent(schema: 'form'), 'icon'],
    'schedule import' => [ListSchedules::class, fn () => TestAction::make('import')->table(), 'files'],
]);

it('does not link admins to stored files they did not upload', function (string $page, TestAction $action, string $field, array $permissions): void {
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
    'plugin import' => [ListPlugins::class, fn () => TestAction::make('import_from_file')->table(), 'file', ['viewList plugin', 'create plugin', 'update plugin']],
]);

describe('avatars', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        config()->set('panel.filament.uploadable-avatars', true);

        [$this->user] = generateTestAccount();
        $this->user->syncRoles(Role::getRootAdmin());
        $this->actingAs($this->user);

        $this->avatar = "avatars/{$this->user->id}.png";
        Storage::disk('public')->put($this->avatar, UploadedFile::fake()->image('avatar.png')->getContent());
        Storage::disk('public')->put('avatars/other.png', UploadedFile::fake()->image('avatar.png')->getContent());

        $this->avatarPage = function (string $panel) {
            Filament::setCurrentPanel($panel);

            return $panel === 'app'
                ? Livewire::test(EditProfile::class)
                : Livewire::test(EditUser::class, ['record' => $this->user->getKey()]);
        };
    });

    it('shows and keeps the existing avatar', function (string $panel): void {
        $page = ($this->avatarPage)($panel);
        $files = $page->instance()->form->getComponentByStatePath('avatar', withHidden: true)->getUploadedFiles();

        expect(array_values($files)[0]['url'] ?? null)->toContain($this->avatar);

        $page->call('save')->assertHasNoErrors();
        Storage::disk('public')->assertExists($this->avatar);
    })->with(['app', 'admin']);

    it('does not accept the avatar of another user', function (string $panel): void {
        $page = ($this->avatarPage)($panel)->set('data.avatar', ['file' => 'avatars/other.png']);
        $files = $page->instance()->form->getComponentByStatePath('avatar', withHidden: true)->getUploadedFiles();

        expect($files['file'])->toBeNull();

        $page->call('save')->assertHasErrors('data.avatar');
        Storage::disk('public')->assertExists('avatars/other.png');
    })->with(['app', 'admin']);

    it('stores a new avatar under the user id and can save again', function (string $panel): void {
        $new = UploadedFile::fake()->image('new.png', 50, 50);
        $content = $new->getContent();

        ($this->avatarPage)($panel)
            ->set('data.avatar', [$new])
            ->call('save')
            ->assertHasNoErrors()
            ->call('save')
            ->assertHasNoErrors();

        expect(Storage::disk('public')->get($this->avatar))->toBe($content)
            ->and(Storage::disk('public')->files('avatars'))->toHaveCount(2);
    })->with(['app', 'admin']);
});

<?php

use App\Facades\Activity;
use App\Filament\Pages\Auth\EditProfile;
use App\Livewire\UserActivityTable;
use App\Models\ActivityLog;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use App\Models\UserSSHKey;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\ToggleButtons;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
});

it('renders the activity tab when the user has activity logs', function () {
    /** @var User $user */
    $user = User::factory()->create();

    // Prior to the fix the activity repeater's TextEntry closure declared a
    // `$log` parameter that Filament could not inject, throwing a
    // BindingResolutionException while rendering this page. A logged activity
    // is required so the repeater actually renders a row and evaluates the closure.
    Activity::event('user:api-key.create')
        ->actor($user)
        ->subject($user)
        ->property('identifier', 'pacc_test')
        ->log();

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->assertSuccessful();
});

it('hides admin activity on a server from the activity tab when the option is enabled', function (bool $hide) {
    config()->set('activity.hide_admin_activity', $hide);

    /** @var User $user */
    $user = User::factory()->create();
    $server = createServerModel();
    /** @var User $admin */
    $admin = User::factory()->create(['username' => 'hidden-staff']);
    $admin->syncRoles(Role::getRootAdmin());

    Activity::event('server:subuser.create')->actor($server->user)->subject($server, $user)->log();
    Activity::event('server:subuser.update')->actor($admin)->subject($server, $user)->log();

    $this->actingAs($user);

    $page = livewire(EditProfile::class)
        ->assertSuccessful()
        ->assertSee($server->user->username);

    $hide ? $page->assertDontSee('hidden-staff') : $page->assertSee('hidden-staff');
})->with([true, false]);

it('cannot delete another user\'s api key by tampering with the repeater state', function () {
    /** @var User $user */
    $user = User::factory()->create();
    /** @var User $victim */
    $victim = User::factory()->create();
    $ownKey = ApiKey::factory()->create(['user_id' => $user->id, 'key_type' => ApiKey::TYPE_ACCOUNT]);
    $victimKey = ApiKey::factory()->create(['user_id' => $victim->id, 'key_type' => ApiKey::TYPE_ACCOUNT]);

    $this->actingAs($user);

    $component = livewire(EditProfile::class);
    $item = array_key_first($component->get('data.api_keys'));

    $component
        ->set("data.api_keys.$item.id", $victimKey->id)
        ->callFormComponentAction('api_keys', 'delete', arguments: ['item' => $item])
        ->assertSuccessful();

    expect(ApiKey::query()->find($victimKey->id))->not->toBeNull()
        ->and(ApiKey::query()->find($ownKey->id))->not->toBeNull();
});

it('cannot delete another user\'s ssh key by tampering with the repeater state', function () {
    /** @var User $user */
    $user = User::factory()->create();
    /** @var User $victim */
    $victim = User::factory()->create();
    $ownKey = UserSSHKey::factory()->create(['user_id' => $user->id]);
    $victimKey = UserSSHKey::factory()->create(['user_id' => $victim->id]);

    $this->actingAs($user);

    $component = livewire(EditProfile::class);
    $item = array_key_first($component->get('data.ssh_keys'));

    $component
        ->set("data.ssh_keys.$item.id", $victimKey->id)
        ->callFormComponentAction('ssh_keys', 'delete', arguments: ['item' => $item])
        ->assertSuccessful();

    expect(UserSSHKey::query()->find($victimKey->id))->not->toBeNull()
        ->and(UserSSHKey::query()->find($ownKey->id))->not->toBeNull();
});

it('deletes the user\'s own api key', function () {
    /** @var User $user */
    $user = User::factory()->create();
    $key = ApiKey::factory()->create(['user_id' => $user->id, 'key_type' => ApiKey::TYPE_ACCOUNT]);

    $this->actingAs($user);

    $component = livewire(EditProfile::class);
    $item = array_key_first($component->get('data.api_keys'));

    $component
        ->callFormComponentAction('api_keys', 'delete', arguments: ['item' => $item])
        ->assertSuccessful();

    expect(ApiKey::query()->find($key->id))->toBeNull();
});

it('lets a user delete their own account with their current password', function () {
    /** @var User $user */
    $user = User::factory()->create(['password' => bcrypt('secret-password')]);
    $subuserServer = createServerModel();
    $subuserServer->subusers()->create(['user_id' => $user->id, 'permissions' => []]);

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->callAction('delete_account', ['current_password' => 'secret-password'])
        ->assertHasNoActionErrors()
        ->assertRedirect(Filament::getLoginUrl());

    expect(User::query()->find($user->id))->toBeNull();
    $this->assertGuest();
});

it('does not delete the account with a wrong password', function () {
    /** @var User $user */
    $user = User::factory()->create(['password' => bcrypt('secret-password')]);

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->callAction('delete_account', ['current_password' => 'wrong'])
        ->assertHasActionErrors(['current_password']);

    expect(User::query()->find($user->id))->not->toBeNull();
});

it('blocks account deletion while the user owns a server', function () {
    /** @var User $user */
    $user = User::factory()->create();
    createServerModel(['owner_id' => $user->id]);

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->assertActionDisabled('delete_account');
});

it('blocks account deletion for the last root admin', function () {
    /** @var User $user */
    $user = User::factory()->create(['password' => bcrypt('secret-password')]);
    $user->syncRoles(Role::getRootAdmin());

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->assertActionDisabled('delete_account');

    expect(User::query()->find($user->id))->not->toBeNull();
});

it('fills the button style toggle with one of its options and requires every toggle', function () {
    /** @var User $user */
    $user = User::factory()->create();
    $this->actingAs($user);

    $page = livewire(EditProfile::class)->assertSchemaStateSet(['button_style' => true]);

    $toggles = collect($page->instance()->getSchema('form')->getFlatComponents(withHidden: true))
        ->filter(fn ($component) => $component instanceof ToggleButtons && !$component->isDisabled());

    expect($toggles)->not->toBeEmpty()
        ->and($toggles->reject->isRequired()->map->getName()->values()->all())->toBe([]);
});

it('creates an api key from the profile page', function () {
    /** @var User $user */
    $user = User::factory()->create();
    $this->actingAs($user);

    livewire(EditProfile::class)
        ->set('data.description', 'profile key')
        ->set('data.allowed_ips', ['127.0.0.1', '10.0.0.0/8'])
        ->callAction(TestAction::make('exclude_create_api_key')->schemaComponent())
        ->assertHasNoErrors();

    $key = $user->apiKeys()->sole();
    expect($key->memo)->toBe('profile key')
        ->and($key->allowed_ips)->toBe(['127.0.0.1', '10.0.0.0/8']);
});

it('applies the account api key limit on the profile page', function () {
    /** @var User $user */
    $user = User::factory()->create();
    ApiKey::factory()->times(config('panel.api.key_limit'))->create(['user_id' => $user->id, 'key_type' => ApiKey::TYPE_ACCOUNT]);
    $this->actingAs($user);

    livewire(EditProfile::class)
        ->set('data.description', 'one too many')
        ->callAction(TestAction::make('exclude_create_api_key')->schemaComponent())
        ->assertNotified(trans('profile.could_not_create_api_key'));

    expect($user->apiKeys()->count())->toBe(config('panel.api.key_limit'));
});

it('rejects invalid allowed ips on the profile page', function (array $ips, string $error) {
    /** @var User $user */
    $user = User::factory()->create();
    $this->actingAs($user);

    livewire(EditProfile::class)
        ->set('data.description', 'bad ips')
        ->set('data.allowed_ips', $ips)
        ->callAction(TestAction::make('exclude_create_api_key')->schemaComponent())
        ->assertHasErrors([$error]);

    expect($user->apiKeys()->count())->toBe(0);
})->with([
    'not an ip' => [['127.0.0.1', 'not-an-ip'], 'data.allowed_ips.1'],
    'bad prefix' => [['10.0.0.0/99'], 'data.allowed_ips.0'],
    'blank' => [[' '], 'data.allowed_ips.0'],
    'too many' => [array_map(fn ($i) => "127.0.0.$i", range(0, 50)), 'data.allowed_ips'],
]);

it('requires the current password to change the username, email or password', function (array $changes) {
    /** @var User $user */
    $user = User::factory()->create(['password' => bcrypt('secret-password')]);

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->fillForm($changes)
        ->call('save')
        ->assertHasFormErrors(['currentPassword' => 'required']);

    livewire(EditProfile::class)
        ->fillForm([...$changes, 'currentPassword' => 'wrong'])
        ->call('save')
        ->assertHasFormErrors(['currentPassword']);

    expect($user->refresh()->only(array_keys($changes)))->not->toMatchArray($changes)
        ->and(Hash::check('secret-password', $user->password))->toBeTrue();
})->with([
    'username' => [['username' => 'new_username']],
    'email' => [['email' => 'new@example.com']],
    'password' => [['password' => 'new-password', 'passwordConfirmation' => 'new-password']],
]);

it('tells OAuth users how to set a password when the current password is required', function (array $oauth, bool $hintShown) {
    /** @var User $user */
    $user = User::factory()->create(['oauth' => $oauth]);

    $this->actingAs($user);

    $page = livewire(EditProfile::class)
        ->fillForm(['email' => 'new@example.com'])
        ->call('save')
        ->assertHasFormErrors(['currentPassword' => 'The current password field is required.']);

    $hintShown
        ? $page->assertSee(trans('profile.current_password_oauth_help'))
        : $page->assertDontSee(trans('profile.current_password_oauth_help'));
})->with([
    'oauth user' => [['github' => '12345'], true],
    'password user' => [[], false],
]);

it('changes the username, email and password with the current password', function () {
    /** @var User $user */
    $user = User::factory()->create(['password' => bcrypt('secret-password')]);

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->fillForm([
            'username' => 'new_username',
            'email' => 'new@example.com',
            'password' => 'new-password',
            'passwordConfirmation' => 'new-password',
            'currentPassword' => 'secret-password',
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSet('data.currentPassword', null);

    $user->refresh();

    expect($user->username)->toBe('new_username')
        ->and($user->email)->toBe('new@example.com')
        ->and(Hash::check('new-password', $user->password))->toBeTrue();
});

it('saves other profile settings without the current password', function () {
    /** @var User $user */
    $user = User::factory()->create(['password' => bcrypt('secret-password')]);

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->fillForm(['timezone' => 'Europe/Berlin'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->refresh()->timezone)->toBe('Europe/Berlin');
});

it('does not ask externally managed users for a password', function () {
    /** @var User $user */
    $user = User::factory()->create(['is_managed_externally' => true]);

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->fillForm(['email' => 'new@example.com', 'timezone' => 'Europe/Berlin'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->refresh()->timezone)->toBe('Europe/Berlin')
        ->and($user->email)->not->toBe('new@example.com');
});

it('logs username, email and password changes like the client api', function (array $changes, string $event, array $properties) {
    /** @var User $user */
    $user = User::factory()->create(['username' => 'old_username', 'email' => 'old@example.com', 'password' => bcrypt('secret-password')]);

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->fillForm([...$changes, 'currentPassword' => 'secret-password'])
        ->call('save')
        ->assertHasNoFormErrors();

    $logs = ActivityLog::query()->where('event', 'like', 'user:account.%')->get();

    expect($logs)->toHaveCount(1)
        ->and($logs[0]->event)->toBe($event)
        ->and($logs[0]->actor->is($user))->toBeTrue()
        ->and($logs[0]->subjects()->where('subject_type', $user->getMorphClass())->where('subject_id', $user->id)->exists())->toBeTrue()
        ->and($logs[0]->properties->all())->toBe($properties)
        ->and(json_encode($logs[0]->properties))->not->toContain('new-password');
})->with([
    'username' => [['username' => 'new_username'], 'user:account.username-changed', ['old' => 'old_username', 'new' => 'new_username']],
    'email' => [['email' => 'new@example.com'], 'user:account.email-changed', ['old' => 'old@example.com', 'new' => 'new@example.com']],
    'password' => [['password' => 'new-password', 'passwordConfirmation' => 'new-password'], 'user:account.password-changed', []],
]);

it('does not log account changes when only other settings are saved', function () {
    /** @var User $user */
    $user = User::factory()->create();

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->fillForm(['timezone' => 'Europe/Berlin'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(ActivityLog::query()->where('event', 'like', 'user:account.%')->exists())->toBeFalse();
});

it('does not send the ip of another user\'s activity to the profile page', function () {
    /** @var User $user */
    $user = User::factory()->create();
    $server = createServerModel();

    $log = Activity::event('server:subuser.create')->actor($server->user)->subject($server, $user)->property('email', 'state-only@example.com')->log();
    ActivityLog::query()->whereKey($log->id)->update(['ip' => '203.0.113.77']);

    $this->actingAs($user);

    $page = livewire(EditProfile::class)
        ->assertSuccessful()
        ->assertSee($server->user->username)
        ->assertDontSee('203.0.113.77');

    expect($page->html())->not->toContain('203.0.113.77')->not->toContain('state-only@example.com');
});

it('still shows activity ips on the profile page to users who can see them', function () {
    /** @var User $user */
    $user = User::factory()->create();
    $user->syncRoles(Role::getRootAdmin());

    $log = Activity::event('user:api-key.create')->actor($user)->subject($user)->property('identifier', 'pacc_test')->log();
    ActivityLog::query()->whereKey($log->id)->update(['ip' => '203.0.113.77']);

    $this->actingAs($user);

    livewire(EditProfile::class)
        ->assertSuccessful()
        ->assertSee('203.0.113.77')
        ->call('save')
        ->assertHasNoFormErrors();
});

it('pages through the activity on the profile page', function () {
    /** @var User $user */
    $user = User::factory()->create();
    foreach (range(1, 12) as $i) {
        Activity::event('user:api-key.create')->actor($user)->subject($user)->property('identifier', "pacc_$i")->log();
    }
    $audit = Activity::event('audit:user.update')->actor($user)->subject($user)->log();
    $logs = $user->activity()->where('event', 'user:api-key.create')->orderByDesc('timestamp')->orderByDesc('activity_logs.id')->pluck('activity_logs.id');

    $this->actingAs($user);

    livewire(UserActivityTable::class, ['record' => $user])
        ->assertCanSeeTableRecords(ActivityLog::findMany($logs->take(10)))
        ->assertCanNotSeeTableRecords(ActivityLog::findMany([...$logs->skip(10), $audit->id]))
        ->call('nextPage', 'activityPage')
        ->assertCanSeeTableRecords(ActivityLog::findMany($logs->skip(10)));
});

it('does not show another user\'s activity table', function (bool $adminView) {
    $this->actingAs(User::factory()->create());

    livewire(UserActivityTable::class, ['record' => User::factory()->create(), 'adminView' => $adminView])
        ->assertForbidden();
})->with([true, false]);

it('searches and filters the activity on the profile page', function () {
    /** @var User $user */
    $user = User::factory()->create(['username' => 'viewer']);
    /** @var User $other */
    $other = User::factory()->create(['username' => 'somebody']);
    $created = Activity::event('user:api-key.create')->actor($user)->subject($user)->property('identifier', 'pacc_test')->log();
    $deleted = Activity::event('user:ssh-key.delete')->actor($other)->subject($user)->property('fingerprint', 'abc')->log();
    $audit = Activity::event('audit:user.update')->actor($other)->subject($user)->log();
    ActivityLog::query()->whereKey($deleted->id)->update(['ip' => '203.0.113.77']);

    $this->actingAs($user);

    $table = livewire(UserActivityTable::class, ['record' => $user]);

    foreach (['api-key.create' => $created, 'Created new' => $created, 'Removed SSH' => $deleted, 'somebody' => $deleted] as $search => $match) {
        $table->searchTable($search)
            ->assertCanSeeTableRecords([$match])
            ->assertCountTableRecords(1);
    }

    $table->searchTable('203.0.113')->assertCountTableRecords(0)
        ->searchTable('audit')->assertCountTableRecords(0)
        ->searchTable('');

    $table->filterTable('event', ['user:api-key.create'])
        ->assertCanSeeTableRecords([$created])
        ->assertCanNotSeeTableRecords([$deleted, $audit])
        ->resetTableFilters()
        ->filterTable('actor_id', $other->id)
        ->assertCanSeeTableRecords([$deleted])
        ->assertCanNotSeeTableRecords([$created, $audit]);
});

it('searches the values displayed in the activity, but not the hidden ones', function () {
    /** @var User $user */
    $user = User::factory()->create(['username' => 'viewer']);
    $key = Activity::event('user:api-key.delete')->actor($user)->subject($user)->property(['identifier' => 'pacc_test', 'useragent' => 'SecretBrowser'])->log();
    $file = Activity::event('server:file.delete')->actor($user)->subject($user)->property(['directory' => '/', 'files' => ['single.txt']])->log();
    Activity::event('server:file.delete')->actor($user)->subject($user)->property(['directory' => '/', 'files' => ['first.txt', 'second.txt']])->log();
    // Its text does not show an identifier.
    Activity::event('auth:success')->actor($user)->subject($user)->property('identifier', 'hidden-value')->log();

    $this->actingAs($user);

    $table = livewire(UserActivityTable::class, ['record' => $user]);

    foreach (['pacc_test' => $key, 'PACC_TEST' => $key, 'single.txt' => $file] as $search => $match) {
        $table->searchTable($search)
            ->assertCanSeeTableRecords([$match])
            ->assertCountTableRecords(1);
    }

    foreach (['SecretBrowser', 'useragent', 'first.txt', 'second.txt', 'hidden-value'] as $search) {
        $table->searchTable($search)->assertCountTableRecords(0);
    }
});

it('searches the fallback text of activity that is not translated', function () {
    /** @var User $user */
    $user = User::factory()->create(['username' => 'viewer', 'language' => 'xx']);
    $renamed = Activity::event('user:session.rename')->actor($user)->subject($user)->property(['old' => 'Laptop', 'new' => 'Workstation'])->log();
    $created = Activity::event('user:api-key.create')->actor($user)->subject($user)->property('identifier', 'pacc_test')->log();

    // A made up language, as the missing lines of a real one get translated over time.
    app('translator')->addLines(['activity.user.api-key.create' => 'Translated <b>:identifier</b>'], 'xx');
    app()->setLocale('xx');

    $this->actingAs($user);

    $table = livewire(UserActivityTable::class, ['record' => $user]);

    foreach (['Renamed device' => $renamed, 'Workstation' => $renamed, 'Translated' => $created, 'pacc_test' => $created] as $search => $match) {
        $table->searchTable($search)
            ->assertCanSeeTableRecords([$match])
            ->assertCountTableRecords(1);
    }

    // The English text is not displayed for an event that is translated.
    $table->searchTable('Created new')->assertCountTableRecords(0);
});

it('shows users only their own ips in the activity on the profile page', function () {
    /** @var User $user */
    $user = User::factory()->create();
    /** @var User $other */
    $other = User::factory()->create();
    foreach ([[$user, '198.51.100.10'], [$other, '203.0.113.77'], [null, '192.0.2.55']] as [$actor, $ip]) {
        $log = Activity::event('user:api-key.delete')->subject($user)->property('identifier', 'pacc_test')->log();
        ActivityLog::query()->whereKey($log->id)->update(['ip' => $ip, 'actor_id' => $actor?->id, 'actor_type' => $actor?->getMorphClass()]);
    }

    $this->actingAs($user);

    expect(livewire(EditProfile::class)->html())
        ->toContain('198.51.100.10')
        ->not->toContain('203.0.113.77')
        ->not->toContain('192.0.2.55');
});

/** Renders the console font preview for the given, not yet validated, form state. */
function consoleFontPreview(mixed $font, mixed $size): string
{
    test()->actingAs(User::factory()->create());

    $page = livewire(EditProfile::class)
        ->set('data.console_font', $font)
        ->set('data.console_font_size', $size)
        ->assertSuccessful();

    preg_match('/<style>(?:(?!<style>).)*\.preview-text.*?pterodactyl/s', $page->html(), $matches);

    return $matches[0] ?? throw new Exception('The font preview was not rendered.');
}

it('does not put unvalidated font settings in the font preview', function (mixed $font, mixed $size) {
    Storage::fake('public');

    expect(consoleFontPreview($font, $size))
        ->toContain('font-family: monospace, monospace;')
        ->toMatch('/font-size: \d+px;/')
        ->not->toContain('injected', '@font-face');
})->with([
    'font' => ['x;}</style><b>injected</b>', 14],
    'size' => ['monospace', '1px;}</style><b>injected</b>'],
    'arrays' => [['injected'], ['injected']],
]);

it('encodes the file name of an existing font in the font preview', function () {
    Storage::fake('public');
    $name = "a');}injected b";
    Storage::disk('public')->put("fonts/$name.ttf", 'font');

    expect(consoleFontPreview($name, 20))
        ->toContain('storage/fonts/' . rawurlencode($name) . '.ttf', 'font-family: console-font-preview, monospace;', 'font-size: 20px;')
        ->not->toContain($name);
});

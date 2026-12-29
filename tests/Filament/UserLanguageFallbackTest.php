<?php

use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Pages\Auth\EditProfile;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;

use function Pest\Livewire\livewire;

// A language that was valid when saved, but whose plugin has since been removed.
function userWithUnavailableLanguage(): User
{
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['language' => 'pirate']);

    return $user->fresh();
}

it('reads an unavailable language as the default locale', function (): void {
    expect(userWithUnavailableLanguage()->language)->toBe(config('app.locale'));
});

it('keeps an available language', function (): void {
    $user = User::factory()->create(['language' => 'de']);

    expect($user->fresh()->language)->toBe('de');
});

it('does not treat a path as a language', function (): void {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['language' => '..']);

    expect($user->fresh()->language)->toBe(config('app.locale'));
});

it('lets a user with an unavailable language save their profile', function (): void {
    Filament::setCurrentPanel('app');
    $this->actingAs(userWithUnavailableLanguage());

    livewire(EditProfile::class)
        ->call('save')
        ->assertHasNoErrors();
});

it('lets an admin save a user with an unavailable language', function (): void {
    Filament::setCurrentPanel('admin');
    [$admin] = generateTestAccount([]);
    $admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($admin);

    livewire(EditUser::class, ['record' => userWithUnavailableLanguage()->id])
        ->call('save')
        ->assertHasNoErrors();
});

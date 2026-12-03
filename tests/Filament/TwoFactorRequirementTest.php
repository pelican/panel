<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Role;
use App\Models\User;

beforeEach(function () {
    config()->set('panel.auth.2fa_required', RequireTwoFactorAuthentication::LEVEL_ADMIN);

    $this->admin = User::factory()->create();
    $this->admin->syncRoles(Role::getRootAdmin());
});

it('redirects the profile pages of other panels to 2fa setup', function (string $panel) {
    $this->actingAs($this->admin)
        ->get(EditProfile::getUrl(panel: $panel))
        ->assertRedirect(EditProfile::getUrl(['tab' => '2fa::data::tab'], panel: 'app'));
})->with(['admin', 'server']);

it('keeps the app panel profile available to set up 2fa', function () {
    $this->actingAs($this->admin)
        ->get(EditProfile::getUrl(panel: 'app'))
        ->assertOk();
});

it('keeps logout available without 2fa', function (string $panel) {
    $this->actingAs($this->admin)
        ->post(route("filament.$panel.auth.logout"))
        ->assertRedirect();

    $this->assertGuest();
})->with(['app', 'admin', 'server']);

it('does not redirect the profile pages of other panels once 2fa is set up', function () {
    $this->admin->update(['mfa_email_enabled' => true]);

    $this->actingAs($this->admin)
        ->get(EditProfile::getUrl(panel: 'admin'))
        ->assertOk();
});

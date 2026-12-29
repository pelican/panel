<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;

beforeEach(function (): void {
    config()->set('panel.auth.2fa_required', RequireTwoFactorAuthentication::LEVEL_ADMIN);

    $this->admin = User::factory()->create();
    $this->admin->syncRoles(Role::getRootAdmin());
});

it('redirects panel requests to 2fa setup', function (string $panel): void {
    Filament::setCurrentPanel(Filament::getPanel($panel));

    $this->actingAs($this->admin)
        ->get(EditProfile::getUrl(panel: $panel))
        ->assertRedirect(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
})->with(['app', 'admin', 'server']);

it('shows the 2fa setup page without redirecting', function (string $panel): void {
    $this->actingAs($this->admin)
        ->get(Filament::getPanel($panel)->getSetUpRequiredMultiFactorAuthenticationUrl())
        ->assertOk()
        ->assertSee(trans('auth.2fa_must_be_enabled'));
})->with(['app', 'admin', 'server']);

it('keeps logout available without 2fa', function (string $panel): void {
    $this->actingAs($this->admin)
        ->post(route("filament.$panel.auth.logout"))
        ->assertRedirect();

    $this->assertGuest();
})->with(['app', 'admin', 'server']);

it('does not redirect the profile pages of other panels once 2fa is set up', function (): void {
    $this->admin->update(['mfa_email_enabled' => true]);

    $this->actingAs($this->admin)
        ->get(EditProfile::getUrl(panel: 'admin'))
        ->assertOk();
});

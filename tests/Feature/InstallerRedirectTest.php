<?php

use App\Models\Role;

it('redirects panel routes to the installer when not installed', function () {
    config(['app.installed' => false]);

    $this->get('/admin')->assertRedirect(route('installer'));
});

it('does not redirect to the installer when installed', function () {
    config(['app.installed' => true]);

    // A guest hits the auth layer (401) instead of being sent to the installer.
    $response = $this->get('/admin');

    $response->assertUnauthorized();
    expect($response->headers->get('Location'))->not->toBe(route('installer'));
});

it('allows the installer route itself when not installed', function () {
    config(['app.installed' => false]);

    $this->get(route('installer'))->assertOk();
});

it('warns signed-in root admins instead of redirecting them when not installed', function () {
    config(['app.installed' => false]);
    [$admin] = generateTestAccount();
    $admin->syncRoles(Role::getRootAdmin());

    $this->actingAs($admin)->get('/admin')
        ->assertOk()
        ->assertSee(trans('installer.not_installed_banner.title'));
});

it('redirects other signed-in users to the installer when not installed', function () {
    config(['app.installed' => false]);
    [$user] = generateTestAccount();

    $this->actingAs($user)->get('/')->assertRedirect(route('installer'));
});

it('does not warn root admins when installed', function () {
    config(['app.installed' => true]);
    [$admin] = generateTestAccount();
    $admin->syncRoles(Role::getRootAdmin());

    $this->actingAs($admin)->get('/admin')
        ->assertOk()
        ->assertDontSee(trans('installer.not_installed_banner.title'));
});

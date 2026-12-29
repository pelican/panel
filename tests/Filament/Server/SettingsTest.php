<?php

use App\Enums\ServerUserSettingKey;
use App\Enums\SubuserPermission;
use App\Filament\Server\Pages\Settings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

it('lets subusers who can read backups change their backup notification settings', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect, SubuserPermission::BackupRead]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Settings::class)
        ->set('data.' . ServerUserSettingKey::ManualBackupNotifications->value, true)
        ->assertNotified(trans('server/setting.notifications.saved'));

    expect($user->getServerSetting($server, ServerUserSettingKey::ManualBackupNotifications))->toBeTrue();
});

it('hides backup notification settings from subusers who cannot read backups', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Settings::class)
        ->assertDontSee(trans('server/setting.notifications.title'))
        ->set('data.' . ServerUserSettingKey::ManualBackupNotifications->value, true)
        ->assertNotNotified();

    expect($user->getServerSetting($server, ServerUserSettingKey::ManualBackupNotifications))->toBeFalse();
});

it('forbids changing backup notification settings without being able to read backups', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Settings::class)
        ->call('updateNotificationSetting', ServerUserSettingKey::ManualBackupNotifications->value, true)
        ->assertForbidden();

    expect($user->getServerSetting($server, ServerUserSettingKey::ManualBackupNotifications))->toBeFalse();
});

it('only fills the settings form with the server attributes it shows', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);
    $server->forceFill([
        'external_id' => 'billing-1234',
        'docker_labels' => ['proxy.auth' => 'user:hash'],
    ])->saveOrFail();

    $this->actingAs($user);
    Filament::setTenant($server);

    $page = livewire(Settings::class)
        ->assertSuccessful()
        ->assertSchemaStateSet([
            'name' => $server->name,
            'uuid' => $server->uuid,
            'uuid_short' => $server->uuid_short,
        ]);

    // The whole form state is sent to the browser, so nothing but the fields of the form may be in it.
    expect($page->get('data'))
        ->not->toHaveKeys(['external_id', 'docker_labels', 'owner_id', 'node_id', 'allocation_id', 'egg_id', 'startup', 'image'])
        ->and(json_encode($page->get('data')))
        ->not->toContain('billing-1234')
        ->not->toContain('user:hash');
});

// A 1x1 transparent PNG.
const ICON_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

it('stores an icon from a public link as the image format it is in', function (): void {
    Storage::fake('public');
    Http::fake(['https://93.184.215.14/*' => Http::response(base64_decode(ICON_PNG), 200, ['Content-Type' => 'image/png'])]);
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect, SubuserPermission::SettingsChangeIcon]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Settings::class)
        ->callAction(TestAction::make('upload_icon')->schemaComponent(true), ['icon_url' => 'https://93.184.215.14/logo.jpg'])
        ->assertNotified(trans('admin/egg.import.icon_updated'));

    Storage::disk('public')->assertExists("icons/server/$server->uuid.png");
    Storage::disk('public')->assertMissing("icons/server/$server->uuid.jpg");
});

it('does not store a link that is not an image as an icon', function (): void {
    Storage::fake('public');
    Http::fake(['*' => Http::response('{"api_token":"SECRET-123"}', 200, ['Content-Type' => 'application/json'])]);
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect, SubuserPermission::SettingsChangeIcon]);

    $this->actingAs($user);
    Filament::setTenant($server);

    expect(fn () => livewire(Settings::class)
        ->callAction(TestAction::make('upload_icon')->schemaComponent(true), ['icon_url' => 'https://93.184.215.14/solr/select;.png?q=*:*']))
        ->toThrow(Exception::class, trans('admin/egg.import.invalid_url'));

    expect(Storage::disk('public')->allFiles('icons/server'))->toBeEmpty();
});

it('does not request icons from internal addresses', function (string $url): void {
    Storage::fake('public');
    Http::fake();
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect, SubuserPermission::SettingsChangeIcon]);

    $this->actingAs($user);
    Filament::setTenant($server);

    expect(fn () => livewire(Settings::class)
        ->callAction(TestAction::make('upload_icon')->schemaComponent(true), ['icon_url' => $url]))
        ->toThrow(Exception::class, trans('admin/egg.import.no_local_ip'));

    Http::assertNothingSent();
    expect(Storage::disk('public')->allFiles('icons/server'))->toBeEmpty();
})->with([
    'http://[::ffff:172.31.50.30]:8983/solr/customers/select;.png',
    'http://100.64.0.10/icon.png',
    'http://user:pass@93.184.215.14:8080/manager;.png',
]);

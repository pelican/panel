<?php

use App\Enums\ServerUserSettingKey;
use App\Enums\SubuserPermission;
use App\Filament\Server\Pages\Settings;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

it('lets subusers who can read backups change their backup notification settings', function () {
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect, SubuserPermission::BackupRead]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Settings::class)
        ->set('data.' . ServerUserSettingKey::ManualBackupNotifications->value, true)
        ->assertNotified(trans('server/setting.notifications.saved'));

    expect($user->getServerSetting($server, ServerUserSettingKey::ManualBackupNotifications))->toBeTrue();
});

it('hides backup notification settings from subusers who cannot read backups', function () {
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Settings::class)
        ->assertDontSee(trans('server/setting.notifications.title'))
        ->set('data.' . ServerUserSettingKey::ManualBackupNotifications->value, true)
        ->assertNotNotified();

    expect($user->getServerSetting($server, ServerUserSettingKey::ManualBackupNotifications))->toBeFalse();
});

it('forbids changing backup notification settings without being able to read backups', function () {
    [$user, $server] = generateTestAccount([SubuserPermission::WebsocketConnect]);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Settings::class)
        ->call('updateNotificationSetting', ServerUserSettingKey::ManualBackupNotifications->value, true)
        ->assertForbidden();

    expect($user->getServerSetting($server, ServerUserSettingKey::ManualBackupNotifications))->toBeFalse();
});

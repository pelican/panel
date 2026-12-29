<?php

use App\Models\Plugin;
use App\Services\Helpers\PluginService;
use App\Services\Helpers\ThemeService;

beforeEach(function (): void {
    config(['panel.filament.default-theme' => 'test-default-theme', 'panel.filament.force-theme' => true]);
});

it('resets the default theme when that theme is disabled', function (): void {
    $themeService = $this->partialMock(ThemeService::class);
    $themeService->allows('environmentIsWritable')->andReturnTrue();
    $themeService->expects('setDefaultTheme')->with(ThemeService::None);

    app(PluginService::class)->disablePlugin((new Plugin())->forceFill(['id' => 'test-default-theme']));
});

it('keeps the default theme when another plugin is disabled', function (): void {
    $this->partialMock(ThemeService::class)->expects('setDefaultTheme')->never();

    app(PluginService::class)->disablePlugin((new Plugin())->forceFill(['id' => 'test-other-theme']));
});

it('keeps the default theme in .env when the environment is read only', function (): void {
    $themeService = $this->partialMock(ThemeService::class);
    $themeService->allows('environmentIsWritable')->andReturnFalse();
    $themeService->expects('setDefaultTheme')->never();

    app(PluginService::class)->disablePlugin((new Plugin())->forceFill(['id' => 'test-default-theme']));
});

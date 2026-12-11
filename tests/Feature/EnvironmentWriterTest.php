<?php

use App\Traits\EnvironmentWriterTrait;
use Illuminate\Support\Facades\File;
use Spatie\TemporaryDirectory\TemporaryDirectory;

beforeEach(function () {
    $this->envDir = TemporaryDirectory::make();
    File::put($this->envDir->path('.env'), "APP_NAME=Pelican\n");
    app()->useEnvironmentPath($this->envDir->path());

    $this->writer = new class
    {
        use EnvironmentWriterTrait;
    };
});

afterEach(fn () => $this->envDir->delete());

it('writes to the environment file', function () {
    expect($this->writer->environmentIsWritable())->toBeTrue();

    $this->writer->writeToEnvironment(['APP_NAME' => 'Changed']);

    expect(File::get($this->envDir->path('.env')))->toContain('APP_NAME=Changed');
});

it('never writes to the environment file when PANEL_ENV_READ_ONLY is set', function () {
    config()->set('panel.env_read_only', true);

    expect($this->writer->environmentIsWritable())->toBeFalse()
        ->and(fn () => $this->writer->writeToEnvironment(['APP_NAME' => 'Changed']))->toThrow(RuntimeException::class);

    expect(File::get($this->envDir->path('.env')))->toBe("APP_NAME=Pelican\n");
});

<?php

use App\Traits\EnvironmentWriterTrait;
use Illuminate\Support\Facades\File;
use Spatie\TemporaryDirectory\TemporaryDirectory;

beforeEach(function (): void {
    $this->envDir = TemporaryDirectory::make();
    File::put($this->envDir->path('.env'), "APP_NAME=Pelican\n");
    app()->useEnvironmentPath($this->envDir->path());

    $this->writer = new class
    {
        use EnvironmentWriterTrait;
    };
});

afterEach(fn () => $this->envDir->delete());

it('writes to the environment file', function (): void {
    expect($this->writer->environmentIsWritable())->toBeTrue();

    $this->writer->writeToEnvironment(['APP_NAME' => 'Changed']);

    expect(File::get($this->envDir->path('.env')))->toContain('APP_NAME=Changed');
});

it('never writes to the environment file when PANEL_ENV_READ_ONLY is set', function (): void {
    config()->set('panel.env_read_only', true);

    expect($this->writer->environmentIsWritable())->toBeFalse()
        ->and(fn () => $this->writer->writeToEnvironment(['APP_NAME' => 'Changed']))->toThrow(RuntimeException::class);

    expect(File::get($this->envDir->path('.env')))->toBe("APP_NAME=Pelican\n");
});

it('does not let a value add lines to the environment file', function (string $value): void {
    expect(fn () => $this->writer->writeToEnvironment(['APP_NAME' => $value]))->toThrow(InvalidArgumentException::class);

    expect(File::get($this->envDir->path('.env')))->toBe("APP_NAME=Pelican\n");
})->with([
    'quote escape and newlines' => "Pelican\"'\nMAIL_SENDMAIL_PATH=\"/bin/sh -c id -t\"\nZZ_PAD='",
    'newline' => "Pelican\nMAIL_MAILER=sendmail",
    'carriage return' => "Pelican\rMAIL_MAILER=sendmail",
    'null byte' => "Pelican\0",
    'variable reference' => 'Pelican ${DB_PASSWORD}',
    'double quote and backslash' => 'Pel"ic\\an',
]);

it('does not write variables with invalid names', function (string $key): void {
    expect(fn () => $this->writer->writeToEnvironment([$key => 'value']))->toThrow(InvalidArgumentException::class);

    expect(File::get($this->envDir->path('.env')))->toBe("APP_NAME=Pelican\n");
})->with([
    "APP_NAME\nMAIL_SENDMAIL_PATH",
    'APP NAME',
    '1APP',
    'APP-NAME',
]);

it('writes values with quotes, backslashes and dollar signs so they read back the same', function (string $value): void {
    $this->writer->writeToEnvironment(['APP_NAME' => $value]);

    $parsed = Dotenv\Dotenv::parse(File::get($this->envDir->path('.env')));

    expect($parsed)->toBe(['APP_NAME' => $value]);
})->with([
    'double quote' => 'The "Best" Panel',
    'single quote' => "Pelican's Panel",
    'backslash' => 'C:\\pelican\\panel',
    'dollar sign' => 'pa$$word',
    'mixed' => "it's \\ \$5",
]);

<?php

use App\Checks\DatabaseExtensionCheck;
use App\Checks\PhpExtensionsCheck;
use App\Checks\PhpVersionCheck;
use App\Checks\WritablePathsCheck;
use App\Console\Commands\Environment\AppSettingsCommand;
use App\Enums\DatabaseDriver;
use App\Jobs\InstallEgg;
use App\Livewire\Installer\PanelInstaller;
use App\Models\Role;
use App\Models\User;
use App\Services\Environment\InstallationHealthService;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Spatie\Health\Checks\Result;
use Spatie\Health\Enums\Status;

covers(
    AppSettingsCommand::class,
    DatabaseDriver::class,
    DatabaseExtensionCheck::class,
    InstallationHealthService::class,
    PhpExtensionsCheck::class,
    PhpVersionCheck::class,
    WritablePathsCheck::class,
);

it('reports installer requirements with Spatie health results', function (): void {
    $results = app(InstallationHealthService::class)->systemRequirements();

    expect($results)->toHaveCount(3)
        ->and($results->every(fn (Result $result) => isset($result->check)))->toBeTrue();
});

it('fails the PHP check below the supported version', function (): void {
    $result = PhpVersionCheck::new()
        ->currentVersion('8.2.99')
        ->run();

    expect($result->status)->toEqual(Status::failed())
        ->and($result->meta['minimum'])->toBe(PhpVersionCheck::MINIMUM_VERSION);
});

it('fails when a required PHP extension is unavailable', function (): void {
    $result = PhpExtensionsCheck::new()
        ->requireExtensions(['pelican_missing_extension'])
        ->run();

    expect($result->status)->toEqual(Status::failed())
        ->and($result->getNotificationMessage())->toContain('pelican_missing_extension');
});

it('reports unsupported configured database drivers as failed health results', function (): void {
    config()->set('database.default', 'invalid');

    $result = app(InstallationHealthService::class)->databaseDriverExtension('invalid');

    expect($result->status)->toEqual(Status::failed())
        ->and($result->getNotificationMessage())->toContain('invalid');

    $this->artisan('p:environment:preflight', ['--with-database' => true])
        ->expectsOutputToContain('invalid')
        ->doesntExpectOutputToContain('Database Connection')
        ->assertFailed();

    $this->artisan('p:user:make', [
        '--email' => 'invalid-driver@example.com',
        '--username' => 'invalid-driver',
        '--no-password' => true,
    ])
        ->expectsOutputToContain('Database connection [invalid] not configured.')
        ->assertFailed();
});

it('maps database drivers to their PDO extensions and default ports', function (): void {
    expect(DatabaseDriver::SQLite->requiredExtension())->toBe('pdo_sqlite')
        ->and(DatabaseDriver::SQLite->defaultPort())->toBeNull()
        ->and(DatabaseDriver::MariaDB->requiredExtension())->toBe('pdo_mysql')
        ->and(DatabaseDriver::MariaDB->defaultPort())->toBe(3306)
        ->and(DatabaseDriver::PostgreSQL->requiredExtension())->toBe('pdo_pgsql')
        ->and(DatabaseDriver::PostgreSQL->defaultPort())->toBe(5432);
});

it('rejects unsupported database driver command options', function (): void {
    $this->artisan('p:environment:database', ['--driver' => 'invalid'])
        ->expectsOutput('Unsupported database driver [invalid].')
        ->assertFailed();
});

it('checks SQLite database paths before installer configuration is written', function (): void {
    $health = app(InstallationHealthService::class);

    $valid = $health->databaseConnection(DatabaseDriver::SQLite, ['database' => ':memory:']);
    $invalid = $health->databaseConnection(DatabaseDriver::SQLite, [
        'database' => 'missing-directory/database.sqlite',
    ]);

    expect($valid->status)->toEqual(Status::ok())
        ->and($invalid->status)->toEqual(Status::failed());
});

it('creates a missing SQLite database file in an existing directory', function (): void {
    $path = sys_get_temp_dir() . '/pelican-installer-' . uniqid() . '.sqlite';

    try {
        $result = app(InstallationHealthService::class)->databaseConnection(DatabaseDriver::SQLite, ['database' => $path]);

        expect($result->status)->toEqual(Status::ok())
            ->and(file_exists($path))->toBeTrue();
    } finally {
        @unlink($path);
    }
});

it('reports unwritable installer paths', function (): void {
    $result = WritablePathsCheck::new()
        ->paths([base_path('pelican-path-that-does-not-exist')])
        ->run();

    expect($result->status)->toEqual(Status::failed())
        ->and($result->getNotificationMessage())->toContain('pelican-path-that-does-not-exist');
});

describe('p:environment:setup', function (): void {
    beforeEach(function (): void {
        // Point setup at a throwaway .env and stub the commands that touch the real checkout.
        $this->environmentPath = sys_get_temp_dir() . '/pelican-setup-' . uniqid();
        mkdir($this->environmentPath);
        $this->app->useEnvironmentPath($this->environmentPath);

        foreach (['config:clear', 'storage:link', 'filament:optimize'] as $name) {
            Artisan::registerCommand(new ClosureCommand($name, fn () => 0));
        }
    });

    afterEach(fn () => File::deleteDirectory($this->environmentPath));

    it('warns about failed preflight checks and continues setup', function (): void {
        $failedResult = app(InstallationHealthService::class)->runCheck(
            PhpVersionCheck::new()
                ->minimumVersion('999.0.0')
                ->label('PHP Version'),
        );

        $health = Mockery::mock(InstallationHealthService::class);
        $health->shouldReceive('systemRequirements')->once()->andReturn(collect([$failedResult]));
        $health->shouldReceive('hasFailures')->once()->andReturnTrue();
        $this->app->instance(InstallationHealthService::class, $health);

        $this->artisan('p:environment:setup', ['--url' => 'https://panel.example.com'])
            ->expectsOutputToContain(trans('commands.environment_check.preflight_warning'))
            ->expectsOutputToContain('Creating storage link')
            ->assertSuccessful();

        expect(file_get_contents($this->environmentPath . '/.env'))->toContain('APP_URL="https://panel.example.com"');
    });

    it('rejects malformed application URLs', function (string $url): void {
        $this->artisan('p:environment:setup', ['--url' => $url])
            ->expectsOutput('Application URL must be a valid HTTP or HTTPS URL.')
            ->assertFailed();
    })->with([
        'scheme without host' => 'https://',
        'query without host' => 'http://?host=value',
        'unsupported scheme' => 'ftp://example.com',
    ]);
});

it('runs the shared preflight from the command line', function (): void {
    $this->artisan('p:environment:preflight', ['--with-database' => true])
        ->doesntExpectOutputToContain(trans('installer.health.php.remediation', [
            'minimum' => PhpVersionCheck::MINIMUM_VERSION,
        ]))
        ->assertSuccessful();
});

it('validates a complete installation after setup', function (): void {
    config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
    config()->set('app.installed', true);
    User::factory()->create()->syncRoles(Role::getRootAdmin());

    $this->artisan('p:environment:health')
        ->assertSuccessful();
});

it('keeps completed installer requests safely blocked on retries', function (): void {
    config()->set('app.installed', true);

    $this->get(route('installer'))->assertNotFound();
    $this->get(route('installer'))->assertNotFound();
});

it('can repeat installer migrations and egg dispatch without crashing', function (): void {
    Queue::fake();
    config()->set('app.installed', false);

    $installer = app(PanelInstaller::class);
    $installer->data = [
        'eggs' => [
            'minecraft' => ['https://example.com/egg.json'],
        ],
    ];

    $installer->runMigrations();
    $installer->runMigrations();
    $installer->installEggs();
    $installer->installEggs();

    Queue::assertPushed(InstallEgg::class, 2);
});

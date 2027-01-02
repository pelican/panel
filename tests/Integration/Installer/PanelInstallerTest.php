<?php

namespace App\Tests\Integration\Installer;

use App\Jobs\InstallEgg;
use App\Livewire\Installer\PanelInstaller;
use App\Livewire\Installer\Steps\DatabaseStep;
use App\Tests\Integration\IntegrationTestCase;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\TemporaryDirectory\TemporaryDirectory;

class PanelInstallerTest extends IntegrationTestCase
{
    public function test_sqlite_defaults_remain_relative_and_do_not_include_connection_fields(): void
    {
        config()->set('app.installed', false);
        config()->set('database.default', 'sqlite');

        $component = Livewire::test(PanelInstaller::class);

        $component
            ->assertSet('data.env_database.DB_CONNECTION', 'sqlite')
            ->assertSet('data.env_database.DB_DATABASE', 'database.sqlite')
            ->assertSet('data.env_database.DB_HOST', null)
            ->assertSet('data.env_database.DB_PORT', null)
            ->assertSet('data.env_database.DB_USERNAME', null)
            ->assertSet('data.env_database.DB_PASSWORD', null);

        $component->assertSuccessful();
    }

    public function test_database_fields_are_hydrated_from_a_preconfigured_non_sqlite_connection(): void
    {
        config()->set('app.installed', false);
        config()->set('database.default', 'mariadb');
        config()->set('database.connections.mariadb', [
            'driver' => 'mariadb',
            'host' => 'pelican-db',
            'port' => '3307',
            'database' => 'pelican',
            'username' => 'pelican-user',
            'password' => 'pelican-password',
        ]);

        $component = Livewire::test(PanelInstaller::class);

        $component
            ->assertSet('data.env_database.DB_CONNECTION', 'mariadb')
            ->assertSet('data.env_database.DB_HOST', 'pelican-db')
            ->assertSet('data.env_database.DB_PORT', '3307')
            ->assertSet('data.env_database.DB_DATABASE', 'pelican')
            ->assertSet('data.env_database.DB_USERNAME', 'pelican-user')
            ->assertSet('data.env_database.DB_PASSWORD', null);

        $component
            ->set('data.env_database.DB_CONNECTION', 'sqlite')
            ->assertSet('data.env_database.DB_DATABASE', 'database.sqlite')
            ->assertSet('data.env_database.DB_HOST', null)
            ->assertSet('data.env_database.DB_PORT', null)
            ->assertSet('data.env_database.DB_USERNAME', null)
            ->assertSet('data.env_database.DB_PASSWORD', null)
            ->set('data.env_database.DB_CONNECTION', 'mariadb')
            ->assertSet('data.env_database.DB_HOST', 'pelican-db')
            ->assertSet('data.env_database.DB_PORT', '3307')
            ->assertSet('data.env_database.DB_DATABASE', 'pelican')
            ->assertSet('data.env_database.DB_USERNAME', 'pelican-user')
            ->assertSet('data.env_database.DB_PASSWORD', null);

        $component->assertSuccessful();
    }

    public function test_postgresql_uses_its_default_port_when_no_port_is_configured(): void
    {
        config()->set('app.installed', false);
        config()->set('database.default', 'pgsql');
        config()->set('database.connections.pgsql', [
            'driver' => 'pgsql',
            'host' => 'pelican-db',
            'database' => 'pelican',
            'username' => 'pelican-user',
            'password' => 'pelican-password',
        ]);

        Livewire::test(PanelInstaller::class)
            ->assertSet('data.env_database.DB_CONNECTION', 'pgsql')
            ->assertSet('data.env_database.DB_PORT', '5432')
            ->assertSuccessful();
    }

    public function test_empty_database_password_uses_the_configured_password(): void
    {
        config()->set('database.default', 'mariadb');
        config()->set('database.connections.mariadb.password', 'pelican-password');

        $resolver = new ReflectionMethod(DatabaseStep::class, 'getConnectionPassword');

        $this->assertSame('pelican-password', $resolver->invoke(null, 'mariadb', ''));
        $this->assertSame('pelican-password', $resolver->invoke(null, 'mariadb', null));
        $this->assertSame('entered-password', $resolver->invoke(null, 'mariadb', 'entered-password'));
    }

    public function test_environment_is_only_written_through_the_installer_steps(): void
    {
        config()->set('app.installed', false);

        $directory = TemporaryDirectory::make();
        file_put_contents($directory->path('.env'), "APP_NAME=Before\n");
        $this->app->useEnvironmentPath($directory->path());

        try {
            Livewire::test(PanelInstaller::class)
                ->call('writeToEnvironment', ['APP_NAME' => 'Direct'])
                ->assertForbidden();

            $this->assertSame("APP_NAME=Before\n", file_get_contents($directory->path('.env')));

            Livewire::test(PanelInstaller::class)
                ->set('data.env_general', ['APP_NAME' => 'Installed'])
                ->instance()
                ->writeToEnv('env_general');

            $this->assertStringContainsString('APP_NAME=Installed', file_get_contents($directory->path('.env')));
        } finally {
            $directory->delete();
        }
    }

    public function test_no_egg_notification_is_sent_when_no_eggs_are_selected(): void
    {
        config()->set('app.installed', false);

        Http::fake();
        Queue::fake();

        Livewire::test(PanelInstaller::class)
            ->set('data.eggs', ['minecraft' => [], 'rust' => []])
            ->instance()
            ->installEggs();

        Queue::assertNothingPushed();
        Notification::assertNotNotified(trans('installer.egg.background_install_started'));
    }

    public function test_selected_eggs_are_queued_and_counted_in_the_notification(): void
    {
        config()->set('app.installed', false);

        Http::fake();
        Queue::fake();

        Livewire::test(PanelInstaller::class)
            ->set('data.eggs', ['minecraft' => ['https://eggs.example.test/paper.json', 'https://eggs.example.test/forge.json'], 'rust' => []])
            ->instance()
            ->installEggs();

        Queue::assertPushed(InstallEgg::class, 2);
        Notification::assertNotified(
            Notification::make()
                ->title(trans('installer.egg.background_install_started'))
                ->body(trans('installer.egg.background_install_description', ['count' => 2]))
                ->success()
                ->persistent()
        );
    }
}

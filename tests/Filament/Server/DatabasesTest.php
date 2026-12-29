<?php

use App\Enums\SubuserPermission;
use App\Exceptions\Service\Database\DatabaseHostFullException;
use App\Filament\Server\Resources\Databases\Pages\ListDatabases;
use App\Models\Database;
use App\Models\DatabaseHost;
use App\Models\Server;
use App\Services\Databases\DatabaseManagementService;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

function createTestDatabase(Server $server): Database
{
    $host = DatabaseHost::factory()->create(['host' => '127.0.0.1', 'port' => 1]);

    return Database::factory()->create(['server_id' => $server->id, 'database_host_id' => $host->id]);
}

it('does not send the database password to a subuser without view password permission', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::DatabaseRead]);
    $database = createTestDatabase($server);

    $this->actingAs($user);
    Filament::setTenant($server);

    $component = livewire(ListDatabases::class)
        ->mountAction(TestAction::make('view')->table($database))
        ->assertSchemaStateSet([
            'username' => $database->username,
            'password' => null,
            'jdbc' => null,
        ]);

    expect(json_encode($component->instance()->mountedActions))
        ->not->toContain($database->password)
        ->not->toContain(urlencode($database->password));
});

it('sends the database password to a subuser with view password permission', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::DatabaseRead, SubuserPermission::DatabaseViewPassword]);
    $database = createTestDatabase($server);

    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(ListDatabases::class)
        ->mountAction(TestAction::make('view')->table($database))
        ->assertSchemaStateSet([
            'password' => $database->password,
            'jdbc' => $database->jdbc,
        ]);
});

/**
 * Whether a database secret reaches the browser: the rendered HTML (which carries the Livewire snapshot) or the component state.
 */
function sendsDatabaseSecret(Testable $component, string $password): bool
{
    $sent = html_entity_decode($component->html(), ENT_QUOTES | ENT_HTML5) . serialize($component->getData()) . serialize($component->instance()->mountedActions);

    return str_contains($sent, $password) || str_contains($sent, urlencode($password)) || str_contains($sent, json_encode($password));
}

it('keeps the database password out of the page and the Livewire state for a subuser without view password permission', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::DatabaseRead]);
    $database = createTestDatabase($server);
    $database->update(['password' => $password = 'Secret-' . Str::random(32)]);

    $this->actingAs($user);
    Filament::setTenant($server);

    $component = livewire(ListDatabases::class);
    expect(sendsDatabaseSecret($component, $password))->toBeFalse();

    $component->mountAction(TestAction::make('view')->table($database));
    expect(sendsDatabaseSecret($component, $password))->toBeFalse()
        ->and($component->html())->not->toContain(trans('server/database.password'));
});

it('puts the database password in the Livewire state for a subuser with view password permission', function (): void {
    [$user, $server] = generateTestAccount([SubuserPermission::DatabaseRead, SubuserPermission::DatabaseViewPassword]);
    $database = createTestDatabase($server);
    $database->update(['password' => $password = 'Secret-' . Str::random(32)]);

    $this->actingAs($user);
    Filament::setTenant($server);

    $component = livewire(ListDatabases::class)->mountAction(TestAction::make('view')->table($database));
    expect(sendsDatabaseSecret($component, $password))->toBeTrue();
});

it('only rotates the database password from the panel for a subuser who can view it', function (array $permissions, bool $canView): void {
    [$user, $server] = generateTestAccount([SubuserPermission::DatabaseRead, SubuserPermission::DatabaseUpdate, ...$permissions]);
    $database = createTestDatabase($server);
    captureDatabaseHostStatements();

    $this->actingAs($user);
    Filament::setTenant($server);

    $component = livewire(ListDatabases::class)->mountAction(TestAction::make('view')->table($database));
    $rotate = fn () => $component->callAction(TestAction::make('exclude_hint_rotate')->schemaComponent('password'));

    if (!$canView) {
        // The rotate action hangs off the hidden password field, so it cannot be reached and cannot hand back the new password.
        expect($rotate)->toThrow(ActionNotResolvableException::class)
            ->and($database->refresh()->password)->toBe('test123');

        return;
    }

    $rotate();
    $rotated = $database->refresh()->password;
    expect($rotated)->not->toBe('test123')
        ->and(sendsDatabaseSecret($component, $rotated))->toBeTrue();
})->with([
    'without view password' => [[], false],
    'with view password' => [[SubuserPermission::DatabaseViewPassword], true],
]);

/**
 * Fakes the database host's connection and records every statement sent to it.
 *
 * @return ArrayObject<int, string>
 */
function captureDatabaseHostStatements(): ArrayObject
{
    $statements = new ArrayObject();

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('select')->andReturn([]);
    $connection->shouldReceive('escape')->andReturnUsing(fn (string $value) => "'" . addcslashes($value, "'\\") . "'");
    $connection->shouldReceive('statement')->andReturnUsing(function (string $query) use ($statements) {
        $statements[] = $query;

        return true;
    });

    $manager = Mockery::mock(app('db'));
    $manager->shouldReceive('build')->andReturn($connection);
    DB::swap($manager);
    app()->instance('db', $manager);

    return $statements;
}

/**
 * @return array{0: Server, 1: DatabaseHost}
 */
function actingAsDatabaseCreator(): array
{
    config()->set('panel.client_features.databases.enabled', true);

    [$user, $server] = generateTestAccount([SubuserPermission::DatabaseRead, SubuserPermission::DatabaseCreate]);
    $server->update(['database_limit' => 5]);
    $host = DatabaseHost::factory()->create();
    $host->nodes()->sync([$server->node_id]);

    test()->actingAs($user);
    Filament::setTenant($server);

    return [$server, $host];
}

it('refuses database names and remotes the client API refuses', function (array $data, array $errors): void {
    [$server, $host] = actingAsDatabaseCreator();
    $statements = captureDatabaseHostStatements();

    livewire(ListDatabases::class)
        ->callAction(TestAction::make('new')->table(), ['database_host_id' => $host->id, ...$data])
        ->assertHasActionErrors($errors);

    expect($statements)->toHaveCount(0)
        ->and($server->databases()->count())->toBe(0);
})->with([
    'database name' => [['database' => 'x`.* TO `u`@`%`; --', 'remote' => '%'], ['database' => 'alpha_dash']],
    'remote' => [['database' => 'example', 'remote' => "%` IDENTIFIED BY 'x'; --"], ['remote' => 'regex']],
    'empty remote' => [['database' => 'example', 'remote' => ''], ['remote' => 'required']],
]);

it('creates a database from the server panel', function (): void {
    [$server, $host] = actingAsDatabaseCreator();
    $statements = captureDatabaseHostStatements();

    livewire(ListDatabases::class)
        ->callAction(TestAction::make('new')->table(), ['database_host_id' => $host->id, 'database' => 'my-db', 'remote' => '10.0.0.%'])
        ->assertHasNoActionErrors()
        ->assertDispatched('refresh-sidebar');

    $database = $server->databases()->sole();
    expect($database->database)->toBe("s{$server->id}_my-db")
        ->and($database->remote)->toBe('10.0.0.%')
        ->and($statements->getArrayCopy())->toContain("CREATE DATABASE IF NOT EXISTS `s{$server->id}_my-db`");
});

it('tells the user why the database could not be created', function (): void {
    [$server, $host] = actingAsDatabaseCreator();
    $host->update(['max_databases' => 1]);
    Database::factory()->create(['server_id' => $server->id, 'database_host_id' => $host->id]);
    $statements = captureDatabaseHostStatements();

    livewire(ListDatabases::class)
        ->callAction(TestAction::make('new')->table(), ['database_host_id' => $host->id, 'database' => 'full', 'remote' => '%'])
        ->assertHasNoActionErrors()
        ->assertNotified(Notification::make()
            ->title(trans('server/database.create_notification_fail', ['database' => "s{$server->id}_full"]))
            ->body((new DatabaseHostFullException())->getMessage())
            ->danger());

    expect($statements)->toHaveCount(0)
        ->and($server->databases()->count())->toBe(1);
});

it('does not show unexpected errors to the user', function (): void {
    [$server, $host] = actingAsDatabaseCreator();
    $this->mock(DatabaseManagementService::class, function ($mock): void {
        $mock->shouldReceive('generateUniqueDatabaseName')->andReturnUsing(fn (string $name, int $id) => "s{$id}_{$name}");
        $mock->shouldReceive('create')->andThrow(new RuntimeException('SQLSTATE[HY000] internal details'));
    });

    livewire(ListDatabases::class)
        ->callAction(TestAction::make('new')->table(), ['database_host_id' => $host->id, 'database' => 'broken', 'remote' => '%'])
        ->assertNotified(Notification::make()
            ->title(trans('server/database.create_notification_fail', ['database' => "s{$server->id}_broken"]))
            ->danger());
});

it('picks the database host when the node has only one', function (): void {
    [, $host] = actingAsDatabaseCreator();

    livewire(ListDatabases::class)
        ->mountAction(TestAction::make('new')->table())
        ->assertSchemaStateSet(['database_host_id' => $host->id], 'mountedActionSchema0');
});

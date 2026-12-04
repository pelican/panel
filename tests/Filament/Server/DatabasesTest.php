<?php

use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Databases\Pages\ListDatabases;
use App\Models\Database;
use App\Models\DatabaseHost;
use App\Models\Server;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

function createTestDatabase(Server $server): Database
{
    $host = DatabaseHost::factory()->create(['host' => '127.0.0.1', 'port' => 1]);

    return Database::factory()->create(['server_id' => $server->id, 'database_host_id' => $host->id]);
}

it('does not send the database password to a subuser without view password permission', function () {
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

it('sends the database password to a subuser with view password permission', function () {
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

it('refuses database names and remotes the client API refuses', function (array $data, array $errors) {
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

it('creates a database from the server panel', function () {
    [$server, $host] = actingAsDatabaseCreator();
    $statements = captureDatabaseHostStatements();

    livewire(ListDatabases::class)
        ->callAction(TestAction::make('new')->table(), ['database_host_id' => $host->id, 'database' => 'my-db', 'remote' => '10.0.0.%'])
        ->assertHasNoActionErrors();

    $database = $server->databases()->sole();
    expect($database->database)->toBe("s{$server->id}_my-db")
        ->and($database->remote)->toBe('10.0.0.%')
        ->and($statements->getArrayCopy())->toContain("CREATE DATABASE IF NOT EXISTS `s{$server->id}_my-db`");
});

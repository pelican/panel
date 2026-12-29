<?php

use App\Enums\RolePermissionModels;
use App\Events\ActivityLogged;
use App\Filament\Admin\Resources\ApiKeys\Pages\CreateApiKey;
use App\Filament\Admin\Resources\ApiKeys\Pages\ListApiKeys;
use App\Filament\Admin\Resources\BackupHosts\Pages\CreateBackupHost;
use App\Filament\Admin\Resources\BackupHosts\Pages\EditBackupHost;
use App\Filament\Admin\Resources\DatabaseHosts\Pages\CreateDatabaseHost;
use App\Filament\Admin\Resources\DatabaseHosts\Pages\EditDatabaseHost;
use App\Filament\Admin\Resources\DatabaseHosts\RelationManagers\DatabasesRelationManager;
use App\Filament\Admin\Resources\Mounts\Pages\ListMounts;
use App\Filament\Admin\Resources\Roles\Pages\CreateRole;
use App\Filament\Admin\Resources\Roles\Pages\EditRole;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Admin\Resources\Webhooks\Pages\CreateWebhookConfiguration;
use App\Filament\Admin\Resources\Webhooks\Pages\EditWebhookConfiguration;
use App\Models\ApiKey;
use App\Models\BackupHost;
use App\Models\Database;
use App\Models\DatabaseHost;
use App\Models\Mount;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Models\WebhookConfiguration;
use App\Services\Databases\DatabaseManagementService;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);
});
afterEach(fn () => Filament::setCurrentPanel(null));

// Same trick as DatabaseHostCrudTest: the host services confirm access via
// getPdo(), so fake the remote connection but keep the panel's own.
function fakeRemoteDbForActivityTests(): void
{
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getPdo')->andReturn(Mockery::mock(PDO::class));

    $manager = Mockery::mock(app('db'));
    $manager->shouldReceive('build')->andReturn($connection);
    DB::swap($manager);
    app()->instance('db', $manager);
}

it('logs role create', function (): void {
    livewire(CreateRole::class)
        ->fillForm(['name' => 'Audited Role', 'user_list' => [RolePermissionModels::User->viewAny()]])
        ->call('create')
        ->assertHasNoFormErrors();

    $role = Role::findByName('Audited Role');
    $this->assertActivityFor('audit:role.create', $this->admin, $role);
});

it('logs role rename with a diff', function (): void {
    $role = Role::factory()->create(['name' => 'Old Name', 'guard_name' => 'web']);

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['name' => 'New Name'])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertActivityFor('audit:role.update', $this->admin, $role);
});

it('logs a permissions-only role change', function (): void {
    $role = Role::factory()->create(['name' => 'Static Name', 'guard_name' => 'web']);

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['user_list' => [RolePermissionModels::User->viewAny()]])
        ->call('save')
        ->assertHasNoFormErrors();

    Event::assertDispatched(ActivityLogged::class, function (ActivityLogged $e) {
        if (!$e->is('audit:role.update')) {
            return false;
        }
        $changes = $e->model->properties['changes'];

        return in_array(RolePermissionModels::User->viewAny(), $changes['permissions']['new']);
    });
});

it('logs both the rename and the permission change on a role', function (): void {
    $role = Role::factory()->create(['name' => 'Old Name', 'guard_name' => 'web']);

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['name' => 'New Name', 'user_list' => [RolePermissionModels::User->viewAny()]])
        ->call('save')
        ->assertHasNoFormErrors();

    // The observer logs the attribute diff and the page logs the permissions diff.
    $changes = collect(Event::dispatched(ActivityLogged::class, fn (ActivityLogged $e) => $e->is('audit:role.update')))
        ->map(fn (array $args) => $args[0]->model->properties['changes']);

    expect($changes->pluck('name.new')->filter()->all())->toBe(['New Name'])
        ->and($changes->pluck('permissions.new')->filter()->flatten()->all())->toContain(RolePermissionModels::User->viewAny());
});

it('logs role delete', function (): void {
    $role = Role::factory()->create(['name' => 'Doomed Role', 'guard_name' => 'web']);

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->callAction(DeleteAction::class);

    $this->assertActivityFor('audit:role.delete', $this->admin, $role);
});

it('logs api key create and delete', function (): void {
    livewire(CreateApiKey::class)
        ->fillForm(['memo' => 'audited key'])
        ->call('create')
        ->assertHasNoFormErrors();

    $apiKey = ApiKey::query()->where('memo', 'audited key')->firstOrFail();
    $this->assertActivityFor('audit:apiKey.create', $this->admin, $apiKey);

    livewire(ListApiKeys::class)
        ->callAction(TestAction::make('delete')->table($apiKey));

    $this->assertActivityFor('audit:apiKey.delete', $this->admin, $apiKey);
});

it('logs backup host create, update, and delete with secrets masked', function (): void {
    livewire(CreateBackupHost::class)
        ->fillForm([
            'name' => 'S3 Host',
            'schema' => 's3',
            'configuration.region' => 'us-east-1',
            'configuration.key' => 'test-key',
            'configuration.secret' => 'test-secret',
            'configuration.bucket' => 'test-bucket',
            'configuration.endpoint' => 'https://s3.example.com',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $backupHost = BackupHost::query()->where('name', 'S3 Host')->firstOrFail();
    $this->assertActivityFor('audit:backupHost.create', $this->admin, $backupHost);
    Event::assertDispatched(ActivityLogged::class, function (ActivityLogged $e) {
        return $e->is('audit:backupHost.create') && !str_contains(json_encode($e->model->properties), 'test-secret');
    });

    // The delete action hides when only one backup host exists.
    $other = BackupHost::factory()->create();

    livewire(EditBackupHost::class, ['record' => $backupHost->getKey()])
        ->fillForm(['name' => 'Renamed Host', 'configuration.secret' => 'rotated-secret'])
        ->call('save')
        ->assertHasNoFormErrors();
    $this->assertActivityFor('audit:backupHost.update', $this->admin, $backupHost);
    // The S3 credentials live in the configuration JSON, so the whole column is masked.
    Event::assertDispatched(ActivityLogged::class, function (ActivityLogged $e) {
        $properties = json_encode($e->model->properties);

        return $e->is('audit:backupHost.update')
            && !str_contains($properties, 'test-secret')
            && !str_contains($properties, 'rotated-secret');
    });

    livewire(EditBackupHost::class, ['record' => $backupHost->getKey()])
        ->callAction(DeleteAction::class);
    $this->assertActivityFor('audit:backupHost.delete', $this->admin, $backupHost);
});

it('logs database host create, update, and delete', function (): void {
    fakeRemoteDbForActivityTests();

    livewire(CreateDatabaseHost::class)
        ->fillForm([
            'host' => '127.0.0.1',
            'port' => 3306,
            'name' => 'audited-mysql',
            'username' => 'pelicanuser',
            'password' => 'secret1234',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $databaseHost = DatabaseHost::query()->where('name', 'audited-mysql')->firstOrFail();
    $this->assertActivityFor('audit:databaseHost.create', $this->admin, $databaseHost);

    livewire(EditDatabaseHost::class, ['record' => $databaseHost->getKey()])
        ->fillForm(['name' => 'renamed-mysql'])
        ->call('save')
        ->assertHasNoFormErrors();
    $this->assertActivityFor('audit:databaseHost.update', $this->admin, $databaseHost);

    livewire(EditDatabaseHost::class, ['record' => $databaseHost->getKey()])
        ->callAction(DeleteAction::class);
    $this->assertActivityFor('audit:databaseHost.delete', $this->admin, $databaseHost);
});

it('logs webhook create, update, and delete', function (): void {
    livewire(CreateWebhookConfiguration::class)
        ->fillForm([
            'name' => 'Notifier',
            'description' => 'Notifies on new servers',
            'endpoint' => 'https://discord.com/api/webhooks/123/pathsecret?token=abc123',
            'events' => ['eloquent.created: ' . Server::class],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $webhook = WebhookConfiguration::query()->where('name', 'Notifier')->firstOrFail();
    $this->assertActivityFor('audit:webhook.create', $this->admin, $webhook);
    // The logged endpoint is stripped to its origin, so path and query-string secrets stay out.
    Event::assertDispatched(ActivityLogged::class, function (ActivityLogged $e) {
        return $e->is('audit:webhook.create')
            && $e->model->properties['endpoint'] === 'https://discord.com'
            && !str_contains(json_encode($e->model->properties), 'abc123')
            && !str_contains(json_encode($e->model->properties), 'pathsecret');
    });

    livewire(EditWebhookConfiguration::class, ['record' => $webhook->getKey()])
        ->fillForm(['name' => 'Renamed Hook', 'endpoint' => 'https://user:pass@example.org/hook2?token=newsecret'])
        ->call('save')
        ->assertHasNoFormErrors();
    $this->assertActivityFor('audit:webhook.update', $this->admin, $webhook);
    // buildDiff() must sanitize both sides of an endpoint change.
    Event::assertDispatched(ActivityLogged::class, function (ActivityLogged $e) {
        if (!$e->is('audit:webhook.update')) {
            return false;
        }
        $properties = json_encode($e->model->properties);

        return $e->model->properties['changes']['endpoint'] === ['old' => 'https://discord.com', 'new' => 'https://example.org']
            && !str_contains($properties, 'pathsecret')
            && !str_contains($properties, 'newsecret')
            && !str_contains($properties, 'abc123')
            && !str_contains($properties, 'user:pass');
    });

    livewire(EditWebhookConfiguration::class, ['record' => $webhook->getKey()])
        ->callAction(DeleteAction::class);
    $this->assertActivityFor('audit:webhook.delete', $this->admin, $webhook);
});

it('deletes databases from the database host relation manager through the management service', function (): void {
    $server = Server::factory()->withNode()->create();
    $databaseHost = DatabaseHost::factory()->create();
    $database = Database::factory()->create(['database_host_id' => $databaseHost->id, 'server_id' => $server->id]);

    // The service drops the database on the host and logs server:database.delete.
    $this->mock(DatabaseManagementService::class)
        ->shouldReceive('delete')->once()->withArgs(fn (Database $arg) => $arg->is($database))->andReturnTrue();

    livewire(DatabasesRelationManager::class, ['ownerRecord' => $databaseHost, 'pageClass' => EditDatabaseHost::class])
        ->callAction(TestAction::make('delete')->table($database));
});

it('logs one event per record on bulk delete', function (): void {
    $mounts = collect(['One', 'Two'])->map(fn ($name) => Mount::query()->create([
        'uuid' => Str::uuid()->toString(),
        'name' => "Bulk Mount $name",
        'source' => "/mnt/bulk-$name",
        'target' => "/srv/bulk-$name",
        'read_only' => false,
        'user_mountable' => false,
    ]));

    livewire(ListMounts::class)
        ->selectTableRecords($mounts->pluck('id')->all())
        ->callAction(TestAction::make('exclude_bulk_delete')->table()->bulk());

    $mounts->each(function (Mount $mount): void {
        $this->assertDatabaseMissing('mounts', ['id' => $mount->id]);
        $this->assertActivityFor('audit:mount.delete', $this->admin, $mount);
    });
});

it('logs an admin api key delete to the owner\'s feed as well as the audit trail', function (): void {
    $owner = User::factory()->create();
    $apiKey = ApiKey::factory()->create(['user_id' => $owner->id, 'key_type' => ApiKey::TYPE_ACCOUNT]);

    $component = livewire(EditUser::class, ['record' => $owner->getKey()]);
    $item = array_key_first($component->get('data.api_keys'));

    $component->callFormComponentAction('api_keys', 'delete', arguments: ['item' => $item]);

    $this->assertDatabaseMissing('api_keys', ['id' => $apiKey->id]);
    $this->assertActivityFor('user:api-key.delete', $this->admin, $owner, $apiKey);
    $this->assertActivityFor('audit:apiKey.delete', $this->admin, $apiKey);
});

<?php

use App\Enums\RolePermissionModels;
use App\Extensions\BackupAdapter\Schemas\S3BackupSchema;
use App\Filament\Admin\Resources\BackupHosts\Pages\CreateBackupHost;
use App\Filament\Admin\Resources\BackupHosts\Pages\EditBackupHost;
use App\Filament\Admin\Resources\BackupHosts\Pages\ListBackupHosts;
use App\Filament\Admin\Resources\BackupHosts\Pages\ViewBackupHost;
use App\Filament\Admin\Resources\BackupHosts\RelationManagers\BackupsRelationManager;
use App\Models\Backup;
use App\Models\BackupHost;
use App\Models\Node;
use App\Models\Role;
use App\Models\User;
use Aws\MockHandler;
use Aws\Result;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);
});
afterEach(fn () => Filament::setCurrentPanel(null));

it('can create an s3 backup host', function (): void {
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

    $this->assertDatabaseHas('backup_hosts', ['name' => 'S3 Host', 'schema' => 's3']);
});

it('gives the s3 configuration fields their default state once the schema is picked', function (): void {
    livewire(CreateBackupHost::class)
        ->set('data.schema', 's3')
        ->assertSet('data.configuration.use_path_style_endpoint', false)
        ->assertSet('data.configuration.use_presigned_requests', false)
        ->fillForm([
            'name' => 'S3 Host',
            'configuration.region' => 'us-east-1',
            'configuration.key' => 'test-key',
            'configuration.secret' => 'test-secret',
            'configuration.bucket' => 'test-bucket',
            'configuration.endpoint' => 'https://s3.example.com',
            'configuration.use_path_style_endpoint' => true,
            'configuration.use_presigned_requests' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(BackupHost::query()->where('name', 'S3 Host')->firstOrFail()->configuration)
        ->toMatchArray(['use_path_style_endpoint' => true, 'use_presigned_requests' => true]);
});

it('validates required fields when creating a backup host', function (): void {
    livewire(CreateBackupHost::class)
        ->fillForm(['schema' => 's3'])
        ->call('create')
        ->assertHasFormErrors(['name' => 'required']);
});

it('can edit a backup host', function (): void {
    $backupHost = BackupHost::factory()->create();

    livewire(EditBackupHost::class, ['record' => $backupHost->getKey()])
        ->fillForm(['name' => 'Renamed Host'])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('backup_hosts', ['id' => $backupHost->id, 'name' => 'Renamed Host']);
});

it('can delete a backup host', function (): void {
    // The delete action hides when only one backup host exists.
    [$backupHost] = BackupHost::factory(2)->create();

    livewire(EditBackupHost::class, ['record' => $backupHost->getKey()])
        ->callAction(DeleteAction::class);

    $this->assertDatabaseMissing('backup_hosts', ['id' => $backupHost->id]);
});

it('non root admin without permission cannot create backup hosts', function (): void {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    // Egg permission is on purpose, we check the wrong permissions.
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Egg->viewAny(), 'web'));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(CreateBackupHost::class)->assertForbidden();
});

it('stores the presigned requests toggle on an s3 backup host', function (): void {
    livewire(CreateBackupHost::class)
        ->fillForm([
            'name' => 'Hetzner Host',
            'schema' => 's3',
            'configuration.region' => 'fsn1',
            'configuration.key' => 'test-key',
            'configuration.secret' => 'test-secret',
            'configuration.bucket' => 'test-bucket',
            'configuration.endpoint' => 'https://fsn1.your-objectstorage.com',
            'configuration.use_presigned_requests' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(BackupHost::where('name', 'Hetzner Host')->firstOrFail()->configuration['use_presigned_requests'])->toBeTrue();
});

it('signs s3 requests with query string auth only when presigned requests are enabled', function (bool $presigned): void {
    $backupHost = BackupHost::factory()->make(['schema' => 's3', 'configuration' => [
        'region' => 'us-east-1',
        'key' => 'test-key',
        'secret' => 'test-secret',
        'bucket' => 'test-bucket',
        'endpoint' => 'https://s3.example.com',
        'use_presigned_requests' => $presigned,
    ]]);

    $client = (fn () => $this->createClient($backupHost))->call(app(S3BackupSchema::class));
    $client->getHandlerList()->setHandler($mock = new MockHandler([new Result()]));

    $client->deleteObject(['Bucket' => 'test-bucket', 'Key' => 'backup.tar.gz']);

    $request = $mock->getLastRequest();
    expect(str_contains($request->getUri()->getQuery(), 'X-Amz-Signature='))->toBe($presigned)
        ->and($request->hasHeader('Authorization'))->toBe(!$presigned);
})->with([true, false]);

function nodeRestrictedBackupHostAdmin(Node $node, bool $unrestricted = false): User
{
    $role = Role::factory()->create(['name' => 'Backup host admin', 'guard_name' => 'web']);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        RolePermissionModels::BackupHost->viewAny(),
        RolePermissionModels::BackupHost->view(),
        RolePermissionModels::BackupHost->create(),
        RolePermissionModels::BackupHost->update(),
        RolePermissionModels::BackupHost->delete(),
    ]));
    if (!$unrestricted) {
        $role->nodes()->sync([$node->id]);
    }

    [$user] = generateTestAccount();
    $user->syncRoles($role);

    return $user;
}

it('does not let a node-restricted admin change or delete the global backup host', function (): void {
    $global = BackupHost::factory()->create();
    $user = nodeRestrictedBackupHostAdmin(Node::factory()->create());

    expect($user->can('view', $global))->toBeTrue()
        ->and($user->can('update', $global))->toBeFalse()
        ->and($user->can('delete', $global))->toBeFalse()
        ->and($user->can('replicate', $global))->toBeFalse();

    $this->actingAs($user);
    livewire(EditBackupHost::class, ['record' => $global->getKey()])->assertForbidden();
});

it('lets an admin without node restrictions change the global backup host', function (): void {
    $global = BackupHost::factory()->create();
    $user = nodeRestrictedBackupHostAdmin(Node::factory()->create(), unrestricted: true);

    expect($user->can('update', $global))->toBeTrue()
        ->and($user->can('delete', $global))->toBeTrue();
});

it('lets a node-restricted admin change a backup host on their own node', function (): void {
    $node = Node::factory()->create();
    $backupHost = BackupHost::factory()->create();
    $backupHost->nodes()->sync([$node->id]);

    $this->actingAs(nodeRestrictedBackupHostAdmin($node));
    livewire(EditBackupHost::class, ['record' => $backupHost->getKey()])
        ->fillForm(['name' => 'Renamed Host'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($backupHost->refresh()->name)->toBe('Renamed Host');
});

it('requires a node-restricted admin to link a backup host to a node', function (): void {
    $node = Node::factory()->create();
    $this->actingAs(nodeRestrictedBackupHostAdmin($node));

    livewire(CreateBackupHost::class)
        ->fillForm(['name' => 'Global Host', 'schema' => 'wings', 'node_ids' => []])
        ->call('create')
        ->assertHasFormErrors(['node_ids' => 'required']);

    $this->assertDatabaseMissing('backup_hosts', ['name' => 'Global Host']);
});

it('does not let a node-restricted admin unlink every node from a backup host', function (): void {
    $node = Node::factory()->create();
    $backupHost = BackupHost::factory()->create();
    $backupHost->nodes()->sync([$node->id]);

    $this->actingAs(nodeRestrictedBackupHostAdmin($node));
    livewire(EditBackupHost::class, ['record' => $backupHost->getKey()])
        ->fillForm(['node_ids' => []])
        ->call('save')
        ->assertHasFormErrors(['node_ids' => 'required']);

    expect($backupHost->nodes()->pluck('nodes.id')->all())->toBe([$node->id]);
});

it('lists only the backup hosts of a node-restricted admin\'s nodes', function (): void {
    [$node, $sharedNode, $nodeWithoutHost] = Node::factory(3)->create();

    $global = BackupHost::factory()->create();
    $own = BackupHost::factory()->create();
    $own->nodes()->sync([$node->id]);
    $foreign = BackupHost::factory()->create();
    $foreign->nodes()->sync([Node::factory()->create()->id]);
    $shared = BackupHost::factory()->create();
    $shared->nodes()->sync([$sharedNode->id, Node::factory()->create()->id]);

    // The admin's node without a host of its own backs up to the global host.
    $user = nodeRestrictedBackupHostAdmin($node);
    $user->roles->first()->nodes()->attach([$sharedNode->id, $nodeWithoutHost->id]);

    $this->actingAs($user);
    livewire(ListBackupHosts::class)
        ->assertCanSeeTableRecords([$global, $own])
        ->assertCanNotSeeTableRecords([$foreign, $shared]);

    expect($user->can('view', $global))->toBeTrue()
        ->and($user->can('view', $own))->toBeTrue()
        ->and($user->can('view', $foreign))->toBeFalse()
        ->and($user->can('view', $shared))->toBeFalse();
});

it('hides the global backup host when every node of a node-restricted admin has its own host', function (): void {
    $node = Node::factory()->create();
    $global = BackupHost::factory()->create();
    $own = BackupHost::factory()->create();
    $own->nodes()->sync([$node->id]);

    $user = nodeRestrictedBackupHostAdmin($node);

    expect($user->can('view', $global))->toBeFalse();

    $this->actingAs($user);
    livewire(ListBackupHosts::class)
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$global]);
    livewire(ViewBackupHost::class, ['record' => $global->getKey()])->assertNotFound();
});

it('shows the global backup host to a node-restricted admin without its credentials', function (): void {
    $global = BackupHost::factory()->create(['schema' => 's3', 'configuration' => [
        'region' => 'us-east-1',
        'key' => 'global-access-key',
        'secret' => 'global-secret-key',
        'bucket' => 'global-bucket',
        'endpoint' => 'https://s3.example.com',
    ]]);

    $this->actingAs(nodeRestrictedBackupHostAdmin(Node::factory()->create()));
    $page = livewire(ViewBackupHost::class, ['record' => $global->getKey()])
        ->assertOk()
        ->assertSet('data.name', $global->name);

    // Not in the form's data either, which is sent to the browser.
    expect($page->get('data.configuration.secret'))->toBeNull()
        ->and($page->get('data.configuration.key'))->toBeNull()
        ->and($page->html(stripInitialData: false))->not->toContain('global-secret-key')
        ->not->toContain('global-access-key');
});

it('shows the credentials of a backup host to an admin who may change it', function (): void {
    $backupHost = BackupHost::factory()->create(['schema' => 's3', 'configuration' => [
        'region' => 'us-east-1',
        'key' => 'own-access-key',
        'secret' => 'own-secret-key',
        'bucket' => 'own-bucket',
        'endpoint' => 'https://s3.example.com',
    ]]);

    livewire(EditBackupHost::class, ['record' => $backupHost->getKey()])
        ->assertSet('data.configuration.secret', 'own-secret-key');
});

it('lists only the backups of a node-restricted admin\'s nodes on the global backup host', function (): void {
    $node = Node::factory()->create();
    $global = BackupHost::factory()->create();

    $ownBackup = Backup::factory()->create(['server_id' => createServerModel(['node_id' => $node->id])->id, 'backup_host_id' => $global->id]);
    $foreignBackup = Backup::factory()->create(['server_id' => createServerModel()->id, 'backup_host_id' => $global->id]);

    // Backups are listed in the admin panel to those who may create servers from them.
    $user = nodeRestrictedBackupHostAdmin($node);
    $user->roles->first()->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Server->create(), 'web'));

    $this->actingAs($user);
    livewire(BackupsRelationManager::class, ['ownerRecord' => $global, 'pageClass' => ViewBackupHost::class])
        ->assertCanSeeTableRecords([$ownBackup])
        ->assertCanNotSeeTableRecords([$foreignBackup]);
});

it('counts only the backups of a node-restricted admin\'s nodes on the global backup host', function (): void {
    $node = Node::factory()->create();
    $global = BackupHost::factory()->create();

    Backup::factory()->create(['server_id' => createServerModel(['node_id' => $node->id])->id, 'backup_host_id' => $global->id]);
    Backup::factory(2)->create(['server_id' => createServerModel()->id, 'backup_host_id' => $global->id]);

    $this->actingAs(nodeRestrictedBackupHostAdmin($node));
    livewire(ListBackupHosts::class)
        ->assertTableColumnStateSet('backups_count', 1, $global);
});

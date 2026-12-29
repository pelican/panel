<?php

use App\Enums\RolePermissionModels;
use App\Filament\Admin\Resources\DatabaseHosts\Pages\EditDatabaseHost;
use App\Filament\Admin\Resources\DatabaseHosts\RelationManagers\DatabasesRelationManager as HostDatabasesRelationManager;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Filament\Admin\Resources\Servers\RelationManagers\DatabasesRelationManager as ServerDatabasesRelationManager;
use App\Models\Database;
use App\Models\DatabaseHost;
use App\Models\Node;
use App\Models\User;
use Filament\Facades\Filament;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel(Filament::getPanel('admin')));
afterEach(fn () => Filament::setCurrentPanel(null));

function giveDatabasePermissions(User $user): User
{
    $model = RolePermissionModels::Database;

    $user->roles->first()->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), [
        $model->viewAny(), $model->view(), $model->create(), $model->update(), $model->delete(),
    ]));

    return $user->refresh();
}

it('shows the databases of a database host to an admin with database permissions, limited to their nodes', function (): void {
    $node = Node::factory()->create();
    $host = DatabaseHost::factory()->create();
    $host->nodes()->sync([$node->id]);
    $own = Database::factory()->create(['server_id' => createServerModel(['node_id' => $node->id])->id, 'database_host_id' => $host->id]);
    $foreign = Database::factory()->create(['server_id' => createServerModel()->id, 'database_host_id' => $host->id]);

    $user = giveDatabasePermissions(nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, $node));
    $this->actingAs($user);

    expect(HostDatabasesRelationManager::canViewForRecord($host, EditDatabaseHost::class))->toBeTrue()
        ->and($user->can('view', $own))->toBeTrue()
        ->and($user->can('update', $foreign))->toBeFalse()
        ->and($user->can('delete', $foreign))->toBeFalse();

    livewire(HostDatabasesRelationManager::class, ['ownerRecord' => $host, 'pageClass' => EditDatabaseHost::class])
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$foreign]);
});

it('shows the databases of a server to an admin with database permissions', function (): void {
    $node = Node::factory()->create();
    $server = createServerModel(['node_id' => $node->id]);
    $database = Database::factory()->create(['server_id' => $server->id, 'database_host_id' => DatabaseHost::factory()->create()->id]);

    $this->actingAs(giveDatabasePermissions(nodeRestrictedAdmin(RolePermissionModels::Server, $node)));

    expect(ServerDatabasesRelationManager::canViewForRecord($server, EditServer::class))->toBeTrue();

    livewire(ServerDatabasesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
        ->assertCanSeeTableRecords([$database]);
});

it('hides the databases tab from an admin without database permissions', function (): void {
    $node = Node::factory()->create();
    $host = DatabaseHost::factory()->create();
    $server = createServerModel(['node_id' => $node->id]);

    $this->actingAs(nodeRestrictedAdmin(RolePermissionModels::DatabaseHost, $node));
    expect(HostDatabasesRelationManager::canViewForRecord($host, EditDatabaseHost::class))->toBeFalse();

    $this->actingAs(nodeRestrictedAdmin(RolePermissionModels::Server, $node));
    expect(ServerDatabasesRelationManager::canViewForRecord($server, EditServer::class))->toBeFalse();
});

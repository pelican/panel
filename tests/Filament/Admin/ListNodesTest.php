<?php

use App\Enums\RolePermissionModels;
use App\Filament\Admin\Resources\Nodes\Pages\ListNodes;
use App\Livewire\NodeClientConnectivity;
use App\Livewire\NodeSystemInformation;
use App\Models\Node;
use App\Models\Role;
use App\Models\Server;
use Filament\Actions\CreateAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

// These tables live on the admin panel; without this the default 'app' panel is
// used and the resources' action urls fail to resolve.
beforeEach(fn () => Filament::setCurrentPanel(Filament::getPanel('admin')));
afterEach(fn () => Filament::setCurrentPanel(null));

it('root admin can see all nodes', function (): void {
    [$admin] = generateTestAccount([]);
    $admin = $admin->syncRoles(Role::getRootAdmin());
    $nodes = Node::all();

    $this->actingAs($admin);
    livewire(ListNodes::class)
        ->assertSuccessful()
        ->assertCountTableRecords($nodes->count())
        ->assertCanSeeTableRecords($nodes);
});

it('non root admin cannot see any nodes', function (): void {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    // Egg Permission is on purpose, we check the wrong permissions.
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Egg->viewAny(), 'web'));
    [$user] = generateTestAccount();

    $this->actingAs($user);
    livewire(ListNodes::class)
        ->assertForbidden();
});

it('non root admin with permissions can see nodes', function (): void {
    $role = Role::factory()->create(['name' => 'Node Viewer', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Node->viewAny(), 'web'));

    [$user] = generateTestAccount();
    $nodes = Node::all();
    $user = $user->syncRoles($role);

    $this->actingAs($user);
    livewire(ListNodes::class)
        ->assertSuccessful()
        ->assertCountTableRecords($nodes->count())
        ->assertCanSeeTableRecords($nodes);
});

it('stops refreshing the node health cells once the admin loses the node', function (string $component, bool $lazy): void {
    Http::fake(['*' => Http::response(['version' => '1.0.0'])]);

    $role = Role::factory()->create(['name' => 'Node Viewer', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Node->viewAny(), 'web'));

    [$user] = generateTestAccount();
    $user = $user->syncRoles($role);
    $node = Node::factory()->create();
    $other = Node::factory()->create();

    $this->actingAs($user);

    // The list embeds the cells lazily, so the browser first holds a placeholder and then the cell itself.
    $cell = livewire($component, ['node' => $node, 'lazy' => $lazy])->assertSuccessful();

    // The role is now limited to another node. A later request loads the user anew.
    $role->nodes()->attach($other);
    $this->actingAs($user->fresh());

    $cell->call('$refresh')->assertNotFound();
})->with([[NodeSystemInformation::class], [NodeClientConnectivity::class]])->with([false, true]);

it('does not load the node health cells without access to the node list', function (string $component): void {
    Http::fake(['*' => Http::response(['version' => '1.0.0'])]);

    [$user] = generateTestAccount();

    $this->actingAs($user);

    livewire($component, ['node' => Node::factory()->create()])->assertNotFound();
})->with([[NodeSystemInformation::class], [NodeClientConnectivity::class]]);

it('displays the create button in the table instead of the header when 0 nodes', function (): void {
    [$admin] = generateTestAccount([]);
    $admin = $admin->syncRoles(Role::getRootAdmin());

    // Nuke servers & nodes
    Server::truncate();
    Node::truncate();

    $this->actingAs($admin);
    livewire(ListNodes::class)
        ->assertSuccessful()
        ->assertHeaderMissing(CreateAction::class)
        ->assertActionExists(TestAction::make('create')->table());
});

<?php

use App\Enums\RolePermissionModels;
use App\Filament\Admin\Resources\Mounts\Pages\CreateMount;
use App\Filament\Admin\Resources\Mounts\Pages\EditMount;
use App\Filament\Admin\Resources\Mounts\Pages\ListMounts;
use App\Filament\Admin\Resources\Mounts\Pages\ViewMount;
use App\Models\Mount;
use App\Models\Node;
use App\Models\Role;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);
});
afterEach(fn () => Filament::setCurrentPanel(null));

it('can create a mount', function (): void {
    livewire(CreateMount::class)
        ->fillForm([
            'name' => 'Test Mount',
            'source' => '/mnt/test-source',
            'target' => '/srv/test-target',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('mounts', [
        'name' => 'Test Mount',
        'source' => '/mnt/test-source',
        'target' => '/srv/test-target',
    ]);
});

it('validates required fields when creating a mount', function (): void {
    livewire(CreateMount::class)
        ->fillForm([
            'name' => 'Test Mount',
            'target' => '/srv/test-target',
        ])
        ->call('create')
        ->assertHasFormErrors(['source' => 'required']);

    $this->assertDatabaseMissing('mounts', ['name' => 'Test Mount']);
});

it('can edit a mount', function (): void {
    $mount = Mount::query()->create([
        'uuid' => Str::uuid()->toString(),
        'name' => 'Original Mount',
        'source' => '/mnt/original',
        'target' => '/srv/original',
        'read_only' => false,
        'user_mountable' => false,
    ]);

    livewire(EditMount::class, ['record' => $mount->getKey()])
        ->fillForm(['name' => 'Renamed Mount'])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('mounts', ['id' => $mount->id, 'name' => 'Renamed Mount']);
});

it('can delete a mount', function (): void {
    $mount = Mount::query()->create([
        'uuid' => Str::uuid()->toString(),
        'name' => 'Doomed Mount',
        'source' => '/mnt/doomed',
        'target' => '/srv/doomed',
        'read_only' => false,
        'user_mountable' => false,
    ]);

    livewire(EditMount::class, ['record' => $mount->getKey()])
        ->callAction(DeleteAction::class);

    $this->assertDatabaseMissing('mounts', ['id' => $mount->id]);
});

it('non root admin without permission cannot create mounts', function (): void {
    $role = Role::factory()->create(['name' => 'Egg Viewer', 'guard_name' => 'web']);
    // Egg permission is on purpose, we check the wrong permissions.
    $role->givePermissionTo(Permission::findOrCreate(RolePermissionModels::Egg->viewAny(), 'web'));
    [$user] = generateTestAccount();
    $user->syncRoles($role);

    $this->actingAs($user);
    livewire(CreateMount::class)->assertForbidden();
});

/**
 * @param  Node[]  $nodes
 */
function createNodeLinkedMount(string $name, array $nodes = []): Mount
{
    $mount = Mount::query()->create([
        'uuid' => Str::uuid()->toString(),
        'name' => $name,
        'source' => "/mnt/$name",
        'target' => "/srv/$name",
    ]);
    $mount->nodes()->sync(array_map(fn (Node $node) => $node->id, $nodes));

    return $mount;
}

it('lets a node-restricted admin view but not change or delete a global mount', function (): void {
    $global = createNodeLinkedMount('global');
    $user = nodeRestrictedAdmin(RolePermissionModels::Mount, Node::factory()->create());

    expect($user->can('view', $global))->toBeTrue()
        ->and($user->can('update', $global))->toBeFalse()
        ->and($user->can('delete', $global))->toBeFalse()
        ->and($user->can('replicate', $global))->toBeFalse();

    $this->actingAs($user);
    livewire(ViewMount::class, ['record' => $global->getKey()])->assertOk();
    livewire(EditMount::class, ['record' => $global->getKey()])->assertForbidden();
});

it('lists only the mounts of a node-restricted admin\'s nodes', function (): void {
    [$node, $otherNode] = Node::factory(2)->create();

    $global = createNodeLinkedMount('global');
    $own = createNodeLinkedMount('own', [$node]);
    $foreign = createNodeLinkedMount('foreign', [$otherNode]);
    $shared = createNodeLinkedMount('shared', [$node, $otherNode]);

    $user = nodeRestrictedAdmin(RolePermissionModels::Mount, $node);

    $this->actingAs($user);
    livewire(ListMounts::class)
        ->assertCanSeeTableRecords([$global, $own])
        ->assertCanNotSeeTableRecords([$foreign, $shared]);

    expect($user->can('update', $own))->toBeTrue()
        ->and($user->can('view', $foreign))->toBeFalse()
        ->and($user->can('view', $shared))->toBeFalse();
});

it('requires a node-restricted admin to link a mount to a node', function (): void {
    $this->actingAs(nodeRestrictedAdmin(RolePermissionModels::Mount, Node::factory()->create()));

    livewire(CreateMount::class)
        ->fillForm([
            'name' => 'Global Mount',
            'source' => '/mnt/global',
            'target' => '/srv/global',
            'nodes' => [],
        ])
        ->call('create')
        ->assertHasFormErrors(['nodes' => 'required']);

    $this->assertDatabaseMissing('mounts', ['name' => 'Global Mount']);
});

it('does not let a node-restricted admin unlink every node from a mount', function (): void {
    $node = Node::factory()->create();
    $mount = createNodeLinkedMount('own', [$node]);

    $this->actingAs(nodeRestrictedAdmin(RolePermissionModels::Mount, $node));
    livewire(EditMount::class, ['record' => $mount->getKey()])
        ->fillForm(['nodes' => []])
        ->call('save')
        ->assertHasFormErrors(['nodes' => 'required']);

    expect($mount->nodes()->pluck('nodes.id')->all())->toBe([$node->id]);
});

it('does not let a node-restricted admin bulk delete a global mount', function (): void {
    $global = createNodeLinkedMount('global');

    $this->actingAs(nodeRestrictedAdmin(RolePermissionModels::Mount, Node::factory()->create()));
    livewire(ListMounts::class)
        ->selectTableRecords([$global->id])
        ->callAction(TestAction::make('exclude_bulk_delete')->table()->bulk());

    $this->assertDatabaseHas('mounts', ['id' => $global->id]);
});

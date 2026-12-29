<?php

use App\Enums\ComponentPosition;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Admin\Resources\Users\UserResource;
use App\Models\Role;
use App\Models\Server;
use App\Traits\Filament\CanCustomizeFormComponents;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Schema;

use function Pest\Livewire\livewire;

function resetCustomFormComponents(string ...$classes): void
{
    foreach ($classes as $class) {
        (fn () => static::$customFormComponents = [])->bindTo(null, $class)();
    }
}

/** @return array<?string> */
function childNames(Component $component): array
{
    return array_map(fn ($child) => $child instanceof Field ? $child->getName() : null, $component->getDefaultChildComponents());
}

function fakeForm(): object
{
    return new class
    {
        use CanCustomizeFormComponents;

        public static function apply(Schema $schema): Schema
        {
            return self::applyCustomFormComponents($schema);
        }
    };
}

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$this->admin] = generateTestAccount();
    $this->admin->syncRoles(Role::getRootAdmin());
    $this->actingAs($this->admin);
});

afterEach(function (): void {
    resetCustomFormComponents(EditServer::class, UserResource::class, fakeForm()::class);
    Filament::setCurrentPanel(null);
});

it('renders and saves a plugin field added inside the feature limits of a server', function (): void {
    EditServer::registerCustomFormComponents('feature_limits', ComponentPosition::Append,
        TextInput::make('plugin_limit')
            ->label('Plugin Limit')
            ->numeric()
            ->dehydrated(false)
            ->afterStateHydrated(fn (TextInput $component, Server $record) => $component->state(cache("plugin_limit.$record->id", 0)))
            ->saveRelationshipsUsing(fn (Server $record, $state) => cache()->put("plugin_limit.$record->id", (int) $state)),
    );

    $server = Server::factory()->withNode()->create();

    livewire(EditServer::class, ['record' => $server->getKey()])
        ->assertFormFieldExists('plugin_limit')
        ->assertFormSet(['plugin_limit' => 0])
        ->fillForm(['plugin_limit' => 7, 'allocation_limit' => 0, 'database_limit' => 0])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(cache("plugin_limit.$server->id"))->toBe(7);
});

it('adds plugin fields to resource forms', function (): void {
    UserResource::registerCustomFormComponents('customization', ComponentPosition::Before, TextInput::make('plugin_field'));

    livewire(EditUser::class, ['record' => $this->admin->getKey()])
        ->assertFormFieldExists('plugin_field');
});

it('places components before, after and inside a keyed component and runs modifications', function (): void {
    $form = fakeForm();
    $form::registerCustomFormComponents('limits', ComponentPosition::Append, TextInput::make('appended'));
    $form::registerCustomFormComponents('limits', ComponentPosition::Prepend, TextInput::make('prepended'));
    $form::registerCustomFormComponents('limits', ComponentPosition::Before, TextInput::make('before'));
    $form::registerCustomFormComponents('limits', ComponentPosition::After, TextInput::make('after'));
    $form::modifyFormComponent('limits', fn (Fieldset $fieldset) => $fieldset->label('Changed'));

    $fieldset = Fieldset::make('Limits')->key('limits')->schema([TextInput::make('existing')]);
    $components = (fn () => $this->components)->call($form::apply(Schema::make()->components([
        TextInput::make('first'),
        Fieldset::make('Wrapper')->schema([$fieldset]),
    ])));

    expect($components)->toHaveCount(2)
        ->and(childNames($components[1]))->toBe(['before', null, 'after'])
        ->and(childNames($fieldset))->toBe(['prepended', 'existing', 'appended'])
        ->and($fieldset->getLabel())->toBe('Changed');
});

it('fails clearly when a key does not exist', function (): void {
    EditServer::registerCustomFormComponents('feature_limitz', ComponentPosition::Append, TextInput::make('plugin_limit'));

    $server = Server::factory()->withNode()->create();

    expect(fn () => livewire(EditServer::class, ['record' => $server->getKey()]))
        ->toThrow('No form component with key [feature_limitz] on ' . EditServer::class . '. Available keys: resource_limits, advanced_limits, feature_limits, docker_settings, server_actions');
});

it('leaves the form unchanged without registrations', function (): void {
    $schema = Schema::make()->components($components = [TextInput::make('name'), Fieldset::make('Limits')->key('limits')]);

    expect((fn () => $this->components)->call(fakeForm()::apply($schema)))->toBe($components);
});

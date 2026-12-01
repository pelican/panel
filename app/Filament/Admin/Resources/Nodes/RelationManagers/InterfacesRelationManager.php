<?php

namespace App\Filament\Admin\Resources\Nodes\RelationManagers;

use App\Enums\TablerIcon;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Services\Allocations\NetworkInterfaceAssignmentService;
use BackedEnum;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @method Node getOwnerRecord()
 */
class InterfacesRelationManager extends RelationManager
{
    protected static string $relationship = 'networkInterfaces';

    protected static string|BackedEnum|null $icon = TablerIcon::PlugConnected;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return trans('admin/node.interfaces.title');
    }

    public function table(Table $table): Table
    {
        $node = $this->getOwnerRecord();
        $networks = fn () => once(fn () => $node->dockerNetworks());

        $problem = function (NetworkInterface $record) use ($node, $networks): ?string {
            // Fetch first: this is what fills the cache, so checking it beforehand skipped
            // the request entirely and warnings never showed on a cold or expired cache.
            $available = $networks();

            // A concurrent request may have filled the cache while this one failed.
            if ($available === [] && cache()->has("nodes.$node->id.docker_networks")) {
                $available = (array) cache()->get("nodes.$node->id.docker_networks", []);
            }

            // An empty list on an unreachable node proves nothing, so only judge what it answered.
            if (!cache()->has("nodes.$node->id.docker_networks")) {
                return null;
            }

            return $record->problemAgainst($available[$record->network] ?? null);
        };

        return $table
            ->recordTitleAttribute('label')
            ->recordTitle(fn (NetworkInterface $interface) => $interface->label)
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['node', 'server.node']))
            ->checkIfRecordIsSelectableUsing(fn (NetworkInterface $interface) => $interface->server_id === null)
            ->paginationPageOptions([10, 20, 50, 100, 200, 500])
            ->heading(null)
            ->selectCurrentPageOnly()
            ->columns([
                TextColumn::make('id')
                    ->label(trans('admin/node.table.id'))
                    ->sortable()
                    ->toggleable()
                    ->toggledHiddenByDefault(),
                TextColumn::make('network')
                    ->label(trans('admin/node.interfaces.network'))
                    ->searchable()
                    ->sortable()
                    ->icon(fn (NetworkInterface $record) => $problem($record) ? TablerIcon::AlertTriangle : null)
                    ->color(fn (NetworkInterface $record) => $problem($record) ? 'warning' : null)
                    ->tooltip(fn (NetworkInterface $record) => $problem($record)),
                TextColumn::make('ipv4_address')
                    ->label(trans('admin/node.interfaces.ipv4_address'))
                    ->searchable()
                    ->sortable()
                    ->placeholder('-'),
                TextColumn::make('ipv6_address')
                    ->label(trans('admin/node.interfaces.ipv6_address'))
                    ->searchable()
                    ->sortable()
                    ->placeholder('-'),
                TextInputColumn::make('notes')
                    ->label(trans('admin/node.table.allocation_notes'))
                    ->placeholder(trans('admin/node.table.no_notes'))
                    // Inline column updates do not run the model policy on their own.
                    ->disabled(fn (NetworkInterface $record) => $this->isReadOnly() || user()?->cannot('update', $record)),
                TextColumn::make('server.name')
                    ->label(trans('admin/node.table.servers'))
                    ->placeholder(trans('admin/node.table.no_server'))
                    ->visibleFrom('md')
                    ->searchable()
                    ->url(fn (NetworkInterface $interface) => $interface->server && user()?->can('update', $interface->server) ? EditServer::getUrl(['record' => $interface->server]) : null),
            ])
            ->emptyStateHeading(trans('admin/node.interfaces.no_interfaces'))
            ->recordActions([
                DeleteAction::make()
                    ->authorize(fn () => user()?->can('delete', NetworkInterface::class))
                    ->visible(fn (NetworkInterface $interface) => $interface->server_id === null),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->createAnother(false)
                    ->icon(TablerIcon::Plus)
                    ->modalHeading(trans('admin/node.interfaces.create'))
                    ->tooltip(trans('admin/node.interfaces.create'))
                    ->authorize(fn () => user()?->can('create', NetworkInterface::class))
                    ->visible(fn () => !$this->isReadOnly())
                    ->schema(fn () => self::getCreateFormSchema($node))
                    ->action(function (array $data, NetworkInterfaceAssignmentService $service) use ($node) {
                        try {
                            $service->handle($node, $data);
                        } catch (Exception $exception) {
                            Notification::make()
                                ->title(trans('admin/node.interfaces.create_failed'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();

                            throw new Halt();
                        }
                    }),
                DeleteBulkAction::make()
                    ->authorize(fn () => user()?->can('delete', NetworkInterface::class))
                    ->authorizeIndividualRecords('delete')
                    ->hidden(fn () => $this->isReadOnly()),
            ]);
    }

    /**
     * @return Component[]
     */
    public static function getCreateFormSchema(Node $node, ?Server $server = null): array
    {
        return [
            Select::make('network')
                ->label(trans('admin/node.interfaces.network'))
                ->inlineLabel()
                ->options(fn () => collect($node->dockerNetworks())
                    ->mapWithKeys(fn (array $network) => [$network['name'] => $network['name']])
                    ->all())
                ->disableOptionWhen(fn (string $value) => $server !== null && $server->networkInterfaces()->where('network', $value)->exists())
                ->live()
                ->afterStateUpdated(function (Set $set) {
                    $set('ipv4_address', null);
                    $set('ipv6_address', null);
                })
                ->hintAction(
                    Action::make('hint_refresh')
                        ->hiddenLabel()
                        ->icon(TablerIcon::Refresh)
                        ->tooltip(trans('admin/node.refresh'))
                        ->action(fn () => $node->dockerNetworks(refresh: true))
                )
                ->required(),
            TextInput::make('ipv4_address')
                ->label(trans('admin/node.interfaces.ipv4_address'))
                ->inlineLabel()
                ->ipv4()
                ->live()
                ->visible(function (Get $get) use ($node): bool {
                    $network = $node->dockerNetworks()[$get('network')] ?? null;

                    return $network !== null && $network['ipv4_enabled'];
                })
                ->required(function (Get $get) use ($node): bool {
                    $network = $node->dockerNetworks()[$get('network')] ?? null;

                    return $network !== null && $network['ipv4_enabled'] && (!$network['ipv6_enabled'] || blank($get('ipv6_address')));
                })
                ->helperText(function (Get $get) use ($node): ?string {
                    $network = $node->dockerNetworks()[$get('network')] ?? null;
                    if (!$network || !$network['ipv4_range']) {
                        return null;
                    }

                    return trans('admin/node.interfaces.subnet_help', [
                        'subnet' => $network['ipv4_range'],
                        'gateway' => $network['ipv4_gateway'] ?: '-',
                    ]);
                }),
            TextInput::make('ipv6_address')
                ->label(trans('admin/node.interfaces.ipv6_address'))
                ->inlineLabel()
                ->ipv6()
                ->live()
                ->visible(function (Get $get) use ($node): bool {
                    $network = $node->dockerNetworks()[$get('network')] ?? null;

                    return $network !== null && $network['ipv6_enabled'];
                })
                ->required(function (Get $get) use ($node): bool {
                    $network = $node->dockerNetworks()[$get('network')] ?? null;

                    return $network !== null && $network['ipv6_enabled'] && (!$network['ipv4_enabled'] || blank($get('ipv4_address')));
                })
                ->helperText(function (Get $get) use ($node): ?string {
                    $network = $node->dockerNetworks()[$get('network')] ?? null;
                    if (!$network || !$network['ipv6_range']) {
                        return null;
                    }

                    return trans('admin/node.interfaces.subnet_help', [
                        'subnet' => $network['ipv6_range'],
                        'gateway' => $network['ipv6_gateway'] ?: '-',
                    ]);
                }),
            TextInput::make('notes')
                ->label(trans('admin/node.table.allocation_notes'))
                ->inlineLabel()
                ->maxLength(256),
        ];
    }
}

<?php

namespace App\Filament\Admin\Resources\Servers\RelationManagers;

use App\Enums\TablerIcon;
use App\Filament\Admin\Resources\Nodes\RelationManagers\InterfacesRelationManager as NodeInterfacesRelationManager;
use App\Models\NetworkInterface;
use App\Models\Server;
use App\Services\Allocations\NetworkInterfaceAssignmentService;
use BackedEnum;
use Exception;
use Filament\Actions\AssociateAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * @method Server getOwnerRecord()
 */
class InterfacesRelationManager extends RelationManager
{
    protected static string $relationship = 'networkInterfaces';

    protected static string|BackedEnum|null $icon = TablerIcon::PlugConnected;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return trans('admin/server.interfaces.title');
    }

    public function table(Table $table): Table
    {
        $server = $this->getOwnerRecord();
        $node = $server->node;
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
            ->heading(null)
            ->selectCurrentPageOnly()
            ->recordTitleAttribute('label')
            ->recordTitle(fn (NetworkInterface $interface) => $interface->label)
            ->inverseRelationship('server')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['node']))
            ->columns([
                TextColumn::make('network')
                    ->label(trans('admin/server.interfaces.network'))
                    ->searchable()
                    ->sortable()
                    ->icon(fn (NetworkInterface $record) => $problem($record) ? TablerIcon::AlertTriangle : null)
                    ->color(fn (NetworkInterface $record) => $problem($record) ? 'warning' : null)
                    ->tooltip(fn (NetworkInterface $record) => $problem($record)),
                TextColumn::make('ipv4_address')
                    ->label(trans('admin/server.interfaces.ipv4_address'))
                    ->searchable()
                    ->sortable()
                    ->placeholder('-'),
                TextColumn::make('ipv6_address')
                    ->label(trans('admin/server.interfaces.ipv6_address'))
                    ->searchable()
                    ->sortable()
                    ->placeholder('-'),
                TextInputColumn::make('notes')
                    ->label(trans('admin/server.notes'))
                    ->placeholder(trans('admin/server.no_notes'))
                    // Inline column updates do not run the model policy on their own.
                    ->disabled(fn (NetworkInterface $record) => $this->isReadOnly() || user()?->cannot('update', $record)),
            ])
            ->emptyStateHeading(trans('admin/server.interfaces.no_interfaces'))
            ->recordActions([
                DissociateAction::make()
                    ->authorize(fn () => user()?->can('detach', NetworkInterface::class))
                    ->tooltip(trans('admin/server.interfaces.remove'))
                    ->hidden(fn () => $this->isReadOnly())
                    ->action(function (NetworkInterface $interface, DissociateAction $action) {
                        $this->getOwnerRecord()->releaseNetworkInterfaces([$interface->id]);
                        $action->success();
                    }),
            ])
            ->toolbarActions([
                DissociateBulkAction::make()
                    ->authorize(fn () => user()?->can('detach', NetworkInterface::class))
                    ->authorizeIndividualRecords('detach')
                    ->hidden(fn () => $this->isReadOnly())
                    ->action(function (Collection $records, DissociateBulkAction $action) {
                        $this->getOwnerRecord()->releaseNetworkInterfaces($records->pluck('id')->all());
                        $action->success();
                    }),
                CreateAction::make()
                    ->authorize(fn () => user()?->can('create', NetworkInterface::class))
                    ->hidden(fn () => $this->isReadOnly())
                    ->hiddenLabel()
                    ->tooltip(trans('admin/server.interfaces.create'))
                    ->modalHeading(trans('admin/server.interfaces.create'))
                    ->icon(TablerIcon::Plus)
                    ->createAnother(false)
                    ->schema(fn () => NodeInterfacesRelationManager::getCreateFormSchema($this->getOwnerRecord()->node, $this->getOwnerRecord()))
                    ->action(function (array $data, NetworkInterfaceAssignmentService $service) {
                        try {
                            $service->handle($this->getOwnerRecord()->node, $data, $this->getOwnerRecord());
                        } catch (Exception $exception) {
                            Notification::make()
                                ->title(trans('admin/node.interfaces.create_failed'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();

                            throw new Halt();
                        }
                    }),
                AssociateAction::make()
                    ->authorize(fn () => user()?->can('attach', NetworkInterface::class))
                    ->hidden(fn () => $this->isReadOnly())
                    ->icon(TablerIcon::PlugConnected)
                    ->associateAnother(false)
                    ->preloadRecordSelect()
                    ->recordSelectOptionsQuery(fn (Builder $query) => $query
                        ->whereBelongsTo($this->getOwnerRecord()->node)
                        ->whereNull('server_id')
                        ->whereNotIn('network', $this->getOwnerRecord()->networkInterfaces()->pluck('network')))
                    ->recordSelectSearchColumns(['network', 'ipv4_address', 'ipv6_address'])
                    ->tooltip(trans('admin/server.interfaces.add'))
                    // Filament re-reads and saves without a guard, so two admins could claim
                    // the same interface; claim it with a conditional update instead.
                    ->action(function (array $data, AssociateAction $action) {
                        $server = $this->getOwnerRecord();
                        $id = (int) $data['recordId'];

                        $claimed = NetworkInterface::query()
                            ->whereKey($id)
                            ->whereBelongsTo($server->node)
                            ->whereNull('server_id')
                            ->update(['server_id' => $server->id]);

                        if (!$claimed) {
                            Notification::make()
                                ->title(trans('admin/server.interfaces.add_failed'))
                                ->body(trans('admin/server.interfaces.add_failed_body'))
                                ->danger()
                                ->send();
                        }

                        $action->success();
                    }),
            ]);
    }
}

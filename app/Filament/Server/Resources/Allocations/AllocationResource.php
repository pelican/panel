<?php

namespace App\Filament\Server\Resources\Allocations;

use App\Enums\ResourceLimit;
use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Exceptions\DisplayException;
use App\Facades\Activity;
use App\Filament\Server\Resources\Allocations\Pages\ListAllocations;
use App\Models\Allocation;
use App\Models\Server;
use App\Services\Allocations\FindAssignableAllocationService;
use App\Traits\Filament\BlockAccessInConflict;
use App\Traits\Filament\CanCustomizePages;
use App\Traits\Filament\CanCustomizeRelations;
use App\Traits\Filament\CanModifyTable;
use App\Traits\Filament\ThrottlesServerResources;
use BackedEnum;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\DetachAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;

class AllocationResource extends Resource
{
    use BlockAccessInConflict;
    use CanCustomizePages;
    use CanCustomizeRelations;
    use CanModifyTable;
    use ThrottlesServerResources;

    protected static ?string $model = Allocation::class;

    protected static ?int $navigationSort = 7;

    protected static string|BackedEnum|null $navigationIcon = TablerIcon::Network;

    /**
     * @throws Exception
     */
    public static function defaultTable(Table $table): Table
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        // Same answer for every row: an allocation's node is always the server's node.
        $canUpdateNode = fn () => once(fn () => user()?->can('update', $server->node));
        $hasSpareAllocations = fn () => once(fn () => $server->allocations()->count() > 1);

        return $table
            ->emptyStateDescription('')
            ->columns([
                TextColumn::make('ip')

                    ->label(trans('server/network.address'))
                    ->formatStateUsing(fn (Allocation $allocation) => $allocation->alias),
                TextColumn::make('alias')
                    ->hidden(),
                TextColumn::make('port')
                    ->label(trans('server/network.port'))
                    ->state(fn (Allocation $allocation) => $allocation->show_port ? $allocation->port : null)
                    ->placeholder(trans('server/network.port_hidden')),
                TextInputColumn::make('notes')
                    ->label(trans('server/network.notes'))
                    ->visibleFrom('sm')
                    ->disabled(fn () => !user()?->can(SubuserPermission::AllocationUpdate, $server))
                    ->placeholder(trans('server/network.no_notes')),
                IconColumn::make('primary')
                    ->icon(fn ($state) => match ($state) {
                        true => TablerIcon::StarFilled,
                        default => TablerIcon::Star,
                    })
                    ->color(fn ($state) => match ($state) {
                        true => 'warning',
                        default => 'gray',
                    })
                    ->tooltip(fn (Allocation $allocation) => $allocation->id === $server->allocation_id ? trans('server/network.primary') : trans('server/network.make_primary'))
                    ->action(fn (Allocation $allocation) => user()?->can(SubuserPermission::AllocationUpdate, $server) && $server->update(['allocation_id' => $allocation->id]))
                    ->default(fn (Allocation $allocation) => $allocation->id === $server->allocation_id)
                    ->label(trans('server/network.primary')),
                IconColumn::make('is_locked')
                    ->label(trans('server/network.locked'))
                    ->tooltip(trans('server/network.locked_helper'))
                    ->trueIcon(TablerIcon::Lock)
                    ->falseIcon(TablerIcon::LockOpen),
            ])
            ->recordActions([
                DetachAction::make()
                    ->visible(fn (Allocation $allocation) => (!$allocation->is_locked || $canUpdateNode()) && $hasSpareAllocations())

                    ->authorize(fn () => user()?->can(SubuserPermission::AllocationDelete, $server))
                    ->label(trans('server/network.delete'))
                    ->hiddenLabel()
                    ->tooltip(trans('server/network.delete'))
                    ->action(function (Allocation $allocation) use ($server) {
                        $server->releaseAllocations([$allocation->id], keepOne: true);

                        Activity::event('server:allocation.delete')
                            ->subject($allocation)
                            ->property('allocation', $allocation->address)
                            ->log();
                    }),
            ])
            ->toolbarActions([
                Action::make('add_allocation')
                    ->hiddenLabel()
                    ->icon(fn () => $server->allocation === null || $server->allocations()->count() >= $server->allocation_limit ? TablerIcon::NetworkOff : TablerIcon::Network)
                    ->authorize(fn () => user()?->can(SubuserPermission::AllocationCreate, $server))
                    ->tooltip(fn () => match (true) {
                        $server->allocation === null => trans('server/network.no_primary'),
                        $server->allocations()->count() >= $server->allocation_limit => trans('server/network.limit'),
                        default => trans('server/network.add'),
                    })
                    ->hidden(fn () => !config('panel.client_features.allocations.enabled'))
                    ->disabled(fn () => $server->allocation === null || $server->allocations()->count() >= $server->allocation_limit)
                    ->color(fn () => $server->allocation === null || $server->allocations()->count() >= $server->allocation_limit ? 'danger' : 'primary')
                    ->action(function (FindAssignableAllocationService $service) use ($server) {
                        static::throttle(ResourceLimit::AllocationCreate, $server);

                        Activity::event('server:allocation.create')->transaction(function ($log) use ($service, $server) {
                            // Serialize concurrent creates for this server so the limit check holds. This has to be the
                            // first query of the transaction, or MySQL counts from a snapshot taken before the lock.
                            $limit = $server->newQuery()->whereKey($server->getKey())->lockForUpdate()->value('allocation_limit');

                            throw_if($server->allocations()->count() >= $limit, new DisplayException(trans('server/network.limit')));

                            $allocation = $service->handle($server);

                            if (!$server->allocation_id) {
                                $server->update(['allocation_id' => $allocation->id]);
                            }

                            $log->subject($allocation)->property('allocation', $allocation->address);
                        });
                    }),
            ]);
    }

    /** @return array<string, PageRegistration> */
    public static function getDefaultPages(): array
    {
        return [
            'index' => ListAllocations::route('/'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return trans('server/network.title');
    }
}

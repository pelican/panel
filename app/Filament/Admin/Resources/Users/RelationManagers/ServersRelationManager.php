<?php

namespace App\Filament\Admin\Resources\Users\RelationManagers;

use App\Enums\ServerState;
use App\Enums\SuspendAction;
use App\Filament\Admin\Resources\Eggs\Pages\EditEgg;
use App\Filament\Admin\Resources\Nodes\Pages\EditNode;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Filament\Components\Actions\ViewConsoleAction;
use App\Models\Server;
use App\Models\User;
use App\Services\Servers\SuspensionService;
use App\Traits\Filament\AuthorizesOwnerRecord;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ServersRelationManager extends RelationManager
{
    use AuthorizesOwnerRecord;

    protected static string $relationship = 'servers';

    public function table(Table $table): Table
    {
        /** @var User $user */
        $user = $this->getOwnerRecord();

        // The bulk (un)suspend actions may only touch the user's servers on nodes the admin can target.
        $manageableServers = fn () => $user->servers()->whereIn('node_id', user()?->accessibleNodes()->pluck('id'));

        return $table
            ->heading(trans('admin/user.accessible_servers'))
            // Owned servers and the ones shared with the user as a subuser.
            ->query(fn () => Server::query()
                ->whereIn('node_id', user()?->accessibleNodes()->pluck('id'))
                ->where(fn (Builder $query) => $query
                    ->where('owner_id', $user->id)
                    ->orWhereHas('subusers', fn (Builder $query) => $query->where('user_id', $user->id))
                ))
            ->headerActions([
                Action::make('exclude_toggle_suspend')
                    ->authorize(fn () => user()?->can('update server'))
                    ->hidden(fn (): bool => $manageableServers()
                        ->where(fn (Builder $query) => $query->whereNot('status', ServerState::Suspended)->orWhereNull('status'))
                        ->count() === 0
                    )

                    ->label(trans('admin/server.suspend_all'))
                    ->color('warning')
                    ->action(function (SuspensionService $suspensionService) use ($manageableServers) {
                        $manageableServers()->get()->filter(fn ($server): bool => !$server->isSuspended())
                            ->each(fn ($server) => $suspensionService->handle($server, SuspendAction::Suspend));
                    }),
                Action::make('exclude_toggle_unsuspend')
                    ->authorize(fn () => user()?->can('update server'))
                    ->hidden(fn (): bool => $manageableServers()->where('status', ServerState::Suspended)->count() === 0)
                    ->label(trans('admin/server.unsuspend_all'))
                    ->color('primary')
                    ->action(function (SuspensionService $suspensionService) use ($manageableServers) {
                        $manageableServers()->get()->filter(fn ($server) => $server->isSuspended())
                            ->each(fn ($server) => $suspensionService->handle($server, SuspendAction::Unsuspend));
                    }),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'allocations',
                'egg',
                'node',
                'user',
                // ViewConsoleAction looks for the viewer's own subuser, the access column for the user's.
                'subusers' => fn ($query) => $query->whereIn('user_id', array_filter([user()?->id, $user->id])),
            ]))
            ->columns([
                TextColumn::make('name')
                    ->label(trans('admin/server.name'))
                    ->url(fn (Server $server) => user()?->can('update', $server) ? EditServer::getUrl(['record' => $server]) : null)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('access')
                    ->label(trans('admin/user.access'))
                    ->badge()
                    ->state(fn (Server $server) => $server->owner_id === $user->id ? trans('admin/server.owner') : trans('admin/user.subuser'))
                    ->color(fn (Server $server): string => $server->owner_id === $user->id ? 'primary' : 'gray')
                    ->tooltip(fn (Server $server) => $server->owner_id === $user->id ? null : trans_choice('admin/user.subuser_access', count($server->subusers->firstWhere('user_id', $user->id)->permissions ?? []), [
                        'owner' => $server->user->username,
                    ])),
                TextColumn::make('node.name')
                    ->label(trans('admin/server.node'))
                    ->url(fn (Server $server) => user()?->can('update', $server->node) ? EditNode::getUrl(['record' => $server->node]) : null)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('egg.name')
                    ->label(trans('admin/server.egg'))
                    ->url(fn (Server $server) => user()?->can('update', $server->egg) ? EditEgg::getUrl(['record' => $server->egg]) : null)
                    ->searchable()
                    ->sortable(),
                SelectColumn::make('allocation_id')
                    ->label(trans('admin/server.primary_allocation'))
                    ->hidden(fn (): bool => !user()?->can('update server')) // TODO: update to policy check (fn (Server $server) --> $server is empty)
                    ->disabled(fn (Server $server): bool => $server->allocations->count() <= 1 || !user()?->can('update', $server))
                    ->options(fn (Server $server) => $server->allocations->mapWithKeys(fn ($allocation): array => [$allocation->id => $allocation->address]))
                    ->selectablePlaceholder(fn (Server $server): bool => $server->allocations->count() <= 1)
                    ->placeholder(trans('admin/server.none'))
                    ->sortable(),
                TextColumn::make('allocation_id_readonly')
                    ->label(trans('admin/server.primary_allocation'))
                    ->hidden(fn () => user()?->can('update server')) // TODO: update to policy check (fn (Server $server) --> $server is empty)
                    ->state(fn (Server $server) => $server->allocation->address ?? trans('admin/server.none')),
                TextColumn::make('databases_count')
                    ->counts('databases')
                    ->label(trans('admin/server.databases'))
                    ->numeric()
                    ->sortable()
                    ->toggleable()
                    ->toggledHiddenByDefault(),
                TextColumn::make('backups_count')
                    ->counts('backups')
                    ->label(trans('admin/server.backups'))
                    ->numeric()
                    ->sortable()
                    ->toggleable()
                    ->toggledHiddenByDefault(),
            ])
            ->emptyStateHeading(trans('admin/server.no_servers'))
            ->recordActions([
                ViewConsoleAction::make(),
                EditAction::make()
                    ->url(fn (Server $server) => EditServer::getUrl(['record' => $server], panel: 'admin')),
            ]);
    }
}

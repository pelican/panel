<?php

namespace App\Filament\Admin\Resources\Eggs\RelationManagers;

use App\Filament\Admin\Resources\Nodes\Pages\EditNode;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Components\Actions\ViewConsoleAction;
use App\Models\Server;
use App\Traits\Filament\AuthorizesOwnerRecord;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ServersRelationManager extends RelationManager
{
    use AuthorizesOwnerRecord;

    protected static string $relationship = 'servers';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('servers')
            ->emptyStateDescription(trans('admin/egg.no_servers'))
            ->emptyStateHeading(trans('admin/egg.no_servers_help'))
            ->heading(trans('admin/egg.servers'))
            // Like the server list, admins only see the servers on the nodes they can access.
            ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('servers.node_id', user()?->accessibleNodes()->pluck('id'))->with([
                'node',
                'user.roles',
                // ViewConsoleAction only looks for the viewer's own subuser.
                'subusers' => fn ($query) => $query->where('user_id', user()?->id),
            ]))
            ->columns([
                TextColumn::make('user.username')
                    ->label(trans('admin/server.owner'))
                    ->url(fn (Server $server) => user()?->can('update', $server->user) ? EditUser::getUrl(['record' => $server->user]) : null)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('name')
                    ->label(trans('admin/server.name'))
                    ->url(fn (Server $server) => user()?->can('update', $server) ? EditServer::getUrl(['record' => $server]) : null)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('node.name')
                    ->label(trans('admin/server.node'))
                    ->url(fn (Server $server) => user()?->can('update', $server->node) ? EditNode::getUrl(['record' => $server->node]) : null)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('image')
                    ->label(trans('admin/server.docker_image'))
                    ->badge(),
                TextColumn::make('allocation.address')
                    ->label(trans('admin/server.primary_allocation'))
                    ->placeholder(trans('admin/server.none'))
                    ->sortable(),
            ])
            ->recordActions([
                ViewConsoleAction::make(),
                EditAction::make()
                    ->url(fn (Server $server) => EditServer::getUrl(['record' => $server], panel: 'admin')),
            ]);
    }
}

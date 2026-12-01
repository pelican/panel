<?php

namespace App\Filament\Server\Widgets;

use App\Models\Server;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class ServerInterfacesWidget extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $table
            ->heading(trans('server/network.interfaces'))
            ->query(fn (): Builder => $server->networkInterfaces()->where('node_id', $server->node_id)->getQuery())
            ->paginated(false)
            ->columns([
                TextColumn::make('network')
                    ->label(trans('server/network.network')),
                TextColumn::make('ipv4_address')
                    ->label(trans('server/network.ipv4_address'))
                    ->placeholder('-'),
                TextColumn::make('ipv6_address')
                    ->label(trans('server/network.ipv6_address'))
                    ->placeholder('-'),
                TextColumn::make('notes')
                    ->label(trans('server/network.notes'))
                    ->visibleFrom('sm')
                    ->placeholder(trans('server/network.no_notes')),
            ])
            ->emptyStateHeading(trans('server/network.no_interfaces'));
    }
}

<?php

namespace App\Filament\Server\Widgets;

use App\Enums\TablerIcon;
use App\Models\NetworkInterface;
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
        $node = $server->node;

        $problem = function (NetworkInterface $interface) use ($node): ?string {
            $available = $node->dockerNetworks();

            if (!cache()->has("nodes.$node->id.docker_networks")) {
                return null;
            }

            return $interface->problemAgainst($available[$interface->network] ?? null);
        };

        return $table
            ->heading(trans('server/network.interfaces'))
            ->query(fn (): Builder => $server->networkInterfaces()->where('node_id', $server->node_id)->getQuery())
            ->paginated(false)
            ->columns([
                TextColumn::make('network')
                    ->label(trans('server/network.network'))
                    ->icon(fn (NetworkInterface $interface) => $problem($interface) ? TablerIcon::AlertTriangle : null)
                    ->color(fn (NetworkInterface $interface) => $problem($interface) ? 'warning' : null)
                    ->tooltip(fn (NetworkInterface $interface) => $problem($interface)),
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

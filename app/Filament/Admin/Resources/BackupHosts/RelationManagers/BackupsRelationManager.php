<?php

namespace App\Filament\Admin\Resources\BackupHosts\RelationManagers;

use App\Eloquent\BackupQueryBuilder;
use App\Enums\TablerIcon;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Filament\Components\Tables\Columns\BytesColumn;
use App\Filament\Components\Tables\Columns\DateTimeColumn;
use App\Models\Backup;
use App\Traits\Filament\AuthorizesOwnerRecord;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class BackupsRelationManager extends RelationManager
{
    use AuthorizesOwnerRecord;

    protected static string $relationship = 'backups';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->heading(null)
            // A global host holds the backups of every node without a host of its own,
            // a node-restricted admin only sees those of their nodes.
            ->modifyQueryUsing(fn (BackupQueryBuilder $query) => $query->accessibleBy(user())->with(['server.node']))
            ->columns([
                // Backups kept after their server was deleted have no server to link to.
                TextColumn::make('server.name')
                    ->label(trans('admin/backup.server'))
                    ->state(fn (Backup $backup): string => $backup->serverDisplayName())
                    ->color(fn (Backup $backup): ?string => $backup->isOrphaned() ? 'gray' : null)
                    ->url(fn (Backup $backup) => $backup->server && user()?->can('update', $backup->server) ? EditServer::getUrl(['record' => $backup->server]) : null)
                    ->searchable(),
                TextColumn::make('name')
                    ->label(trans('server/backup.actions.create.name'))
                    ->searchable(),
                BytesColumn::make('bytes')
                    ->label(trans('server/backup.size')),
                DateTimeColumn::make('created_at')
                    ->label(trans('server/backup.created_at'))
                    ->since()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(trans('server/backup.status'))
                    ->badge(),
                IconColumn::make('is_locked')
                    ->label(trans('server/backup.is_locked'))
                    ->visibleFrom('md')
                    ->trueIcon(TablerIcon::Lock)
                    ->falseIcon(TablerIcon::LockOpen),
            ]);
    }
}

<?php

namespace App\Filament\Admin\Resources\ApiKeys;

use App\Enums\TablerIcon;
use App\Filament\Admin\Resources\ApiKeys\Pages\CreateApiKey;
use App\Filament\Admin\Resources\ApiKeys\Pages\EditApiKey;
use App\Filament\Admin\Resources\ApiKeys\Pages\ListApiKeys;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Components\Tables\Columns\DateTimeColumn;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use App\Rules\IpRange;
use App\Services\Acl\Api\AdminAcl;
use App\Traits\Filament\CanCustomizePages;
use App\Traits\Filament\CanCustomizeRelations;
use App\Traits\Filament\CanModifyForm;
use App\Traits\Filament\CanModifyTable;
use BackedEnum;
use Exception;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ApiKeyResource extends Resource
{
    use CanCustomizePages;
    use CanCustomizeRelations;
    use CanModifyForm;
    use CanModifyTable;

    protected static ?string $model = ApiKey::class;

    /** How much of a key admins who are not root admins see in the list. */
    public const VISIBLE_KEY_LENGTH = 10;

    protected static string|BackedEnum|null $navigationIcon = TablerIcon::Key;

    public static function getNavigationLabel(): string
    {
        return trans('admin/apikey.nav_title');
    }

    public static function getModelLabel(): string
    {
        return trans('admin/apikey.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return trans('admin/apikey.model_label_plural');
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) static::getEloquentQuery()->count() ?: null;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return $query->where('key_type', ApiKey::TYPE_APPLICATION)
            // Like ApiKeyPolicy, only list keys of users the admin can target: root
            // admins' keys are left out for everyone else.
            ->when(!user()?->isRootAdmin(), fn (Builder $query) => $query->whereNotIn('user_id', User::role(Role::ROOT_ADMIN)->select('id')));
    }

    public static function getNavigationGroup(): ?string
    {
        return trans('admin/dashboard.advanced');
    }

    /**
     * @throws Exception
     */
    public static function defaultTable(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user.roles']))
            ->columns([
                // The full key is a bearer secret with the key's permissions, which may be
                // more than the viewer holds, so only root admins see and copy it. Others see
                // the start of the public identifier, enough to tell keys apart.
                TextColumn::make('key')
                    ->label(trans('admin/apikey.table.key'))
                    ->icon(fn () => user()?->isRootAdmin() ? TablerIcon::ClipboardText : null)
                    ->state(fn (ApiKey $key) => user()?->isRootAdmin()
                        ? $key->identifier . $key->token
                        : substr($key->identifier, 0, self::VISIBLE_KEY_LENGTH) . '…')
                    // The key has no spaces, so let it break anywhere rather than push the row actions out.
                    ->wrap()
                    ->extraAttributes(['class' => 'break-all'])
                    ->copyable(fn () => user()?->isRootAdmin() ?? false),
                TextColumn::make('memo')
                    ->label(trans('admin/apikey.table.description'))
                    ->wrap()
                    ->limit(50),
                DateTimeColumn::make('last_used_at')
                    ->label(trans('admin/apikey.table.last_used'))
                    ->placeholder(trans('admin/apikey.table.never_used'))
                    ->sortable(),
                DateTimeColumn::make('created_at')
                    ->label(trans('admin/apikey.table.created'))
                    ->sortable(),
                TextColumn::make('user.username')
                    ->label(trans('admin/apikey.table.created_by'))
                    ->url(fn (ApiKey $apiKey) => user()?->can('update', $apiKey->user) ? EditUser::getUrl(['record' => $apiKey->user]) : null),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                CreateAction::make(),
            ])
            ->emptyStateIcon(TablerIcon::Key)
            ->emptyStateDescription('')
            ->emptyStateHeading(trans('admin/apikey.empty'));
    }

    /**
     * @throws Exception
     */
    public static function defaultForm(Schema $schema): Schema
    {
        $permissionList = ApiKey::getPermissionList();

        return $schema
            ->components([
                Section::make(trans('admin/apikey.permissions.all'))
                    ->description(trans('admin/apikey.permissions.all_description'))
                    ->columnSpanFull()
                    ->schema([
                        ToggleButtons::make('permissions_all')
                            ->hiddenLabel()
                            ->inline()
                            // Existing keys can mix levels, so there is nothing to require when editing.
                            ->required(fn (string $operation) => $operation === 'create')
                            ->options([
                                0 => trans('admin/apikey.permissions.none'),
                                1 => trans('admin/apikey.permissions.read'),
                                3 => trans('admin/apikey.permissions.read_write'),
                            ])
                            ->icons([
                                0 => TablerIcon::BookOff,
                                1 => TablerIcon::Book,
                                3 => TablerIcon::Writing,
                            ])
                            ->colors([
                                0 => 'success',
                                1 => 'warning',
                                3 => 'danger',
                            ])
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set, ?ApiKey $record) use ($permissionList) {
                                if ($state === null) {
                                    return;
                                }

                                foreach ($permissionList as $resource) {
                                    if (static::canSetPermission($record, $resource, (int) $state)) {
                                        $set('permissions_' . $resource, $state);
                                    }
                                }
                            })
                            ->default(0),
                    ]),
                Fieldset::make('Permissions')
                    ->columnSpanFull()
                    ->schema(
                        collect($permissionList)->map(fn ($resource) => ToggleButtons::make('permissions_' . $resource)
                            ->label(str($resource)->replace('_', ' ')->title())->inline()
                            ->options([
                                0 => trans('admin/apikey.permissions.none'),
                                1 => trans('admin/apikey.permissions.read'),
                                3 => trans('admin/apikey.permissions.read_write'),
                            ])
                            ->icons([
                                0 => TablerIcon::BookOff,
                                1 => TablerIcon::Book,
                                3 => TablerIcon::Writing,
                            ])
                            ->colors([
                                0 => 'success',
                                1 => 'warning',
                                3 => 'danger',
                            ])
                            ->required()
                            // The level the form was opened with stays selectable: saving skips it while unchanged,
                            // so a level revoked in the meantime is not restored and the rest of the form still saves.
                            ->disableOptionWhen(fn (int $value, ?ApiKey $record, $livewire) => !static::canSetPermission($record, $resource, $value)
                                && !($livewire instanceof EditApiKey && intval($livewire->loaded['permissions_' . $resource] ?? -1) === $value))
                            ->columnSpan([
                                'default' => 1,
                                'sm' => 1,
                                'md' => 1,
                            ])
                            ->default(0),
                        )->all(),
                    ),
                TagsInput::make('allowed_ips')
                    ->disabled(fn (?ApiKey $record) => $record?->exists && !static::canChangeAllowedIps($record, $record->permissions))
                    ->placeholder(trans('admin/apikey.whitelist_placeholder'))
                    ->label(trans('admin/apikey.whitelist'))
                    ->helperText(trans('admin/apikey.whitelist_help'))
                    ->nestedRecursiveRules([new IpRange()])
                    ->columnSpanFull(),
                Textarea::make('memo')
                    ->required()
                    ->label(trans('admin/apikey.description'))
                    ->helperText(trans('admin/apikey.description_help'))
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Determine if the current user may set a key's permission for a resource to the given level.
     * A new key may never get more than its creator's own access. When an existing key is edited,
     * a level it already has may be kept, and a new level must be within the access of both the
     * admin editing the key and the key's owner, since the owner can still use the key.
     */
    public static function canSetPermission(?ApiKey $key, string $resource, int $permission): bool
    {
        if ($key?->exists && $key->getPermission($resource) === $permission) {
            return true;
        }

        $user = user();
        if (!$user || !AdminAcl::canGrant($user, $resource, $permission)) {
            return false;
        }

        if ($key?->exists) {
            return $key->user !== null && AdminAcl::canGrant($key->user, $resource, $permission);
        }

        return true;
    }

    /**
     * Determine if the current user may change which IPs can use a key. That widens or narrows
     * the reach of every permission the key has, so the admin editing it and its owner must
     * both be able to grant all of them.
     *
     * @param  array<string, int>  $permissions
     */
    public static function canChangeAllowedIps(ApiKey $key, array $permissions): bool
    {
        $user = user();
        if (!$user || $key->user === null) {
            return false;
        }

        foreach ($permissions as $resource => $permission) {
            if (!AdminAcl::canGrant($user, $resource, $permission) || !AdminAcl::canGrant($key->user, $resource, $permission)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, PageRegistration> */
    public static function getDefaultPages(): array
    {
        return [
            'index' => ListApiKeys::route('/'),
            'create' => CreateApiKey::route('/create'),
            'edit' => EditApiKey::route('/{record}/edit'),
        ];
    }
}

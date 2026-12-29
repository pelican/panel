<?php

namespace App\Filament\Admin\Resources\Nodes;

use App\Enums\CustomizationKey;
use App\Enums\TablerIcon;
use App\Filament\Admin\Resources\Nodes\Components\NodeMassActions;
use App\Filament\Admin\Resources\Nodes\Pages\CreateNode;
use App\Filament\Admin\Resources\Nodes\Pages\EditNode;
use App\Filament\Admin\Resources\Nodes\Pages\ListNodes;
use App\Filament\Admin\Resources\Nodes\Pages\ViewNode;
use App\Filament\Admin\Resources\Nodes\RelationManagers\AllocationsRelationManager;
use App\Filament\Admin\Resources\Nodes\RelationManagers\BackupsRelationManager;
use App\Filament\Admin\Resources\Nodes\RelationManagers\ServersRelationManager;
use App\Filament\Admin\Resources\Nodes\RelationManagers\ServerTransferBatchesRelationManager;
use App\Models\Node;
use App\Repositories\Daemon\DaemonSystemRepository;
use App\Services\Helpers\SoftwareVersionService;
use App\Services\Nodes\NodeAutoDeployService;
use App\Services\Nodes\NodeUpdateService;
use App\Traits\Filament\CanCustomizePages;
use App\Traits\Filament\CanCustomizeRelations;
use BackedEnum;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Slider;
use Filament\Forms\Components\Slider\Enums\PipsMode;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\CodeEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\StateCasts\BooleanStateCast;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\RawJs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\HtmlString;
use Phiki\Grammar\Grammar;

class NodeResource extends Resource
{
    use CanCustomizePages;
    use CanCustomizeRelations;

    protected static ?string $model = Node::class;

    protected static string|BackedEnum|null $navigationIcon = TablerIcon::Server2;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationLabel(): string
    {
        return trans('admin/node.nav_title');
    }

    public static function getModelLabel(): string
    {
        return trans('admin/node.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return trans('admin/node.model_label_plural');
    }

    public static function getNavigationGroup(): ?string
    {
        if (user()?->getCustomization(CustomizationKey::TopNavigation) === 'topbar') {
            return null;
        }

        return trans('admin/dashboard.server');
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) static::getEloquentQuery()->count() ?: null;
    }

    /** @return class-string<RelationManager>[] */
    public static function getDefaultRelations(): array
    {
        return [
            AllocationsRelationManager::class,
            ServersRelationManager::class,
            BackupsRelationManager::class,
            ServerTransferBatchesRelationManager::class,
        ];
    }

    /** @return array<string, PageRegistration> */
    public static function getDefaultPages(): array
    {
        return [
            'index' => ListNodes::route('/'),
            'create' => CreateNode::route('/create'),
            'view' => ViewNode::route('/{record}'),
            'edit' => EditNode::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return $query->whereIn('id', user()?->accessibleNodes()->pluck('id'));
    }

    /** @return Tab[] */
    public static function detailTabs(): array
    {
        return [
            Tab::make('overview')
                ->label(trans('admin/node.tabs.overview'))
                ->icon(TablerIcon::ChartAreaLineFilled)
                ->columns([
                    'default' => 4,
                    'sm' => 2,
                    'md' => 4,
                    'lg' => 4,
                ])
                ->schema([
                    Fieldset::make()
                        ->label(trans('admin/node.node_info'))
                        ->key('node_info', isInheritable: false)
                        ->columns(4)
                        ->columnSpanFull()
                        ->schema([
                            TextEntry::make('wings_version')
                                ->label(trans('admin/node.wings_version'))
                                ->state(fn (Node $node, SoftwareVersionService $versionService): string => ($node->systemInformation()['version'] ?? trans('admin/node.unknown')) . ' ' . trans('admin/node.latest', ['version' => $versionService->latestWingsVersion() ?? trans('admin/node.unknown')]))
                                ->color(fn (Node $node, SoftwareVersionService $versionService): ?string => self::isIncompatibleWings($node, $versionService) ? 'danger' : null)
                                ->helperText(fn (Node $node, SoftwareVersionService $versionService) => self::isIncompatibleWings($node, $versionService) ? trans('admin/node.requires_wings', ['min' => config('panel.wings.min_version')]) : null),
                            TextEntry::make('cpu_threads')
                                ->label(trans('admin/node.cpu_threads'))
                                ->state(fn (Node $node) => $node->systemInformation()['cpu_count'] ?? 0),
                            TextEntry::make('architecture')
                                ->label(trans('admin/node.architecture'))
                                ->state(fn (Node $node) => $node->systemInformation()['architecture'] ?? trans('admin/node.unknown')),
                            TextEntry::make('kernel')
                                ->label(trans('admin/node.kernel'))
                                ->state(fn (Node $node) => $node->systemInformation()['kernel_version'] ?? trans('admin/node.unknown')),
                        ]),
                    View::make('filament.components.node-cpu-chart')
                        ->columnSpan([
                            'default' => 4,
                            'sm' => 1,
                            'md' => 2,
                            'lg' => 2,
                        ]),
                    View::make('filament.components.node-memory-chart')
                        ->columnSpan([
                            'default' => 4,
                            'sm' => 1,
                            'md' => 2,
                            'lg' => 2,
                        ]),
                    View::make('filament.components.node-storage-chart')
                        ->columnSpanFull(),
                ]),
            Tab::make('basic_settings')
                ->label(trans('admin/node.tabs.basic_settings'))
                ->icon(TablerIcon::Server)
                ->schema([
                    TextInput::make('fqdn')
                        ->columnSpan(2)
                        ->required()
                        ->autofocus()
                        ->live(debounce: 1500)
                        ->rules(Node::getRulesForField('fqdn'))
                        ->label(fn ($state) => is_ip($state) ? trans('admin/node.ip_address') : trans('admin/node.domain'))
                        ->placeholder(fn ($state): string => is_ip($state) ? '192.168.1.1' : 'node.example.com')
                        ->helperText(fn () => request()->isSecure() ? trans('admin/node.fqdn_ssl') : null)
                        ->validationMessages([
                            'prohibited' => trans('admin/node.dns_error'),
                        ])
                        ->prohibited(function ($state, Get $get) {
                            if (!$state) {
                                return true;
                            }

                            if (is_ip($state)) {
                                return false;
                            }

                            $ip = $get('ip');

                            return !is_ip($ip);
                        })
                        ->hintColor(function ($state, Get $get) {
                            if (!$state) {
                                return null;
                            }

                            if (is_ip($state)) {
                                if (request()->isSecure()) {
                                    return 'warning';
                                }
                            } else {
                                $ip = $get('ip');

                                return is_ip($ip) ? 'success' : 'danger';
                            }

                            return null;
                        })
                        ->hint(function ($state, Get $get) {
                            if (!$state) {
                                return null;
                            }

                            if (is_ip($state)) {
                                if (request()->isSecure()) {
                                    return trans('admin/node.ssl_ip');
                                }
                            } else {
                                $ip = $get('ip');

                                return is_ip($ip) ? trans('admin/node.valid') . ': ' . $ip : trans('admin/node.invalid');
                            }

                            return null;
                        })
                        ->afterStateUpdated(function (Set $set, ?string $state) {
                            $set('ip', null);

                            if (!$state) {
                                return;
                            }

                            [$subdomain] = str($state)->explode('.', 2);
                            if (!is_numeric($subdomain)) {
                                $set('name', $subdomain);
                            }

                            if (!is_ip($state)) {
                                $ip = get_ip_from_hostname($state);
                                if (is_ip($ip)) {
                                    $set('ip', $ip);
                                } else {
                                    $set('ip', null);
                                }
                            }
                        })
                        ->maxLength(255),
                    Hidden::make('ip')
                        ->saved(false),
                    TextInput::make('daemon_connect')
                        ->columnSpan(1)
                        ->label(fn (Get $get) => $get('connection') === 'https_proxy' ? trans('admin/node.connect_port') : trans('admin/node.port'))
                        ->helperText(fn (Get $get) => $get('connection') === 'https_proxy' ? trans('admin/node.connect_port_help') : trans('admin/node.port_help'))
                        ->minValue(1)
                        ->maxValue(65535)
                        ->default(8080)
                        ->required()
                        ->integer(),
                    TextInput::make('daemon_listen')
                        ->columnSpan(1)
                        ->label(trans('admin/node.listen_port'))
                        ->helperText(trans('admin/node.listen_port_help'))
                        ->minValue(1)
                        ->maxValue(65535)
                        ->default(8080)
                        ->required()
                        ->integer()
                        ->visible(fn (Get $get): bool => $get('connection') === 'https_proxy'),
                    TextInput::make('name')
                        ->label(trans('admin/node.display_name'))
                        ->columnSpan([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 1,
                            'lg' => 2,
                        ])
                        ->required()
                        ->maxLength(100),
                    ToggleButtons::make('connection')
                        ->label(trans('admin/node.ssl'))
                        ->columnSpan(2)
                        ->required()
                        ->inline()
                        ->helperText(function () {
                            if (request()->isSecure()) {
                                return trans('admin/node.panel_on_ssl');
                            }

                            return null;
                        })
                        ->disableOptionWhen(fn (string $value): bool => $value === 'http' && request()->isSecure())
                        ->options([
                            'http' => 'HTTP',
                            'https' => 'HTTPS (SSL)',
                            'https_proxy' => 'HTTPS with (reverse) proxy',
                        ])
                        ->colors([
                            'http' => 'warning',
                            'https' => 'success',
                            'https_proxy' => 'success',
                        ])
                        ->icons([
                            'http' => TablerIcon::LockOpenOff,
                            'https' => TablerIcon::Lock,
                            'https_proxy' => TablerIcon::ShieldLock,
                        ])
                        ->formatStateUsing(fn (Get $get): string => $get('scheme') === 'http' ? 'http' : ($get('behind_proxy') ? 'https_proxy' : 'https'))
                        ->live()
                        ->dehydrated(false)
                        ->afterStateUpdated(function ($state, Set $set) {
                            $set('scheme', $state === 'http' ? 'http' : 'https');
                            $set('behind_proxy', $state === 'https_proxy');

                            $set('daemon_connect', $state === 'https_proxy' ? 443 : 8080);
                            $set('daemon_listen', 8080);
                        }),
                    Hidden::make('scheme')
                        ->default(fn (): string => request()->isSecure() ? 'https' : 'http'),
                    Hidden::make('behind_proxy')
                        ->default(false),
                ]),
            Tab::make('advanced_settings')
                ->label(trans('admin/node.tabs.advanced_settings'))
                ->columns([
                    'default' => 1,
                    'sm' => 1,
                    'md' => 4,
                    'lg' => 6,
                ])
                ->icon(TablerIcon::ServerCog)
                ->schema([
                    TextInput::make('id')
                        ->label(trans('admin/node.node_id'))
                        ->columnSpan([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 2,
                            'lg' => 1,
                        ])
                        ->disabled(),
                    TextInput::make('uuid')
                        ->columnSpan([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 2,
                            'lg' => 2,
                        ])
                        ->label(trans('admin/node.node_uuid'))
                        ->hintCopy()
                        ->disabled(),
                    TagsInput::make('tags')
                        ->label(trans('admin/node.tags'))
                        ->placeholder('')
                        ->columnSpan([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 2,
                            'lg' => 3,
                        ]),
                    TextInput::make('upload_size')
                        ->columnSpan([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 2,
                            'lg' => 1,
                        ])
                        ->label(trans('admin/node.upload_limit'))
                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.upload_limit_help'))
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->suffix(config('panel.use_binary_prefix') ? 'MiB' : 'MB'),
                    TextInput::make('daemon_base')
                        ->label(trans('admin/node.daemon_base'))
                        ->placeholder('/var/lib/pelican/volumes')
                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.daemon_base_help'))
                        ->columnSpan([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 2,
                            'lg' => 2,
                        ])
                        ->required()
                        ->rule('regex:/^([\/][\d\w.\-\/]+)$/'),
                    TextInput::make('daemon_sftp')
                        ->columnSpan([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 2,
                            'lg' => 1,
                        ])
                        ->label(trans('admin/node.sftp_port'))
                        ->minValue(1)
                        ->maxValue(65535)
                        ->default(2022)
                        ->required()
                        ->integer(),
                    TextInput::make('daemon_sftp_alias')
                        ->columnSpan([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 2,
                            'lg' => 2,
                        ])
                        ->label(trans('admin/node.sftp_alias'))
                        ->helperText(trans('admin/node.sftp_alias_help')),
                    ToggleButtons::make('public')
                        ->columnSpan([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 1,
                            'lg' => 2,
                        ])
                        ->label(trans('admin/node.use_for_deploy'))
                        ->inline()
                        ->required()
                        ->stateCast(new BooleanStateCast(false, true))
                        ->options([
                            1 => trans('admin/node.yes'),
                            0 => trans('admin/node.no'),
                        ])
                        ->colors([
                            1 => 'success',
                            0 => 'danger',
                        ]),
                    ToggleButtons::make('maintenance_mode')
                        ->columnSpan([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 1,
                            'lg' => 2,
                        ])
                        ->label(trans('admin/node.maintenance_mode'))
                        ->inline()
                        ->required()
                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.maintenance_mode_help'))
                        ->stateCast(new BooleanStateCast(false, true))
                        ->options([
                            1 => trans('admin/node.enabled'),
                            0 => trans('admin/node.disabled'),
                        ])
                        ->colors([
                            1 => 'danger',
                            0 => 'success',
                        ]),
                    Grid::make()
                        ->columns([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 3,
                            'lg' => 6,
                        ])
                        ->columnSpanFull()
                        ->schema([
                            ToggleButtons::make('unlimited_mem')
                                ->dehydrated()
                                ->label(trans('admin/node.memory'))->inlineLabel()->inline()
                                ->afterStateUpdated(fn (Set $set) => $set('memory', 0))
                                ->afterStateUpdated(fn (Set $set) => $set('memory_overallocate', 0))
                                ->formatStateUsing(fn (Get $get): bool => $get('memory') == 0)
                                ->live()
                                ->required()
                                ->stateCast(new BooleanStateCast(false, true))
                                ->options([
                                    1 => trans('admin/node.unlimited'),
                                    0 => trans('admin/node.limited'),
                                ])
                                ->colors([
                                    1 => 'primary',
                                    0 => 'warning',
                                ])
                                ->columnSpan([
                                    'default' => 1,
                                    'sm' => 1,
                                    'md' => 1,
                                    'lg' => 2,
                                ]),
                            TextInput::make('memory')
                                ->dehydratedWhenHidden()
                                ->hidden(fn (Get $get) => $get('unlimited_mem'))
                                ->label(trans('admin/node.memory_limit'))->inlineLabel()
                                ->suffix(config('panel.use_binary_prefix') ? 'MiB' : 'MB')
                                ->required()
                                ->columnSpan([
                                    'default' => 1,
                                    'sm' => 1,
                                    'md' => 1,
                                    'lg' => 2,
                                ])
                                ->numeric()
                                ->minValue(0),
                            TextInput::make('memory_overallocate')
                                ->dehydratedWhenHidden()
                                ->label(trans('admin/node.overallocate'))->inlineLabel()
                                ->required()
                                ->hidden(fn (Get $get) => $get('unlimited_mem'))
                                ->columnSpan([
                                    'default' => 1,
                                    'sm' => 1,
                                    'md' => 1,
                                    'lg' => 2,
                                ])
                                ->numeric()
                                ->minValue(-1)
                                ->maxValue(100)
                                ->suffix('%'),
                        ]),
                    Grid::make()
                        ->columnSpanFull()
                        ->columns([
                            'default' => 1,
                            'sm' => 1,
                            'md' => 3,
                            'lg' => 6,
                        ])
                        ->schema([
                            ToggleButtons::make('unlimited_disk')
                                ->dehydrated()
                                ->label(trans('admin/node.disk'))->inlineLabel()->inline()
                                ->live()
                                ->required()
                                ->afterStateUpdated(fn (Set $set) => $set('disk', 0))
                                ->afterStateUpdated(fn (Set $set) => $set('disk_overallocate', 0))
                                ->formatStateUsing(fn (Get $get): bool => $get('disk') == 0)
                                ->stateCast(new BooleanStateCast(false, true))
                                ->options([
                                    1 => trans('admin/node.unlimited'),
                                    0 => trans('admin/node.limited'),
                                ])
                                ->colors([
                                    1 => 'primary',
                                    0 => 'warning',
                                ])
                                ->columnSpan([
                                    'default' => 1,
                                    'sm' => 1,
                                    'md' => 1,
                                    'lg' => 2,
                                ]),
                            TextInput::make('disk')
                                ->dehydratedWhenHidden()
                                ->hidden(fn (Get $get) => $get('unlimited_disk'))
                                ->label(trans('admin/node.disk_limit'))->inlineLabel()
                                ->suffix(config('panel.use_binary_prefix') ? 'MiB' : 'MB')
                                ->required()
                                ->columnSpan([
                                    'default' => 1,
                                    'sm' => 1,
                                    'md' => 1,
                                    'lg' => 2,
                                ])
                                ->numeric()
                                ->minValue(0),
                            TextInput::make('disk_overallocate')
                                ->dehydratedWhenHidden()
                                ->hidden(fn (Get $get) => $get('unlimited_disk'))
                                ->label(trans('admin/node.overallocate'))->inlineLabel()
                                ->columnSpan([
                                    'default' => 1,
                                    'sm' => 1,
                                    'md' => 1,
                                    'lg' => 2,
                                ])
                                ->required()
                                ->numeric()
                                ->minValue(-1)
                                ->maxValue(100)
                                ->suffix('%'),
                        ]),
                    Grid::make()
                        ->columns(6)
                        ->columnSpanFull()
                        ->schema([
                            ToggleButtons::make('unlimited_cpu')
                                ->dehydrated()
                                ->label(trans('admin/node.cpu'))->inlineLabel()->inline()
                                ->live()
                                ->required()
                                ->afterStateUpdated(fn (Set $set) => $set('cpu', 0))
                                ->afterStateUpdated(fn (Set $set) => $set('cpu_overallocate', 0))
                                ->formatStateUsing(fn (Get $get): bool => $get('cpu') == 0)
                                ->stateCast(new BooleanStateCast(false, true))
                                ->options([
                                    1 => trans('admin/node.unlimited'),
                                    0 => trans('admin/node.limited'),
                                ])
                                ->colors([
                                    1 => 'primary',
                                    0 => 'warning',
                                ])
                                ->columnSpan(2),
                            TextInput::make('cpu')
                                ->dehydratedWhenHidden()
                                ->hidden(fn (Get $get) => $get('unlimited_cpu'))
                                ->label(trans('admin/node.cpu_limit'))->inlineLabel()
                                ->suffix('%')
                                ->required()
                                ->columnSpan(2)
                                ->numeric()
                                ->minValue(0),
                            TextInput::make('cpu_overallocate')
                                ->dehydratedWhenHidden()
                                ->hidden(fn (Get $get) => $get('unlimited_cpu'))
                                ->label(trans('admin/node.overallocate'))->inlineLabel()
                                ->columnSpan(2)
                                ->required()
                                ->numeric()
                                ->minValue(-1)
                                ->maxValue(100)
                                ->suffix('%'),
                        ]),
                    Section::make(trans('admin/node.wings_config.title'))
                        ->key('wings_config', isInheritable: false)
                        ->icon(TablerIcon::SettingsCog)
                        ->collapsible()
                        ->collapsed()
                        ->columnSpanFull()
                        ->hidden(fn (string $operation): bool => $operation === 'create')
                        ->schema([
                            TextEntry::make('wings_config_help')
                                ->hiddenLabel()
                                ->columnSpanFull()
                                ->color('danger')
                                ->state(new HtmlString(trans('admin/node.wings_config.help'))),
                            Section::make(trans('admin/node.wings_config.sections.general'))
                                ->key('wings_config_general', isInheritable: false)
                                ->collapsible()
                                ->columnSpanFull()
                                ->columns(['default' => 1, 'md' => 3])
                                ->schema([
                                    Select::make('daemon_config.debug')
                                        ->label(trans('admin/node.wings_config.fields.debug'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.debug'))
                                        ->options([
                                            1 => trans('admin/node.enabled'),
                                            0 => trans('admin/node.disabled'),
                                        ])
                                        ->placeholder(trans('admin/node.wings_config.default', ['value' => trans('admin/node.disabled')])),
                                    TextInput::make('daemon_config.app_name')
                                        ->label(trans('admin/node.wings_config.fields.app_name'))
                                        ->placeholder('pelican'),
                                    Select::make('daemon_config.allow_cors_private_network')
                                        ->label(trans('admin/node.wings_config.fields.allow_cors_private_network'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.allow_cors_private_network'))
                                        ->options([
                                            1 => trans('admin/node.enabled'),
                                            0 => trans('admin/node.disabled'),
                                        ])
                                        ->placeholder(trans('admin/node.wings_config.default', ['value' => trans('admin/node.disabled')])),
                                    TagsInput::make('daemon_config.api.trusted_proxies')
                                        ->label(trans('admin/node.wings_config.fields.api_trusted_proxies'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.api_trusted_proxies'))
                                        ->splitKeys(['Tab', ',', ' ']),
                                    TagsInput::make('daemon_config.allowed_origins')
                                        ->label(trans('admin/node.wings_config.fields.allowed_origins'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.allowed_origins'))
                                        ->splitKeys(['Tab', ',', ' ']),
                                    TextInput::make('daemon_config.api.remote_download.max_redirects')
                                        ->label(trans('admin/node.wings_config.fields.api_remote_download_max_redirects'))
                                        ->integer()
                                        ->minValue(0)
                                        ->placeholder('10'),
                                    TextInput::make('daemon_config.remote_query.timeout')
                                        ->label(trans('admin/node.wings_config.fields.remote_query_timeout'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.remote_query_timeout'))
                                        ->integer()
                                        ->minValue(0)
                                        ->placeholder('30')
                                        ->suffix('s'),
                                ]),
                            Section::make(trans('admin/node.wings_config.sections.ssl'))
                                ->key('wings_config_ssl', isInheritable: false)
                                ->collapsible()
                                ->collapsed()
                                ->columnSpanFull()
                                ->columns(['default' => 1, 'md' => 2])
                                ->visible(fn (Get $get): bool => $get('scheme') === 'https' && !$get('behind_proxy'))
                                // Hidden containers drop their children's state on save, so keep the paths when SSL is off.
                                ->dehydratedWhenHidden()
                                ->schema([
                                    TextInput::make('daemon_config.api.ssl.cert')
                                        ->label(trans('admin/node.wings_config.fields.api_ssl_cert'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.api_ssl_cert'))
                                        ->placeholder(fn (Get $get): string => '/etc/letsencrypt/live/' . str($get('fqdn'))->lower() . '/fullchain.pem')
                                        ->rule('regex:/^\/[^\s]+$/')
                                        ->requiredWith('daemon_config.api.ssl.key')
                                        ->dehydratedWhenHidden(),
                                    TextInput::make('daemon_config.api.ssl.key')
                                        ->label(trans('admin/node.wings_config.fields.api_ssl_key'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.api_ssl_key'))
                                        ->placeholder(fn (Get $get): string => '/etc/letsencrypt/live/' . str($get('fqdn'))->lower() . '/privkey.pem')
                                        ->rule('regex:/^\/[^\s]+$/')
                                        ->requiredWith('daemon_config.api.ssl.cert')
                                        ->dehydratedWhenHidden(),
                                ]),
                            Section::make(trans('admin/node.wings_config.sections.system'))
                                ->key('wings_config_system', isInheritable: false)
                                ->collapsible()
                                ->collapsed()
                                ->columnSpanFull()
                                ->columns(['default' => 1, 'md' => 3])
                                ->schema([
                                    TextInput::make('daemon_config.system.timezone')
                                        ->label(trans('admin/node.wings_config.fields.system_timezone'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.system_timezone'))
                                        ->placeholder('UTC'),
                                    TextInput::make('daemon_config.system.sftp.bind_address')
                                        ->label(trans('admin/node.wings_config.fields.system_sftp_bind_address'))
                                        ->placeholder('0.0.0.0'),
                                    Select::make('daemon_config.system.quotas.enabled')
                                        ->label(trans('admin/node.wings_config.fields.system_quotas_enabled'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.system_quotas_enabled'))
                                        ->options([
                                            1 => trans('admin/node.enabled'),
                                            0 => trans('admin/node.disabled'),
                                        ])
                                        ->placeholder(trans('admin/node.wings_config.default', ['value' => trans('admin/node.disabled')])),
                                    Select::make('daemon_config.system.user.passwd.enable')
                                        ->label(trans('admin/node.wings_config.fields.system_user_passwd_enable'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.system_user_passwd_enable'))
                                        ->options([
                                            1 => trans('admin/node.enabled'),
                                            0 => trans('admin/node.disabled'),
                                        ])
                                        ->placeholder(trans('admin/node.wings_config.default', ['value' => trans('admin/node.enabled')])),
                                    Select::make('daemon_config.system.machine_id.enable')
                                        ->label(trans('admin/node.wings_config.fields.system_machine_id_enable'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.system_machine_id_enable'))
                                        ->options([
                                            1 => trans('admin/node.enabled'),
                                            0 => trans('admin/node.disabled'),
                                        ])
                                        ->placeholder(trans('admin/node.wings_config.default', ['value' => trans('admin/node.enabled')])),
                                ]),
                            Section::make(trans('admin/node.wings_config.sections.docker_network'))
                                ->key('wings_config_docker_network', isInheritable: false)
                                ->collapsible()
                                ->collapsed()
                                ->columnSpanFull()
                                ->columns(['default' => 1, 'md' => 3])
                                ->schema([
                                    TextInput::make('daemon_config.docker.network.name')
                                        ->label(trans('admin/node.wings_config.fields.docker_network_name'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.docker_network_name'))
                                        ->placeholder('pelican_nw'),
                                    TextInput::make('daemon_config.docker.network.driver')
                                        ->label(trans('admin/node.wings_config.fields.docker_network_driver'))
                                        ->placeholder('bridge'),
                                    TextInput::make('daemon_config.docker.network.interface')
                                        ->label(trans('admin/node.wings_config.fields.docker_network_interface'))
                                        ->placeholder('172.18.0.1'),
                                    TagsInput::make('daemon_config.docker.network.dns')
                                        ->label(trans('admin/node.wings_config.fields.docker_network_dns'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.docker_network_dns'))
                                        ->placeholder('1.1.1.1, 1.0.0.1')
                                        ->splitKeys(['Tab', ',', ' ']),
                                    Select::make('daemon_config.docker.network.ispn')
                                        ->label(trans('admin/node.wings_config.fields.docker_network_ispn'))
                                        ->options([
                                            1 => trans('admin/node.enabled'),
                                            0 => trans('admin/node.disabled'),
                                        ])
                                        ->placeholder(trans('admin/node.wings_config.default', ['value' => trans('admin/node.disabled')])),
                                    Select::make('daemon_config.docker.network.IPv6')
                                        ->label(trans('admin/node.wings_config.fields.docker_network_ipv6'))
                                        ->options([
                                            1 => trans('admin/node.enabled'),
                                            0 => trans('admin/node.disabled'),
                                        ])
                                        ->placeholder(trans('admin/node.wings_config.default', ['value' => trans('admin/node.enabled')])),
                                    TextInput::make('daemon_config.docker.network.interfaces.v4.subnet')
                                        ->label(trans('admin/node.wings_config.fields.docker_network_interfaces_v4_subnet'))
                                        ->placeholder('172.18.0.0/16'),
                                    TextInput::make('daemon_config.docker.network.interfaces.v4.gateway')
                                        ->label(trans('admin/node.wings_config.fields.docker_network_interfaces_v4_gateway'))
                                        ->placeholder('172.18.0.1'),
                                    TextInput::make('daemon_config.docker.domainname')
                                        ->label(trans('admin/node.wings_config.fields.docker_domainname')),
                                    TextInput::make('daemon_config.docker.network.interfaces.v6.subnet')
                                        ->label(trans('admin/node.wings_config.fields.docker_network_interfaces_v6_subnet'))
                                        ->placeholder('fdba:17c8:6c94::/64'),
                                    TextInput::make('daemon_config.docker.network.interfaces.v6.gateway')
                                        ->label(trans('admin/node.wings_config.fields.docker_network_interfaces_v6_gateway'))
                                        ->placeholder('fdba:17c8:6c94::1011'),
                                ]),
                            Section::make(trans('admin/node.wings_config.sections.docker_containers'))
                                ->key('wings_config_docker_containers', isInheritable: false)
                                ->collapsible()
                                ->collapsed()
                                ->columnSpanFull()
                                ->columns(['default' => 1, 'md' => 3])
                                ->schema([
                                    TextInput::make('daemon_config.docker.container_pid_limit')
                                        ->label(trans('admin/node.wings_config.fields.docker_container_pid_limit'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.docker_container_pid_limit'))
                                        ->integer()
                                        ->minValue(0)
                                        ->placeholder('512'),
                                    TextInput::make('daemon_config.docker.tmpfs_size')
                                        ->label(trans('admin/node.wings_config.fields.docker_tmpfs_size'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.docker_tmpfs_size'))
                                        ->integer()
                                        ->minValue(0)
                                        ->placeholder('100')
                                        ->suffix(config('panel.use_binary_prefix') ? 'MiB' : 'MB'),
                                    TextInput::make('daemon_config.docker.installer_limits.memory')
                                        ->label(trans('admin/node.wings_config.fields.docker_installer_limits_memory'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.docker_installer_limits_memory'))
                                        ->integer()
                                        ->minValue(0)
                                        ->placeholder('1024')
                                        ->suffix(config('panel.use_binary_prefix') ? 'MiB' : 'MB'),
                                    TextInput::make('daemon_config.docker.installer_limits.cpu')
                                        ->label(trans('admin/node.wings_config.fields.docker_installer_limits_cpu'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.docker_installer_limits_cpu'))
                                        ->integer()
                                        ->minValue(0)
                                        ->placeholder('100')
                                        ->suffix('%'),
                                    TextInput::make('daemon_config.docker.log_config.type')
                                        ->label(trans('admin/node.wings_config.fields.docker_log_config_type'))
                                        ->placeholder('local'),
                                    Select::make('daemon_config.docker.overhead.override')
                                        ->label(trans('admin/node.wings_config.fields.docker_overhead_override'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.docker_overhead_override'))
                                        ->options([
                                            1 => trans('admin/node.enabled'),
                                            0 => trans('admin/node.disabled'),
                                        ])
                                        ->placeholder(trans('admin/node.wings_config.default', ['value' => trans('admin/node.disabled')])),
                                    TextInput::make('daemon_config.docker.overhead.default_multiplier')
                                        ->label(trans('admin/node.wings_config.fields.docker_overhead_default_multiplier'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.docker_overhead_default_multiplier'))
                                        ->numeric()
                                        ->minValue(0)
                                        ->maxValue(100)
                                        ->placeholder('1.05'),
                                    Select::make('daemon_config.docker.use_performant_inspect')
                                        ->label(trans('admin/node.wings_config.fields.docker_use_performant_inspect'))
                                        ->options([
                                            1 => trans('admin/node.enabled'),
                                            0 => trans('admin/node.disabled'),
                                        ])
                                        ->placeholder(trans('admin/node.wings_config.default', ['value' => trans('admin/node.enabled')])),
                                    TagsInput::make('daemon_config.docker.system_ips')
                                        ->label(trans('admin/node.wings_config.fields.docker_system_ips'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.docker_system_ips'))
                                        ->splitKeys(['Tab', ',', ' ']),
                                ]),
                            Section::make(trans('admin/node.wings_config.sections.throttles'))
                                ->key('wings_config_throttles', isInheritable: false)
                                ->collapsible()
                                ->collapsed()
                                ->columnSpanFull()
                                ->columns(['default' => 1, 'md' => 3])
                                ->schema([
                                    Select::make('daemon_config.throttles.enabled')
                                        ->label(trans('admin/node.wings_config.fields.throttles_enabled'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.throttles_enabled'))
                                        ->options([
                                            1 => trans('admin/node.enabled'),
                                            0 => trans('admin/node.disabled'),
                                        ])
                                        ->placeholder(trans('admin/node.wings_config.default', ['value' => trans('admin/node.enabled')])),
                                    TextInput::make('daemon_config.throttles.lines')
                                        ->label(trans('admin/node.wings_config.fields.throttles_lines'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.throttles_lines'))
                                        ->integer()
                                        ->minValue(0)
                                        ->placeholder('2000'),
                                    TextInput::make('daemon_config.throttles.line_reset_interval')
                                        ->label(trans('admin/node.wings_config.fields.throttles_line_reset_interval'))
                                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.wings_config.field_help.throttles_line_reset_interval'))
                                        ->integer()
                                        ->minValue(0)
                                        ->placeholder('100')
                                        ->suffix('ms'),
                                ]),
                        ]),
                ]),
            Tab::make('config_file')
                ->label(trans('admin/node.tabs.config_file'))
                ->icon(TablerIcon::Code)
                ->schema([
                    TextEntry::make('instructions')
                        ->label(trans('admin/node.instructions'))
                        ->columnSpanFull()
                        ->state(new HtmlString(trans('admin/node.instructions_help'))),
                    CodeEntry::make('config')
                        ->label('/etc/pelican/config.yml')
                        ->grammar(Grammar::Yaml)
                        // The token is only hidden from those who may not change the node, a root admin sees it on the view page too.
                        ->state(fn (Node $node): string => $node->getYamlConfiguration(!user()?->can('update', $node)))
                        ->copyable()
                        ->disabled()
                        ->columnSpanFull(),
                    Grid::make()
                        ->columns()
                        ->columnSpanFull()
                        ->schema([
                            Actions::make([
                                Action::make('exclude_autoDeploy')
                                    ->label(trans('admin/node.auto_deploy'))
                                    ->color('primary')
                                    ->modalHeading(trans('admin/node.auto_deploy'))
                                    ->icon(TablerIcon::Rocket)
                                    // The command carries an API key that reads every node's daemon token.
                                    ->disabled(fn (NodeAutoDeployService $service): bool => !user() || !$service->isAvailableTo(user()))
                                    ->tooltip(fn (Action $action) => $action->isDisabled() ? trans('admin/node.auto_unavailable') : null)
                                    ->modalSubmitAction(false)
                                    ->modalCancelAction(false)
                                    ->modalFooterActionsAlignment(Alignment::Center)
                                    ->schema([
                                        ToggleButtons::make('docker')
                                            ->label(trans('admin/node.auto_label'))
                                            ->live()
                                            ->helperText(trans('admin/node.auto_question'))
                                            ->inline()
                                            ->default(false)
                                            ->afterStateUpdated(fn (bool $state, NodeAutoDeployService $service, Node $node, Set $set) => $set('generatedToken', $service->handle(request(), $node, $state)))
                                            ->stateCast(new BooleanStateCast(false, true))
                                            ->options([
                                                0 => trans('admin/node.standalone'),
                                                1 => trans('admin/node.docker'),
                                            ])
                                            ->colors([
                                                0 => 'primary',
                                                1 => 'success',
                                            ])
                                            ->columnSpan(1),
                                        Textarea::make('generatedToken')
                                            ->label(trans('admin/node.auto_command'))
                                            ->readOnly()
                                            ->autosize()
                                            ->placeholder(trans('admin/node.auto_unavailable'))
                                            ->hintCopy()
                                            ->formatStateUsing(fn (NodeAutoDeployService $service, Node $node, Set $set, Get $get) => $set('generatedToken', $service->handle(request(), $node, $get('docker')))),
                                    ])
                                    ->mountUsing(function (Schema $schema) {
                                        $schema->fill();
                                    })
                                    ->hidden(fn (string $operation): bool => $operation === 'view'),
                            ])->fullWidth(),
                            Actions::make([
                                Action::make('exclude_resetKey')
                                    ->label(trans('admin/node.reset_token'))
                                    ->color('danger')
                                    ->requiresConfirmation()
                                    ->modalHeading(trans('admin/node.reset_token'))
                                    ->modalDescription(trans('admin/node.reset_help'))
                                    ->action(function (Node $node, NodeUpdateService $service, EditNode|ViewNode $livewire) {
                                        try {
                                            $service->handle($node, [], true);
                                        } catch (Exception) {
                                            Notification::make()
                                                ->title(trans('admin/node.error_connecting', ['node' => $node->name]))
                                                ->body(trans('admin/node.error_connecting_description'))
                                                ->color('warning')
                                                ->icon(TablerIcon::Database)
                                                ->warning()
                                                ->send();

                                            return;
                                        }

                                        Notification::make()->success()->title(trans('admin/node.token_reset'))->send();

                                        // The service saves a replicate, so the record still holds the old
                                        // token until it is reloaded, and the config preview renders it.
                                        $livewire->getRecord()->refresh();
                                    })
                                    ->hidden(fn (string $operation): bool => $operation === 'view'),
                            ])->fullWidth(),
                        ]),
                ]),
            NodeMassActions::tab(),
            Tab::make('diagnostics')
                ->label(trans('admin/node.tabs.diagnostics'))
                ->icon(TablerIcon::HeartSearch)
                ->hidden(fn (string $operation): bool => $operation === 'view')
                ->schema([
                    Section::make('diag')
                        ->heading(trans('admin/node.tabs.diagnostics'))
                        ->columnSpanFull()
                        ->columns(4)
                        ->disabled(fn (Get $get) => $get('pulled'))
                        ->headerActions([
                            Action::make('pull')
                                ->label(trans('admin/node.diagnostics.pull'))
                                ->tooltip(trans('admin/node.diagnostics.pull'))
                                ->icon(TablerIcon::CloudDownload)
                                ->hidden(fn (Get $get) => $get('pulled'))
                                ->action(function (Get $get, Set $set, Node $node, DaemonSystemRepository $daemon) {
                                    $includeEndpoints = $get('include_endpoints') ?? true;
                                    $includeLogs = $get('include_logs') ?? true;
                                    $logLines = $get('log_lines') ?? 200;

                                    try {
                                        $response = $daemon->setNode($node)->getDiagnostics($logLines, $includeEndpoints, $includeLogs);

                                        if ($response->status() === 404) {
                                            Notification::make()
                                                ->title(trans('admin/node.diagnostics.404'))
                                                ->warning()
                                                ->send();

                                            return;
                                        }

                                        $set('pulled', true);
                                        $set('uploaded', false);
                                        $set('log', $response->body());

                                        Notification::make()
                                            ->title(trans('admin/node.diagnostics.logs_pulled'))
                                            ->success()
                                            ->send();
                                    } catch (ConnectionException $e) {
                                        Notification::make()
                                            ->title(trans('admin/node.error_connecting', ['node' => $node->name]))
                                            ->body($e->getMessage())
                                            ->danger()
                                            ->send();

                                    }
                                }),
                            Action::make('upload')
                                ->tooltip(trans('admin/node.diagnostics.upload'))
                                ->visible(fn (Get $get) => $get('pulled') ?? false)
                                ->icon(TablerIcon::CloudUpload)
                                ->action(function (Get $get, Set $set) {
                                    try {
                                        $response = Http::asMultipart()
                                            ->attach('c', $get('log'))
                                            ->attach('e', '14d')
                                            ->post('https://logs.pelican.dev');

                                        if ($response->failed()) {
                                            Notification::make()
                                                ->title(trans('admin/node.diagnostics.upload_failed'))
                                                ->body(fn (): string => $response->status() . ' - ' . $response->body())
                                                ->danger()
                                                ->send();

                                            return;
                                        }

                                        $data = $response->json();
                                        $url = $data['url'];

                                        Notification::make()
                                            ->title(trans('admin/node.diagnostics.logs_uploaded'))
                                            ->body("{$url}")
                                            ->success()
                                            ->actions([
                                                Action::make('exclude_viewLogs')
                                                    ->label(trans('admin/node.diagnostics.view_logs'))
                                                    ->url($url)
                                                    ->openUrlInNewTab(true),
                                            ])
                                            ->persistent()
                                            ->send();
                                        $set('log', $url);
                                        $set('pulled', false);
                                        $set('uploaded', true);

                                    } catch (Exception $e) {
                                        Notification::make()
                                            ->title(trans('admin/node.diagnostics.upload_failed'))
                                            ->body($e->getMessage())
                                            ->danger()
                                            ->send();
                                    }
                                }),
                            Action::make('clear')
                                ->tooltip(trans('admin/node.diagnostics.clear'))
                                ->visible(fn (Get $get) => $get('pulled') ?? false)
                                ->icon(TablerIcon::Trash)->color('danger')
                                ->action(function (Get $get, Set $set, EditNode|ViewNode $livewire) {
                                    $set('pulled', false);
                                    $set('uploaded', false);
                                    $set('log', null);
                                    $livewire->refresh();
                                }
                                ),
                        ])
                        ->schema([
                            ToggleButtons::make('include_endpoints')
                                ->label(trans('admin/node.diagnostics.include_endpoints'))
                                ->hintIcon(TablerIcon::QuestionMark)->inline()
                                ->hintIconTooltip(trans('admin/node.diagnostics.include_endpoints_hint'))
                                ->formatStateUsing(fn (): int => 1)
                                ->required()
                                ->boolean(),
                            ToggleButtons::make('include_logs')
                                ->label(trans('admin/node.diagnostics.include_logs'))
                                ->live()
                                ->required()
                                ->hintIcon(TablerIcon::QuestionMark)->inline()
                                ->hintIconTooltip(trans('admin/node.diagnostics.include_logs_hint'))
                                ->formatStateUsing(fn (): int => 1)
                                ->boolean(),
                            Slider::make('log_lines')
                                ->label(trans('admin/node.diagnostics.log_lines'))
                                ->columnSpan(2)
                                ->hiddenLabel()
                                ->live()
                                ->tooltips(RawJs::make(<<<'JS'
                                            `${$value} lines`
                                            JS))
                                ->visible(fn (Get $get) => $get('include_logs'))
                                ->range(minValue: 100, maxValue: 500)
                                ->pips(PipsMode::Steps, density: 10)
                                ->step(50)
                                ->formatStateUsing(fn (): int => 200)
                                ->fillTrack(),
                            Hidden::make('pulled'),
                            Hidden::make('uploaded'),
                        ]),
                    Textarea::make('log')
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->rows(35)
                        ->visible(fn (Get $get): bool => ($get('pulled') ?? false) || ($get('uploaded') ?? false)),
                ]),
        ];
    }

    private static function isIncompatibleWings(Node $node, SoftwareVersionService $versionService): bool
    {
        $version = $node->systemInformation()['version'] ?? null;

        return $version !== null && !$versionService->isCompatibleWings($version);
    }
}

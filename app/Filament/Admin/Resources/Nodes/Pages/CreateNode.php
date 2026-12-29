<?php

namespace App\Filament\Admin\Resources\Nodes\Pages;

use App\Enums\TablerIcon;
use App\Filament\Admin\Resources\Nodes\NodeResource;
use App\Models\Node;
use App\Traits\Filament\CanCustomizeFormComponents;
use App\Traits\Filament\CanCustomizeHeaderActions;
use App\Traits\Filament\CanCustomizeHeaderWidgets;
use App\Traits\Filament\CanCustomizeSteps;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconSize;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class CreateNode extends CreateRecord
{
    use CanCustomizeFormComponents;
    use CanCustomizeHeaderActions;
    use CanCustomizeHeaderWidgets;
    use CanCustomizeSteps;

    protected static string $resource = NodeResource::class;

    protected static bool $canCreateAnother = false;

    public function form(Schema $schema): Schema
    {
        return static::applyCustomFormComponents($schema
            ->components([
                Wizard::make($this->getSteps())
                    ->columnSpanFull()
                    ->nextAction(fn (Action $action) => $action->tooltip(fn () => $action->getLabel())->iconButton()->iconSize(IconSize::ExtraLarge)->icon(TablerIcon::ArrowRight))
                    ->previousAction(fn (Action $action) => $action->tooltip(fn () => $action->getLabel())->iconButton()->iconSize(IconSize::ExtraLarge)->icon(TablerIcon::ArrowLeft))
                    ->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                        <x-filament::icon-button
                            type="submit"
                            iconSize="xl"
                            icon="tabler-plus"
                            tooltip="{{ trans('admin/node.create') }}"
                        >
                            {{ trans('admin/node.create') }}
                        </x-filament::icon-button>
                    BLADE))),
            ]));
    }

    /** @return Step[] */
    protected function getDefaultSteps(): array
    {
        return [
            Step::make('basic')
                ->label(trans('admin/node.tabs.basic_settings'))
                ->icon(TablerIcon::Server)
                ->columnSpanFull()
                ->columns([
                    'default' => 1,
                    'md' => 2,
                    'lg' => 4,
                ])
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
                        ->inline()
                        ->required()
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
                        ->default(fn (): string => request()->isSecure() ? 'https' : 'http')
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
            Step::make('advanced')
                ->label(trans('admin/node.tabs.advanced_settings'))
                ->icon(TablerIcon::ServerCog)
                ->columnSpanFull()
                ->columns([
                    'default' => 2,
                    'sm' => 3,
                    'md' => 3,
                    'lg' => 4,
                ])
                ->schema([
                    ToggleButtons::make('maintenance_mode')
                        ->required()
                        ->label(trans('admin/node.maintenance_mode'))->inline()
                        ->columnSpan(1)
                        ->default(false)
                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.maintenance_mode_help'))
                        ->options([
                            true => trans('admin/node.enabled'),
                            false => trans('admin/node.disabled'),
                        ])
                        ->colors([
                            true => 'danger',
                            false => 'success',
                        ]),
                    ToggleButtons::make('public')
                        ->required()
                        ->default(true)
                        ->columnSpan(1)
                        ->label(trans('admin/node.use_for_deploy'))->inline()
                        ->options([
                            true => trans('admin/node.yes'),
                            false => trans('admin/node.no'),
                        ])
                        ->colors([
                            true => 'success',
                            false => 'danger',
                        ]),
                    TagsInput::make('tags')
                        ->label(trans('admin/node.tags'))
                        ->columnSpan(2),
                    TextInput::make('upload_size')
                        ->label(trans('admin/node.upload_limit'))
                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.upload_limit_help'))
                        ->columnSpan(1)
                        ->numeric()->required()
                        ->default(256)
                        ->minValue(1)
                        ->suffix(config('panel.use_binary_prefix') ? 'MiB' : 'MB'),
                    TextInput::make('daemon_base')
                        ->label(trans('admin/node.daemon_base'))
                        ->placeholder('/var/lib/pelican/volumes')
                        ->hintIcon(TablerIcon::QuestionMark, trans('admin/node.daemon_base_help'))
                        ->columnSpan(1)
                        ->required()
                        ->default('/var/lib/pelican/volumes')
                        ->rule('regex:/^([\/][\d\w.\-\/]+)$/'),
                    TextInput::make('daemon_sftp')
                        ->columnSpan(1)
                        ->label(trans('admin/node.sftp_port'))
                        ->minValue(1)
                        ->maxValue(65535)
                        ->default(2022)
                        ->required()
                        ->integer(),
                    TextInput::make('daemon_sftp_alias')
                        ->columnSpan(1)
                        ->label(trans('admin/node.sftp_alias'))
                        ->helperText(trans('admin/node.sftp_alias_help')),
                    Grid::make()
                        ->columns(6)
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
                                ->options([
                                    true => trans('admin/node.unlimited'),
                                    false => trans('admin/node.limited'),
                                ])
                                ->colors([
                                    true => 'primary',
                                    false => 'warning',
                                ])
                                ->columnSpan(2),
                            TextInput::make('memory')
                                ->dehydratedWhenHidden()
                                ->hidden(fn (Get $get) => $get('unlimited_mem'))
                                ->label(trans('admin/node.memory_limit'))->inlineLabel()
                                ->suffix(config('panel.use_binary_prefix') ? 'MiB' : 'MB')
                                ->columnSpan(2)
                                ->numeric()
                                ->minValue(0)
                                ->default(0)
                                ->required(),
                            TextInput::make('memory_overallocate')
                                ->dehydratedWhenHidden()
                                ->label(trans('admin/node.overallocate'))->inlineLabel()
                                ->hidden(fn (Get $get) => $get('unlimited_mem'))
                                ->columnSpan(2)
                                ->numeric()
                                ->minValue(-1)
                                ->maxValue(100)
                                ->default(0)
                                ->suffix('%')
                                ->required(),
                        ]),
                    Grid::make()
                        ->columns(6)
                        ->columnSpanFull()
                        ->schema([
                            ToggleButtons::make('unlimited_disk')
                                ->dehydrated()
                                ->label(trans('admin/node.disk'))->inlineLabel()->inline()
                                ->live()
                                ->required()
                                ->afterStateUpdated(fn (Set $set) => $set('disk', 0))
                                ->afterStateUpdated(fn (Set $set) => $set('disk_overallocate', 0))
                                ->formatStateUsing(fn (Get $get): bool => $get('disk') == 0)
                                ->options([
                                    true => trans('admin/node.unlimited'),
                                    false => trans('admin/node.limited'),
                                ])
                                ->colors([
                                    true => 'primary',
                                    false => 'warning',
                                ])
                                ->columnSpan(2),
                            TextInput::make('disk')
                                ->dehydratedWhenHidden()
                                ->hidden(fn (Get $get) => $get('unlimited_disk'))
                                ->label(trans('admin/node.disk_limit'))->inlineLabel()
                                ->suffix(config('panel.use_binary_prefix') ? 'MiB' : 'MB')
                                ->columnSpan(2)
                                ->numeric()
                                ->minValue(0)
                                ->default(0)
                                ->required(),
                            TextInput::make('disk_overallocate')
                                ->dehydratedWhenHidden()
                                ->hidden(fn (Get $get) => $get('unlimited_disk'))
                                ->label(trans('admin/node.overallocate'))->inlineLabel()
                                ->columnSpan(2)
                                ->numeric()
                                ->minValue(-1)
                                ->maxValue(100)
                                ->default(0)
                                ->suffix('%')
                                ->required(),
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
                                ->options([
                                    true => trans('admin/node.unlimited'),
                                    false => trans('admin/node.limited'),
                                ])
                                ->colors([
                                    true => 'primary',
                                    false => 'warning',
                                ])
                                ->columnSpan(2),
                            TextInput::make('cpu')
                                ->dehydratedWhenHidden()
                                ->hidden(fn (Get $get) => $get('unlimited_cpu'))
                                ->label(trans('admin/node.cpu_limit'))->inlineLabel()
                                ->suffix('%')
                                ->columnSpan(2)
                                ->numeric()
                                ->default(0)
                                ->minValue(0)
                                ->required(),
                            TextInput::make('cpu_overallocate')
                                ->dehydratedWhenHidden()
                                ->hidden(fn (Get $get) => $get('unlimited_cpu'))
                                ->label(trans('admin/node.overallocate'))->inlineLabel()
                                ->columnSpan(2)
                                ->numeric()
                                ->default(0)
                                ->minValue(-1)
                                ->maxValue(100)
                                ->suffix('%')
                                ->required(),
                        ]),
                ]),
        ];
    }

    protected function getRedirectUrlParameters(): array
    {
        // Filament keys a tab by its translated label, so build the key the same way for every language.
        return [
            'tab' => Str::slug(Str::transliterate(trans('admin/node.tabs.config_file'), strict: true)) . '::data::tab',
        ];
    }

    protected function getFormActions(): array
    {
        return [];
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (!$data['behind_proxy']) {
            $data['daemon_listen'] = $data['daemon_connect'];
        }

        return $data;
    }
}

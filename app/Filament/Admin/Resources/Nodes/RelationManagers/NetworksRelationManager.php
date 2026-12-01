<?php

namespace App\Filament\Admin\Resources\Nodes\RelationManagers;

use App\Enums\TablerIcon;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Services\Allocations\NetworkInterfaceAssignmentService;
use BackedEnum;
use Closure;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * @method Node getOwnerRecord()
 */
class NetworksRelationManager extends RelationManager
{
    protected static string $relationship = 'networkInterfaces';

    protected static string|BackedEnum|null $icon = TablerIcon::TopologyRing;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return trans('admin/node.networks.title');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return user()?->can('view', $ownerRecord) ?? false;
    }

    /**
     * Interfaces that already reference the given network name, for example the leftovers
     * of a network that was deleted and is now being created again.
     *
     * @return Collection<int, NetworkInterface>
     */
    private static function interfacesOn(Node $node, ?string $name): Collection
    {
        $name = trim((string) $name);
        if ($name === '') {
            return new Collection();
        }

        return $node->networkInterfaces()->where('network', $name)->get();
    }

    /**
     * The smallest subnet that keeps every given address inside it. A single address
     * falls back to a /24 or /64, which is a saner starting point than a /32.
     *
     * @param  string[]  $addresses
     */
    private static function suggestRange(string $family, array $addresses): string
    {
        $packed = @inet_pton($addresses[0]);
        if ($packed === false) {
            return '';
        }

        $bytes = strlen($packed);
        $bits = $bytes * 8;

        // One address has nothing to cover, so it gets a workable block instead of a /32.
        $prefix = $bits;
        if (count($addresses) === 1) {
            $prefix = $family === 'ipv4' ? 24 : 64;
        } else {
            // Otherwise keep the longest prefix that still holds every address.
            foreach (array_slice($addresses, 1) as $address) {
                $other = @inet_pton($address);
                if ($other === false || strlen($other) !== $bytes) {
                    continue;
                }

                $common = 0;
                for ($i = 0; $i < $bytes; $i++) {
                    $difference = ord($packed[$i]) ^ ord($other[$i]);
                    if ($difference === 0) {
                        $common += 8;

                        continue;
                    }

                    $common += 8 - strlen(decbin($difference));

                    break;
                }

                $prefix = min($prefix, $common);
            }

            // Never hand back something narrower than a /24 or /64; the block is easier to
            // fit alongside other networks and still holds every address.
            $prefix = min($prefix, $family === 'ipv4' ? 24 : 64);
        }

        $network = substr($packed, 0, intdiv($prefix, 8));

        if ($prefix % 8 !== 0) {
            $mask = (0xFF << (8 - $prefix % 8)) & 0xFF;
            $network .= chr(ord($packed[intdiv($prefix, 8)]) & $mask);
        }

        $network = str_pad($network, $bytes, "\0");
        $address = @inet_ntop($network);

        return $address === false ? '' : $address . '/' . $prefix;
    }

    /**
     * The last address of an IPv4 range. Docker keeps it back as the broadcast address.
     */
    private static function broadcastOf(string $range): ?string
    {
        if (!str_contains($range, '/')) {
            return null;
        }

        [$subnet, $bits] = explode('/', $range, 2);
        $packed = @inet_pton($subnet);

        if ($packed === false || strlen($packed) !== 4 || !ctype_digit($bits)) {
            return null;
        }

        $prefix = (int) $bits;
        for ($i = 0; $i < 32; $i++) {
            if ($i < $prefix) {
                continue;
            }

            $byte = intdiv($i, 8);
            $packed[$byte] = chr(ord($packed[$byte]) | (0x80 >> ($i % 8)));
        }

        $address = @inet_ntop($packed);

        return $address === false ? null : $address;
    }

    /**
     * The first host after the network address that no existing interface holds.
     *
     * @param  string[]  $used
     */
    private static function suggestGateway(string $family, string $range, array $used): string
    {
        if ($range === '') {
            return '';
        }

        $packed = @inet_pton(explode('/', $range, 2)[0]);
        if ($packed === false) {
            return '';
        }

        $broadcast = $family === 'ipv4' ? self::broadcastOf($range) : null;

        // Skip the network address itself, then walk up until a free host is found.
        while (true) {
            for ($i = strlen($packed) - 1; $i >= 0; $i--) {
                $packed[$i] = chr((ord($packed[$i]) + 1) & 0xFF);
                if ($packed[$i] !== "\0") {
                    break;
                }
            }

            $candidate = @inet_ntop($packed);
            if ($candidate === false) {
                return '';
            }

            // Running past the last host means the subnet is full; an address outside it
            // would be rejected by the field's own rule.
            if (!NetworkInterfaceAssignmentService::ipInCidr($candidate, $range)) {
                return '';
            }

            if ($candidate === $broadcast) {
                continue;
            }

            if (!self::inList($candidate, $used) && !self::isNetworkAddress($candidate, $family)) {
                return $candidate;
            }
        }
    }

    /**
     * @param  string[]  $addresses
     */
    private static function inList(string $address, array $addresses): bool
    {
        foreach ($addresses as $known) {
            if (NetworkInterfaceAssignmentService::sameIp($address, $known)) {
                return true;
            }
        }

        return false;
    }

    private static function isNetworkAddress(string $address, string $family): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }

        $host = $family === 'ipv4' ? 1 : 8;

        return trim(substr($packed, -$host), "\0") === '';
    }

    public function table(Table $table): Table
    {
        $node = $this->getOwnerRecord();

        $interfaceCounts = fn () => once(fn () => $node->networkInterfaces()
            ->selectRaw('network, count(*) as aggregate')
            ->groupBy('network')
            ->pluck('aggregate', 'network'));

        // Wings rejects malformed prefixes, so catch them here before the round trip.
        $validPrefix = function (mixed $value, bool $v4): bool {
            $value = is_string($value) ? trim($value) : '';

            if ($value === '' || !str_contains($value, '/')) {
                return $value === '';
            }

            [$address, $bits] = explode('/', $value, 2);

            if (filter_var($address, FILTER_VALIDATE_IP, $v4 ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6) === false) {
                return false;
            }

            return ctype_digit($bits) && (int) $bits <= ($v4 ? 32 : 128);
        };

        $gatewayRules = fn (string $family): Closure => function (Get $get) use ($family): Closure {
            return function ($attribute, $value, $fail) use ($family, $get): void {
                if (blank($value)) {
                    return;
                }

                $range = trim((string) $get("{$family}_range"));

                if ($range === '') {
                    $fail(trans('admin/node.networks.gateway_needs_range'));

                    return;
                }

                if (!NetworkInterfaceAssignmentService::ipInCidr(trim((string) $value), $range)) {
                    $fail(trans('admin/node.networks.gateway_outside_range'));
                }
            };
        };

        return $table
            ->relationship(null)
            ->query(null)
            ->recordAction(null)
            ->recordUrl(null)
            ->heading(null)
            ->paginated(false)
            ->records(fn () => collect($node->dockerNetworks())
                ->map(fn (array $network) => [...$network, '__key' => $network['name']])
                ->all())
            ->columns([
                TextColumn::make('name')
                    ->label(trans('admin/node.networks.name')),
                TextColumn::make('ipv4_range')
                    ->label(trans('admin/node.networks.ipv4_range'))
                    ->state(fn (array $record) => $record['ipv4_enabled'] ? ($record['ipv4_range'] ?: trans('admin/node.enabled')) : null)
                    ->placeholder(trans('admin/node.disabled')),
                TextColumn::make('ipv4_gateway')
                    ->label(trans('admin/node.networks.ipv4_gateway'))
                    ->state(fn (array $record) => $record['ipv4_gateway'] ?: null)
                    ->placeholder('-'),
                TextColumn::make('ipv6_range')
                    ->label(trans('admin/node.networks.ipv6_range'))
                    ->state(fn (array $record) => $record['ipv6_enabled'] ? ($record['ipv6_range'] ?: trans('admin/node.enabled')) : null)
                    ->placeholder(trans('admin/node.disabled')),
                TextColumn::make('ipv6_gateway')
                    ->label(trans('admin/node.networks.ipv6_gateway'))
                    ->state(fn (array $record) => $record['ipv6_gateway'] ?: null)
                    ->placeholder('-'),
                TextColumn::make('interfaces_count')
                    ->label(trans('admin/node.interfaces.title'))
                    ->state(fn (array $record) => (int) ($interfaceCounts()->get($record['name']) ?? 0)),
            ])
            ->emptyStateHeading(trans('admin/node.networks.no_networks'))
            ->recordActions([
                Action::make('exclude_delete')
                    ->label(trans('filament-actions::delete.single.label'))
                    ->icon(TablerIcon::Trash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(trans('admin/node.networks.delete'))
                    ->modalDescription(fn (array $record) => trans('admin/node.networks.delete_description', ['name' => $record['name']]))
                    ->authorize(fn () => user()?->can('update', $node))
                    ->visible(fn (array $record) => !$this->isReadOnly() && !in_array($record['name'], ['bridge', $node->defaultDockerNetworkName()], true))
                    ->action(function (array $record) use ($node) {
                        try {
                            $node->deleteDockerNetwork($record['name']);

                            Notification::make()
                                ->title(trans('admin/node.networks.deleted', ['name' => $record['name']]))
                                ->success()
                                ->send();
                        } catch (Exception $exception) {
                            Notification::make()
                                ->title(trans('admin/node.networks.delete_failed'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }

                        $this->resetTable();
                    }),
            ])
            ->toolbarActions([
                Action::make('refresh')
                    ->hiddenLabel()
                    ->icon(TablerIcon::Refresh)
                    ->tooltip(trans('admin/node.refresh'))
                    ->action(function () use ($node) {
                        $node->dockerNetworks(refresh: true);
                        $this->resetTable();
                    }),
                Action::make('create_network')
                    ->hiddenLabel()
                    ->icon(TablerIcon::Plus)
                    ->tooltip(trans('admin/node.networks.create'))
                    ->modalHeading(trans('admin/node.networks.create'))
                    ->visible(fn () => !$this->isReadOnly())
                    ->authorize(fn () => user()?->can('update', $node))
                    ->schema([
                        Hidden::make('seeded_from'),
                        Html::make(new HtmlString(
                            '<style>
                                /* The prefix is pulled outside the field, so the wrapper may not clip it. */
                                .fi-input-wrp:has(.gw-toggle) { position: relative; z-index: 1; overflow: visible; }
                                /* Outside the field, in the gutter before it, so the box stays aligned.
                                   The z-index lifts it over the label column, which paints later. */
                                .fi-input-wrp:has(.gw-toggle) .fi-input-wrp-prefix { position: absolute; inset-inline-end: 100%; margin-inline-end: 0.4rem; top: 50%; transform: translateY(-50%); z-index: 2; }
                            </style>'
                        )),
                        TextInput::make('name')
                            ->label(trans('admin/node.networks.name'))
                            ->inlineLabel()
                            ->required()
                            ->maxLength(255)
                            ->regex('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/')
                            ->live(debounce: 500)
                            ->afterStateUpdated(function (?string $state, Set $set, Get $get) use ($node) {
                                // A recreated network with the same name has to keep serving the
                                // interfaces that outlived the original, so seed the form with
                                // the address space those interfaces already use.
                                $interfaces = self::interfacesOn($node, $state);

                                // Seeds belong to the name they came from, so leaving that name
                                // clears them instead of carrying another network's space along.
                                $reseeding = filled($state) && $interfaces->isNotEmpty();
                                if (!$reseeding && blank($get('seeded_from'))) {
                                    return;
                                }

                                $set('seeded_from', $reseeding ? $state : null);
                                $set('enable_ipv4', true);
                                $set('enable_ipv6', false);
                                $set('ipv4_range', null);
                                $set('ipv4_gateway', null);
                                $set('set_ipv4_gateway', false);
                                $set('ipv6_range', null);
                                $set('ipv6_gateway', null);
                                $set('set_ipv6_gateway', false);

                                if (!$reseeding) {
                                    return;
                                }

                                $ipv4 = $interfaces->pluck('ipv4_address')->filter()->values()->all();
                                $ipv6 = $interfaces->pluck('ipv6_address')->filter()->values()->all();

                                if ($ipv4 !== []) {
                                    // Only tick the gateway when one could be suggested, so a
                                    // prefilled value is both visible and actually submitted.
                                    $range = self::suggestRange('ipv4', $ipv4);
                                    $gateway = self::suggestGateway('ipv4', $range, $ipv4);
                                    $set('ipv4_range', $range);
                                    $set('ipv4_gateway', $gateway);
                                    $set('set_ipv4_gateway', $gateway !== '');
                                }

                                if ($ipv6 !== []) {
                                    $range = self::suggestRange('ipv6', $ipv6);
                                    $gateway = self::suggestGateway('ipv6', $range, $ipv6);
                                    $set('enable_ipv6', true);
                                    $set('ipv6_range', $range);
                                    $set('ipv6_gateway', $gateway);
                                    $set('set_ipv6_gateway', $gateway !== '');
                                }
                            })
                            ->helperText(fn (?string $state) => self::interfacesOn($node, $state)->isEmpty()
                                ? null
                                : trans('admin/node.networks.existing_interfaces', ['count' => self::interfacesOn($node, $state)->count()])),
                        Select::make('driver')
                            ->label(trans('admin/node.networks.driver'))
                            ->inlineLabel()
                            ->options([
                                'bridge' => 'bridge',
                                'macvlan' => 'macvlan',
                                'ipvlan' => 'ipvlan',
                                'overlay' => 'overlay',
                            ])
                            ->default('bridge')
                            ->selectablePlaceholder(false)
                            ->required(),
                        Toggle::make('enable_ipv4')
                            ->label(trans('admin/node.networks.enable_ipv4'))
                            ->inlineLabel()
                            ->default(true)
                            ->live(),
                        TextInput::make('ipv4_range')
                            ->label(trans('admin/node.networks.ipv4_range'))
                            ->inlineLabel()
                            ->placeholder('10.27.0.0/24')
                            ->rule(fn () => function ($attribute, $value, $fail) use ($validPrefix): void {
                                if (!$validPrefix($value, true)) {
                                    $fail(trans('admin/node.networks.invalid_range'));
                                }
                            })
                            ->visible(fn (Get $get) => (bool) $get('enable_ipv4')),
                        Hidden::make('set_ipv4_gateway')->default(false),
                        TextInput::make('ipv4_gateway')
                            ->label(trans('admin/node.networks.ipv4_gateway'))
                            ->inlineLabel()
                            ->placeholder('10.27.0.1')
                            ->ipv4()
                            ->rule($gatewayRules('ipv4'))
                            // A prefix action renders inside the field, so the input keeps the
                            // same left edge as every other one and the tick sits before it.
                            ->prefixAction(
                                Action::make('set_ipv4_gateway')
                                    ->icon(fn (Get $get) => $get('set_ipv4_gateway') ? TablerIcon::Checkbox : TablerIcon::Square)
                                    ->color(fn (Get $get) => $get('set_ipv4_gateway') ? 'primary' : 'gray')
                                    ->tooltip(trans('admin/node.networks.set_gateway'))
                                    ->extraAttributes(['class' => 'gw-toggle'])
                                    ->action(fn (Get $get, Set $set) => $set('set_ipv4_gateway', !$get('set_ipv4_gateway')))
                            )
                            ->disabled(fn (Get $get) => !$get('set_ipv4_gateway'))
                            ->visible(fn (Get $get) => (bool) $get('enable_ipv4')),
                        Toggle::make('enable_ipv6')
                            ->label(trans('admin/node.networks.enable_ipv6'))
                            ->inlineLabel()
                            ->default(false)
                            ->live(),
                        TextInput::make('ipv6_range')
                            ->label(trans('admin/node.networks.ipv6_range'))
                            ->inlineLabel()
                            ->placeholder('fd00:27::/64')
                            ->rule(fn () => function ($attribute, $value, $fail) use ($validPrefix): void {
                                if (!$validPrefix($value, false)) {
                                    $fail(trans('admin/node.networks.invalid_range'));
                                }
                            })
                            ->visible(fn (Get $get) => (bool) $get('enable_ipv6')),
                        Hidden::make('set_ipv6_gateway')->default(false),
                        TextInput::make('ipv6_gateway')
                            ->label(trans('admin/node.networks.ipv6_gateway'))
                            ->inlineLabel()
                            ->placeholder('fd00:27::1')
                            ->ipv6()
                            ->rule($gatewayRules('ipv6'))
                            ->prefixAction(
                                Action::make('set_ipv6_gateway')
                                    ->icon(fn (Get $get) => $get('set_ipv6_gateway') ? TablerIcon::Checkbox : TablerIcon::Square)
                                    ->color(fn (Get $get) => $get('set_ipv6_gateway') ? 'primary' : 'gray')
                                    ->tooltip(trans('admin/node.networks.set_gateway'))
                                    ->extraAttributes(['class' => 'gw-toggle'])
                                    ->action(fn (Get $get, Set $set) => $set('set_ipv6_gateway', !$get('set_ipv6_gateway')))
                            )
                            ->disabled(fn (Get $get) => !$get('set_ipv6_gateway'))
                            ->visible(fn (Get $get) => (bool) $get('enable_ipv6')),
                        Section::make(trans('admin/node.tabs.advanced_settings'))
                            ->collapsible()
                            ->collapsed()
                            ->schema([
                                Toggle::make('internal')
                                    ->label(trans('admin/node.networks.internal'))
                                    ->helperText(trans('admin/node.networks.internal_help'))
                                    ->inlineLabel()
                                    ->default(false),
                                Toggle::make('attachable')
                                    ->label(trans('admin/node.networks.attachable'))
                                    ->helperText(trans('admin/node.networks.attachable_help'))
                                    ->inlineLabel()
                                    ->default(false),
                                KeyValue::make('options')
                                    ->label(trans('admin/node.networks.options'))
                                    ->rule(fn () => function ($attribute, $value, $fail): void {
                                        $options = (array) $value;

                                        if (count($options) > 32) {
                                            $fail(trans('admin/node.networks.too_many_options'));

                                            return;
                                        }

                                        foreach ($options as $key => $option) {
                                            if (trim((string) $key) === '' || strlen((string) $key) > 128 || strlen((string) $option) > 128) {
                                                $fail(trans('admin/node.networks.invalid_option'));

                                                return;
                                            }
                                        }
                                    })
                                    ->default([]),
                            ]),
                    ])
                    ->action(function (array $data) use ($node) {
                        $enableIpv4 = (bool) ($data['enable_ipv4'] ?? true);
                        $enableIpv6 = (bool) ($data['enable_ipv6'] ?? false);
                        $setIpv4Gateway = (bool) ($data['set_ipv4_gateway'] ?? false);
                        $setIpv6Gateway = (bool) ($data['set_ipv6_gateway'] ?? false);

                        try {
                            $network = $node->createDockerNetwork([
                                'name' => trim((string) $data['name']),
                                'driver' => (string) ($data['driver'] ?? 'bridge'),
                                'enable_ipv4' => $enableIpv4,
                                'enable_ipv6' => $enableIpv6,
                                'ipv4_range' => $enableIpv4 ? trim((string) ($data['ipv4_range'] ?? '')) : '',
                                'ipv4_gateway' => $enableIpv4 && $setIpv4Gateway ? trim((string) ($data['ipv4_gateway'] ?? '')) : '',
                                'ipv6_range' => $enableIpv6 ? trim((string) ($data['ipv6_range'] ?? '')) : '',
                                'ipv6_gateway' => $enableIpv6 && $setIpv6Gateway ? trim((string) ($data['ipv6_gateway'] ?? '')) : '',
                                'internal' => (bool) ($data['internal'] ?? false),
                                'attachable' => (bool) ($data['attachable'] ?? false),
                                'options' => array_map(
                                    fn ($value) => (string) $value,
                                    array_filter(
                                        (array) ($data['options'] ?? []),
                                        fn ($value, $key) => filled($key) && $value !== null,
                                        ARRAY_FILTER_USE_BOTH
                                    )
                                ),
                            ]);

                            Notification::make()
                                ->title(trans('admin/node.networks.created', ['name' => $data['name']]))
                                ->success()
                                ->send();

                            // The network exists again, but its old interfaces only work if the
                            // recreated subnet still serves their addresses.
                            $recreated = ['ipv4_enabled' => $enableIpv4, 'ipv6_enabled' => $enableIpv6]
                                + array_intersect_key($network, array_flip(['ipv4_range', 'ipv6_range', 'ipv4_gateway', 'ipv6_gateway']));

                            $unusable = self::interfacesOn($node, $data['name'])
                                ->filter(fn (NetworkInterface $interface) => $interface->problemAgainst($recreated) !== null);

                            if ($unusable->isNotEmpty()) {
                                Notification::make()
                                    ->title(trans('admin/node.networks.created_unusable', ['count' => $unusable->count()]))
                                    ->body(trans('admin/node.networks.created_unusable_body'))
                                    ->warning()
                                    ->persistent()
                                    ->send();
                            }
                        } catch (Exception $exception) {
                            Notification::make()
                                ->title(trans('admin/node.networks.create_failed'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();

                            throw new Halt();
                        }

                        $this->resetTable();

                        // The network exists now, so nothing below may report it as failed. Its
                        // old interfaces only work if the recreated subnet still serves them.
                        try {
                            $recreated = [
                                'ipv4_enabled' => $enableIpv4,
                                'ipv6_enabled' => $enableIpv6,
                                'ipv4_range' => (string) ($network['ipv4_range'] ?? ''),
                                'ipv6_range' => (string) ($network['ipv6_range'] ?? ''),
                                'ipv4_gateway' => (string) ($network['ipv4_gateway'] ?? ''),
                                'ipv6_gateway' => (string) ($network['ipv6_gateway'] ?? ''),
                            ];

                            $unusable = self::interfacesOn($node, $data['name'])
                                ->filter(fn (NetworkInterface $interface) => $interface->problemAgainst($recreated) !== null);

                            if ($unusable->isNotEmpty()) {
                                Notification::make()
                                    ->title(trans('admin/node.networks.created_unusable', ['count' => $unusable->count()]))
                                    ->body(trans('admin/node.networks.created_unusable_body'))
                                    ->warning()
                                    ->persistent()
                                    ->send();
                            }
                        } catch (Exception $exception) {
                            report($exception);
                        }
                    }),
            ]);
    }
}

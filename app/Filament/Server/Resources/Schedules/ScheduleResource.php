<?php

namespace App\Filament\Server\Resources\Schedules;

use App\Enums\ScheduleFrequency;
use App\Enums\ScheduleStatus;
use App\Enums\TablerIcon;
use App\Facades\Activity;
use App\Filament\Components\Actions\ImportScheduleAction;
use App\Filament\Components\Tables\Columns\DateTimeColumn;
use App\Filament\Server\Resources\Schedules\Pages\CreateSchedule;
use App\Filament\Server\Resources\Schedules\Pages\EditSchedule;
use App\Filament\Server\Resources\Schedules\Pages\ListSchedules;
use App\Filament\Server\Resources\Schedules\Pages\ViewSchedule;
use App\Filament\Server\Resources\Schedules\RelationManagers\TasksRelationManager;
use App\Helpers\Utilities;
use App\Models\Schedule;
use App\Traits\Filament\BlockAccessInConflict;
use App\Traits\Filament\CanCustomizePages;
use App\Traits\Filament\CanCustomizeRelations;
use App\Traits\Filament\CanModifyForm;
use App\Traits\Filament\CanModifyTable;
use BackedEnum;
use Closure;
use Cron\CronExpression;
use Cron\FieldFactory;
use DateTime;
use Exception;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\HtmlString;
use Livewire\Component;
use Throwable;

class ScheduleResource extends Resource
{
    use BlockAccessInConflict;
    use CanCustomizePages;
    use CanCustomizeRelations;
    use CanModifyForm;
    use CanModifyTable;

    protected static ?string $model = Schedule::class;

    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = TablerIcon::Clock;

    /**
     * @throws Exception
     */
    public static function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->columns([
                'default' => 1,
                'lg' => 2,
            ])
            ->components([
                TextInput::make('name')
                    ->label(trans('server/schedule.name'))
                    ->columnSpanFull()
                    ->autocomplete(false)
                    ->columnSpanFull()
                    ->required(),
                Toggle::make('only_when_online')
                    ->label(trans('server/schedule.only_online'))
                    ->hintIcon(TablerIcon::QuestionMark, trans('server/schedule.only_online_hint'))
                    ->inline(false)
                    ->required()
                    ->default(1),
                Toggle::make('is_active')
                    ->label(trans('server/schedule.enabled'))
                    ->hintIcon(TablerIcon::QuestionMark, trans('server/schedule.enabled_hint'))
                    ->inline(false)
                    ->hiddenOn('view')
                    ->required()
                    ->default(1),
                ToggleButtons::make('status')
                    ->label(trans('server/schedule.status'))
                    ->enum(ScheduleStatus::class)
                    ->formatStateUsing(fn (?Schedule $schedule) => $schedule?->status->value ?? 'new')
                    ->options(fn (?Schedule $schedule): array => [$schedule?->status->value ?? 'new' => $schedule?->status->getLabel() ?? trans('server/schedule.schedule_status.new')])
                    ->visibleOn('view'),
                Section::make(trans('server/schedule.when'))
                    ->description(fn () => trans('server/schedule.timezone_note', ['timezone' => user()->timezone ?? 'UTC']))
                    ->schema([
                        ToggleButtons::make('frequency')
                            ->label(trans('server/schedule.frequency.label'))
                            ->options(ScheduleFrequency::class)
                            ->inline()
                            ->required()
                            ->live()
                            ->dehydrated(false)
                            ->afterStateHydrated(fn (ToggleButtons $component, Get $get) => $component->state(static::frequencyState($get)['frequency']->value))
                            ->afterStateUpdated(fn (Get $get, Set $set) => static::syncCron($get, $set))
                            ->columnSpanFull(),
                        Grid::make([
                            'default' => 1,
                            'md' => 3,
                        ])
                            ->hidden(fn (Get $get): bool => static::frequency($get) === ScheduleFrequency::Custom)
                            ->schema([
                                static::frequencyField(Select::make('interval_minutes'), ScheduleFrequency::Minutes)
                                    ->label(trans('server/schedule.interval'))
                                    ->prefix(trans('server/schedule.time.every'))
                                    ->suffix(trans('server/schedule.time.minutes'))
                                    ->options(array_combine(ScheduleFrequency::MINUTE_INTERVALS, array_map(strval(...), ScheduleFrequency::MINUTE_INTERVALS)))
                                    ->selectablePlaceholder(false),
                                static::frequencyField(Select::make('interval_hours'), ScheduleFrequency::Hourly)
                                    ->label(trans('server/schedule.interval'))
                                    ->prefix(trans('server/schedule.time.every'))
                                    ->suffix(trans('server/schedule.time.hours'))
                                    ->options(array_combine(ScheduleFrequency::HOUR_INTERVALS, array_map(strval(...), ScheduleFrequency::HOUR_INTERVALS)))
                                    ->selectablePlaceholder(false),
                                static::frequencyField(TextInput::make('at_minute'), ScheduleFrequency::Hourly)
                                    ->label(trans('server/schedule.at_minute'))
                                    ->suffix(trans('server/schedule.past_the_hour'))
                                    ->numeric()
                                    ->integer()
                                    ->minValue(0)
                                    ->maxValue(59),
                                static::frequencyField(ToggleButtons::make('days'), ScheduleFrequency::Weekly)
                                    ->label(trans('server/schedule.days'))
                                    ->multiple()
                                    ->inline()
                                    ->options([
                                        '1' => trans('server/schedule.time.monday'),
                                        '2' => trans('server/schedule.time.tuesday'),
                                        '3' => trans('server/schedule.time.wednesday'),
                                        '4' => trans('server/schedule.time.thursday'),
                                        '5' => trans('server/schedule.time.friday'),
                                        '6' => trans('server/schedule.time.saturday'),
                                        '0' => trans('server/schedule.time.sunday'),
                                    ])
                                    ->columnSpan(['md' => 2]),
                                static::frequencyField(Select::make('day_of_month'), ScheduleFrequency::Monthly)
                                    ->label(trans('server/schedule.day_of_month'))
                                    ->options(array_combine(range(1, 31), array_map(strval(...), range(1, 31))))
                                    ->selectablePlaceholder(false)
                                    ->helperText(fn (Get $get) => (int) $get('day_of_month') > 28 ? trans('server/schedule.day_of_month_hint') : null),
                                static::frequencyField(TimePicker::make('time'), ScheduleFrequency::Daily, ScheduleFrequency::Weekly, ScheduleFrequency::Monthly)
                                    ->label(trans('server/schedule.time_of_day'))
                                    ->seconds(false),
                            ]),
                        Text::make(trans('server/schedule.cron_syntax'))
                            ->visible(fn (Get $get): bool => static::frequency($get) === ScheduleFrequency::Custom)
                            ->hiddenOn('view'),
                        Group::make([
                            static::cronField('cron_minute', 0, 'minute', '*/5'),
                            static::cronField('cron_hour', 1, 'hour'),
                            static::cronField('cron_day_of_month', 2, 'day_of_month'),
                            static::cronField('cron_month', 3, 'month'),
                            static::cronField('cron_day_of_week', 4, 'day_of_week'),
                        ])
                            ->columns([
                                'default' => 2,
                                'lg' => 5,
                            ]),
                        Callout::make(fn (Get $get): string => static::summary($get))
                            ->description(fn (Get $get): ?HtmlString => static::nextRuns($get))
                            ->icon(TablerIcon::CalendarRepeat)
                            ->color('gray'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * @throws Throwable
     */
    public static function defaultTable(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(trans('server/schedule.name'))
                    ->searchable(),
                TextColumn::make('cron')
                    ->label(trans('server/schedule.cron'))
                    ->state(fn (Schedule $schedule): string => $schedule->cron_minute . ' ' . $schedule->cron_hour . ' ' . $schedule->cron_day_of_month . ' ' . $schedule->cron_month . ' ' . $schedule->cron_day_of_week)
                    ->description(fn (Schedule $schedule) => $schedule->timezone),
                TextColumn::make('status')
                    ->label(trans('server/schedule.status'))
                    ->state(fn (Schedule $schedule) => $schedule->status->getLabel())
                    ->color(fn (Schedule $schedule) => $schedule->status->getColor())
                    ->badge(),
                IconColumn::make('only_when_online')
                    ->label(trans('server/schedule.online_only'))
                    ->boolean()
                    ->sortable(),
                DateTimeColumn::make('last_run_at')
                    ->label(trans('server/schedule.last_run'))
                    ->placeholder(trans('server/schedule.never'))
                    ->since()
                    ->sortable(),
                DateTimeColumn::make('next_run_at')
                    ->label(trans('server/schedule.next_run'))
                    ->placeholder(trans('server/schedule.never'))
                    ->since()
                    ->sortable()
                    ->state(fn (Schedule $schedule) => $schedule->status === ScheduleStatus::Active ? $schedule->next_run_at : null),
            ])
            ->recordActions([
                ViewAction::make()
                    ->hidden(fn ($record) => static::getEditAuthorizationResponse($record)->allowed()),
                EditAction::make(),
                DeleteAction::make()
                    ->after(function (Schedule $schedule) {
                        Activity::event('server:schedule.delete')
                            ->subject($schedule)
                            ->property('name', $schedule->name)
                            ->log();
                    }),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->hiddenLabel()
                    ->icon(TablerIcon::CalendarPlus)
                    ->color('primary')
                    ->tooltip(trans('server/schedule.new')),
                ImportScheduleAction::make()
                    ->hiddenLabel()
                    ->icon(TablerIcon::FileImport)
                    ->color('success')
                    ->tooltip(trans('server/schedule.import')),
            ]);
    }

    /** @return class-string<RelationManager>[] */
    public static function getDefaultRelations(): array
    {
        return [
            TasksRelationManager::class,
        ];
    }

    /** @return array<string, PageRegistration> */
    public static function getDefaultPages(): array
    {
        return [
            'index' => ListSchedules::route('/'),
            'create' => CreateSchedule::route('/create'),
            'view' => ViewSchedule::route('/{record}'),
            'edit' => EditSchedule::route('/{record}/edit'),
        ];
    }

    /**
     * Shows a friendly field only for the given frequencies and keeps the cron fields in sync with it.
     *
     * @template TField of Field
     *
     * @param  TField  $field
     * @return TField
     */
    protected static function frequencyField(Field $field, ScheduleFrequency ...$frequencies): Field
    {
        return $field
            ->visible(fn (Get $get): bool => in_array(static::frequency($get), $frequencies, true))
            ->required()
            ->live(onBlur: $field instanceof TextInput)
            ->dehydrated(false)
            ->afterStateHydrated(fn (Field $component, Get $get) => $component->state(static::frequencyState($get)[$component->getName()]))
            ->afterStateUpdated(fn (Get $get, Set $set) => static::syncCron($get, $set));
    }

    protected static function cronField(string $name, int $position, string $key, string $default = '*'): TextInput
    {
        return TextInput::make($name)
            ->label(trans('server/schedule.time.' . $key))
            ->helperText(trans('server/schedule.cron_help.' . $key))
            ->default($default)
            ->required()
            ->live(onBlur: true)
            ->visible(fn (Get $get): bool => static::frequency($get) === ScheduleFrequency::Custom)
            ->dehydratedWhenHidden()
            ->afterStateUpdated(fn (Component $livewire, TextInput $component) => $livewire->validateOnly($component->getStatePath()))
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($position) {
                if (!is_string($value) || !(new FieldFactory())->getField($position)->validate(trim($value))) {
                    $fail(trans('server/schedule.cron_field_invalid'));
                }
            });
    }

    protected static function frequency(Get $get): ScheduleFrequency
    {
        $frequency = $get('frequency');

        return $frequency instanceof ScheduleFrequency ? $frequency : ScheduleFrequency::tryFrom((string) $frequency) ?? ScheduleFrequency::Custom;
    }

    /** @return array<string, string> */
    protected static function cron(Get $get): array
    {
        return [
            'cron_minute' => (string) ($get('cron_minute') ?? '*/5'),
            'cron_hour' => (string) ($get('cron_hour') ?? '*'),
            'cron_day_of_month' => (string) ($get('cron_day_of_month') ?? '*'),
            'cron_month' => (string) ($get('cron_month') ?? '*'),
            'cron_day_of_week' => (string) ($get('cron_day_of_week') ?? '*'),
        ];
    }

    /** @return array<string, mixed> */
    protected static function frequencyState(Get $get): array
    {
        return ScheduleFrequency::fromCron(...array_values(static::cron($get)));
    }

    protected static function syncCron(Get $get, Set $set): void
    {
        $cron = static::frequency($get)->toCron([
            'interval_minutes' => $get('interval_minutes'),
            'interval_hours' => $get('interval_hours'),
            'at_minute' => $get('at_minute'),
            'time' => $get('time'),
            'days' => $get('days'),
            'day_of_month' => $get('day_of_month'),
        ]);

        foreach ($cron ?? [] as $field => $value) {
            $set($field, $value);
        }
    }

    protected static function summary(Get $get): string
    {
        $state = static::frequencyState($get);
        $frequency = static::frequency($get);
        $runs = static::upcomingRuns($get);

        // A friendly mode can briefly hold an expression it can't describe (an empty day list, a value out of range).
        if ($runs === null || ($frequency !== ScheduleFrequency::Custom && $state['frequency'] !== $frequency)) {
            return trans('server/schedule.summary.invalid');
        }

        // A valid expression can still name a date that never comes, like the 31st of February.
        if ($runs === []) {
            return trans('server/schedule.summary.never');
        }

        $time = fn () => Carbon::createFromFormat('H:i', $state['time'])->locale(App::getLocale())->isoFormat('LT');

        return match ($frequency) {
            ScheduleFrequency::Minutes => trans_choice('server/schedule.summary.minutes', $state['interval_minutes']),
            ScheduleFrequency::Hourly => $state['at_minute'] === 0
                ? trans_choice('server/schedule.summary.hourly_on_the_hour', $state['interval_hours'])
                : trans_choice('server/schedule.summary.hourly', $state['interval_hours'], ['minute' => $state['at_minute']]),
            ScheduleFrequency::Daily => trans('server/schedule.summary.daily', ['time' => $time()]),
            ScheduleFrequency::Weekly => trans('server/schedule.summary.weekly', [
                'days' => collect(['1' => 'monday', '2' => 'tuesday', '3' => 'wednesday', '4' => 'thursday', '5' => 'friday', '6' => 'saturday', '0' => 'sunday'])
                    ->only($state['days'])
                    ->map(fn (string $day) => trans('server/schedule.time.' . $day))
                    ->join(', '),
                'time' => $time(),
            ]),
            ScheduleFrequency::Monthly => trans('server/schedule.summary.monthly', ['day' => $state['day_of_month'], 'time' => $time()]),
            ScheduleFrequency::Custom => trans('server/schedule.summary.custom', ['cron' => implode(' ', static::cron($get))]),
        };
    }

    /**
     * The next three runs in the user's timezone, an empty list when the schedule never runs, or null when it is invalid.
     *
     * @return list<DateTime>|null
     */
    protected static function upcomingRuns(Get $get): ?array
    {
        $timezone = user()->timezone ?? 'UTC';

        try {
            return array_values((new CronExpression(implode(' ', static::cron($get))))->getMultipleRunDates(3, now($timezone), timeZone: $timezone));
        } catch (Exception) {
            return null;
        }
    }

    protected static function nextRuns(Get $get): ?HtmlString
    {
        $runs = static::upcomingRuns($get);

        if (!$runs) {
            return null;
        }

        return new HtmlString(e(trans('server/schedule.next_runs')) . '<br>' . collect($runs)
            ->map(fn ($run) => e(Carbon::instance($run)->locale(App::getLocale())->isoFormat('llll')))
            ->join('<br>'));
    }

    public static function getNextRun(string $minute, string $hour, string $dayOfMonth, string $month, string $dayOfWeek, string $timezone = 'UTC'): Carbon
    {
        try {
            return Utilities::getScheduleNextRunDate($minute, $hour, $dayOfMonth, $month, $dayOfWeek, $timezone);
        } catch (Exception) {
            Notification::make()
                ->title(trans('server/schedule.notification_invalid_cron'))
                ->danger()
                ->send();

            throw new Halt();
        }
    }

    public static function getNavigationLabel(): string
    {
        return trans('server/schedule.title');
    }
}

<?php

namespace App\Filament\Admin\Resources\Activities;

use App\Enums\TablerIcon;
use App\Filament\Admin\Resources\Activities\Pages\ListActivities;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Components\Tables\Columns\DateTimeColumn;
use App\Models\ActivityLog;
use App\Models\ActivityLogSubject;
use App\Models\User;
use App\Traits\Filament\CanCustomizePages;
use App\Traits\Filament\CanCustomizeRelations;
use App\Traits\Filament\CanModifyTable;
use BackedEnum;
use Exception;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class ActivityResource extends Resource
{
    use CanCustomizePages;
    use CanCustomizeRelations;
    use CanModifyTable;

    protected static ?string $model = ActivityLog::class;

    protected static string|BackedEnum|null $navigationIcon = TablerIcon::Stack;

    /**
     * @throws Exception
     */
    public static function defaultTable(Table $table): Table
    {
        return $table
            ->paginated([25, 50])
            ->defaultPaginationPageOption(25)
            // Simple pagination skips the COUNT(*) over the whole activity log.
            ->paginationMode(PaginationMode::Simple)
            ->columns([
                TextColumn::make('event')
                    ->label(trans('admin/activity.event'))
                    ->html()
                    ->description(fn ($state, ActivityLog $activityLog) => $activityLog->isViaMcp() ? $state . ' · ' . trans('server/activity.via_mcp') : $state)
                    ->icon(fn (ActivityLog $activityLog) => $activityLog->getIcon())
                    ->formatStateUsing(fn (ActivityLog $activityLog) => $activityLog->getLabel()),
                TextColumn::make('user')
                    ->label(trans('admin/activity.user'))
                    ->state(fn (ActivityLog $activityLog) => self::actorName($activityLog))
                    ->tooltip(fn (ActivityLog $activityLog) => $activityLog->getIp() ?? '')
                    ->url(fn (ActivityLog $activityLog) => $activityLog->actor instanceof User && user()?->can('update', $activityLog->actor) ? EditUser::getUrl(['record' => $activityLog->actor]) : '')
                    ->grow(false),
                TextColumn::make('subjects')
                    ->label(trans('admin/activity.subject'))
                    ->state(fn (ActivityLog $activityLog) => $activityLog->subjects
                        ->map(fn (ActivityLogSubject $subject) => class_basename($subject->subject_type) . ' #' . $subject->subject_id)
                        ->unique()
                        ->join(', '))
                    ->grow(false),
                DateTimeColumn::make('timestamp')
                    ->label(trans('admin/activity.timestamp'))
                    ->since()
                    ->sortable()
                    ->grow(false),
            ])
            ->defaultSort('timestamp', 'desc')
            ->recordActions([
                ViewAction::make()
                    // Flatten before the form fills: KeyValue's state cast mistakes a nested
                    // assoc (first value an array) for its own row format and blanks it.
                    ->mutateRecordDataUsing(function (array $data) {
                        // Auth events also carry the IP in properties (withRequestMetadata), so
                        // gate both copies on seeIps, like getIp() does for the column.
                        $canSeeIps = user()?->can('seeIps activityLog') ?? false;

                        if (!$canSeeIps) {
                            unset($data['ip']);
                        }

                        $data['properties'] = collect(Arr::dot($data['properties'] ?? []))
                            ->reject(fn ($value, $key) => $key === 'ip' && !$canSeeIps)
                            ->map(fn ($value) => is_bool($value) || is_null($value) ? var_export($value, true) : $value)
                            ->all();

                        return $data;
                    })
                    ->schema([
                        TextEntry::make('event')
                            ->label(trans('admin/activity.event'))
                            ->state(fn (ActivityLog $activityLog) => new HtmlString($activityLog->getLabel())),
                        TextInput::make('user')
                            ->label(trans('admin/activity.user'))
                            ->formatStateUsing(function (ActivityLog $activityLog) {
                                $user = self::actorName($activityLog);
                                $ip = $activityLog->getIp();

                                return $ip ? "$user - $ip" : $user;
                            }),
                        DateTimePicker::make('timestamp')
                            ->label(trans('admin/activity.timestamp')),
                        KeyValue::make('properties')
                            ->label(trans('admin/activity.metadata')),
                    ]),
            ])
            ->filters([
                // Options come from the translated event names and the morph map rather
                // than SELECT DISTINCT, which scans the whole log on every page load.
                SelectFilter::make('event')
                    ->label(trans('admin/activity.event'))
                    ->options(fn () => collect(Arr::dot(trans('activity')))->keys()->map(fn (string $key) => Str::replaceFirst('.', ':', $key))->sort()->mapWithKeys(fn (string $event) => [$event => $event]))
                    ->searchable(),
                SelectFilter::make('actor_id')
                    ->label(trans('admin/activity.user'))
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => User::where('username', 'like', "%$search%")->orWhere('email', 'like', "%$search%")->limit(50)->pluck('username', 'id'))
                    ->getOptionLabelUsing(fn ($value) => User::find($value)?->username),
                SelectFilter::make('subject_type')
                    ->label(trans('admin/activity.subject'))
                    ->options(fn () => collect(Relation::morphMap())->mapWithKeys(fn (string $class, string $alias) => [$alias => class_basename($class)])->sort())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'], fn (Builder $query, $value) => $query->whereHas('subjects', fn (Builder $query) => $query->where('subject_type', $value)))),
                Filter::make('timestamp')
                    ->schema([
                        DateTimePicker::make('from')
                            ->label(trans('admin/activity.from')),
                        DateTimePicker::make('until')
                            ->label(trans('admin/activity.until')),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'], fn (Builder $query, $value) => $query->where('timestamp', '>=', $value))
                        ->when($data['until'], fn (Builder $query, $value) => $query->where('timestamp', '<=', $value))),
            ]);
    }

    /** @return Builder<ActivityLog> */
    public static function getEloquentQuery(): Builder
    {
        // Deliberately unscoped (and ignoring activity.hide_admin_activity):
        // this is the panel-wide audit view for admins holding "view activityLog".
        return ActivityLog::with(['actor' => fn (MorphTo $morphTo) => $morphTo->morphWith([User::class => ['roles']]), 'apiKey'])
            ->whereNotIn('event', ActivityLog::DISABLED_EVENTS);
    }

    public static function canViewAny(): bool
    {
        return user()?->can('view activityLog') ?? false;
    }

    public static function canAccess(): bool
    {
        return static::canViewAny();
    }

    /**
     * ActivityLogPolicy::view() checks the server-panel subuser permission,
     * which never applies here; the admin viewer is gated by "view activityLog".
     */
    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return static::canViewAny() ? Response::allow() : Response::deny();
    }

    /** @return array<string, PageRegistration> */
    public static function getDefaultPages(): array
    {
        return [
            'index' => ListActivities::route('/'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return trans('admin/activity.title');
    }

    public static function getNavigationGroup(): ?string
    {
        return trans('admin/dashboard.advanced');
    }

    private static function actorName(ActivityLog $activityLog): string
    {
        if (!$activityLog->actor instanceof User) {
            return $activityLog->actor_id === null ? trans('admin/activity.system') : trans('admin/activity.deleted_user');
        }

        return "{$activityLog->actor->username} ({$activityLog->actor->email})";
    }
}

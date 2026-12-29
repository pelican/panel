<?php

namespace App\Livewire;

use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Components\Tables\Columns\DateTimeColumn;
use App\Models\ActivityLog;
use App\Models\User;
use BackedEnum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Tables\TableComponent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

class UserActivityTable extends TableComponent
{
    #[Locked]
    public User $record;

    #[Locked]
    public bool $adminView = false;

    public function mount(): void
    {
        $this->ensureCanView();
    }

    /**
     * Runs on every request after the first, as access can be taken away while the page is open.
     */
    public function hydrate(): void
    {
        $this->ensureCanView();
    }

    private function ensureCanView(): void
    {
        abort_unless($this->adminView
            ? user()?->can('view', $this->record) || user()?->can('update', $this->record)
            : user()?->is($this->record), 403);
    }

    /** @return Builder<ActivityLog> */
    private function activityQuery(): Builder
    {
        return ActivityLog::query()
            ->whereIn('activity_logs.id', $this->record->activity()->select('activity_logs.id'))
            ->when(!$this->adminView, fn (Builder $builder) => $builder
                ->visibleEvents()
                ->when(config('activity.hide_admin_activity'), fn (Builder $builder) => $builder->hideAdminActivityOnServers()));
    }

    /**
     * The text of every event as it is displayed, which is the fallback language's for those not translated yet.
     *
     * @return array<string, string>
     */
    private function eventTexts(): array
    {
        return collect(Arr::dot(trans('activity', locale: config('app.fallback_locale'))))
            ->merge(Arr::dot(trans('activity')))
            ->filter(fn ($text): bool => is_string($text))
            ->mapWithKeys(fn (string $text, string $key): array => [Str::replaceFirst('.', ':', $key) => $text])
            ->all();
    }

    /**
     * The events whose displayed text contains the search, as only the event name is stored.
     *
     * @return string[]
     */
    private function eventsMatching(string $search): array
    {
        return collect($this->eventTexts())
            ->filter(fn (string $text) => Str::contains(preg_replace('/:[\w.-]+/', '', strip_tags($text)), $search, true))
            ->keys()
            ->all();
    }

    /**
     * Matches the values shown in an event's text. Only the properties its text uses are searched,
     * as the others (like a useragent) are not displayed and must not be found by searching for them.
     *
     * @param  Builder<ActivityLog>  $query
     */
    private function whereDisplayedValueMatches(Builder $query, string $search): void
    {
        $events = [];
        foreach ($this->eventTexts() as $event => $text) {
            preg_match_all('/:(\w+)/', strip_tags($text), $matches);
            foreach (array_diff(array_unique($matches[1]), ['count']) as $property) {
                $events[$property][] = $event;
            }
        }

        $matches = fn (Builder $query, string $column) => $query
            ->whereRaw('lower(' . $query->getQuery()->getGrammar()->wrap($column) . ') like lower(?)', ["%$search%"]);

        foreach ($events as $property => $names) {
            // A list only has its value shown when it holds a single one, otherwise the text shows the count.
            $query->orWhere(fn (Builder $query) => $query
                ->whereIn('event', $names)
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $query) => $matches($query, "properties->{$property}[0]")->whereNull("properties->{$property}[1]"))
                    ->orWhere(fn (Builder $query) => $matches($query, "properties->$property")->whereNull("properties->{$property}[0]"))));
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->activityQuery()
                ->with(['actor' => fn (MorphTo $morphTo) => $morphTo->morphWith([User::class => ['roles']]), 'apiKey']))
            ->queryStringIdentifier('activity')
            ->defaultSort('timestamp', 'desc')
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->paginationMode(PaginationMode::Simple)
            ->columns([
                TextColumn::make('event')
                    ->label(trans('server/activity.event'))
                    ->html()
                    ->wrap()
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->where(fn (Builder $query) => $query
                            ->where('event', 'like', "%$search%")
                            ->orWhereIn('event', $this->eventsMatching($search))
                            ->orWhere(fn (Builder $query) => $this->whereDisplayedValueMatches($query, $search))))
                    ->description(fn ($state) => $state)
                    ->icon(fn (ActivityLog $activityLog): BackedEnum => $activityLog->getIcon())
                    ->formatStateUsing(fn (ActivityLog $activityLog): string => $activityLog->getLabel()),
                TextColumn::make('user')
                    ->label(trans('server/activity.user'))
                    ->state(function (ActivityLog $activityLog) {
                        if (!$activityLog->actor instanceof User) {
                            return $activityLog->actor_id === null ? trans('server/activity.system') : trans('server/activity.deleted_user');
                        }

                        return $activityLog->actor->username;
                    })
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->whereHasMorph('actor', [User::class], fn (Builder $query) => $query->where('username', 'like', "%$search%")))
                    ->tooltip(fn (ActivityLog $activityLog): string => $activityLog->getIp() ?? '')
                    ->url(fn (ActivityLog $activityLog) => $activityLog->actor instanceof User && user()?->can('update', $activityLog->actor) ? EditUser::getUrl(['record' => $activityLog->actor], panel: 'admin') : '')
                    ->grow(false),
                DateTimeColumn::make('timestamp')
                    ->label(trans('server/activity.timestamp'))
                    ->since()
                    ->sortable()
                    ->grow(false),
            ])
            ->filters([
                SelectFilter::make('event')
                    ->label(trans('server/activity.event'))
                    ->multiple()
                    ->options(fn () => $this->activityQuery()->select('event')->distinct()->orderBy('event')->pluck('event', 'event')),
                SelectFilter::make('actor_id')
                    ->label(trans('server/activity.user'))
                    ->options(fn () => User::query()
                        ->whereIn('id', $this->activityQuery()->where('actor_type', (new User())->getMorphClass())->select('actor_id'))
                        ->pluck('username', 'id'))
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'], fn (Builder $query, $value) => $query
                        ->where('actor_type', (new User())->getMorphClass())
                        ->where('actor_id', $value)))
                    ->searchable(),
            ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
        {{-- Enter in the search field would submit the page's form, which this table is part of --}}
        <div x-on:keydown.enter="$event.target.matches('input') && $event.preventDefault()">
            {{ $this->table }}
        </div>
        BLADE;
    }
}

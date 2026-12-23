<?php

namespace App\Extensions\Features\Schemas;

use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Extensions\Features\FeatureSchemaInterface;
use App\Facades\Activity;
use App\Models\Server;
use App\Models\ServerVariable;
use App\Models\User;
use App\Repositories\Daemon\DaemonServerRepository;
use Closure;
use Exception;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;

class GSLTokenSchema implements FeatureSchemaInterface
{
    /** @return array<string> */
    public function getListeners(): array
    {
        return [
            '(gsl token expired)',
            '(account not found)',
        ];
    }

    public function getId(): string
    {
        return 'gsl_token';
    }

    public function authorize(User $user, Server $server): bool
    {
        if (!$user->can(SubuserPermission::StartupUpdate, $server) || !$user->can(SubuserPermission::ControlRestart, $server)) {
            return false;
        }

        $variable = $this->getServerVariable($server)?->variable;

        return $variable && $variable->user_viewable && $variable->user_editable;
    }

    private function getServerVariable(Server $server): ?ServerVariable
    {
        return ServerVariable::query()->where('server_id', $server->id)->whereHas('variable', function (Builder $query) {
            $query->where('env_variable', 'STEAM_ACC');
        })->first();
    }

    /**
     * @throws Exception
     */
    public function getAction(): Action
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        /** @var ServerVariable $serverVariable */
        $serverVariable = $this->getServerVariable($server);

        return Action::make($this->getId())
            ->requiresConfirmation()
            ->modalHeading(trans('server/feature.gsl_token.heading'))
            ->modalDescription(trans('server/feature.gsl_token.description'))
            ->modalSubmitActionLabel(trans('server/feature.gsl_token.submit'))
            ->schema([
                TextEntry::make('info')
                    ->label(new HtmlString(Blade::render(trans('server/feature.gsl_token.info')))),
                TextInput::make('gsltoken')
                    ->label('GSL Token')
                    // The value is stored as a string, so the egg's rules must not be checked against another type from the (client controlled) form state.
                    ->string()
                    ->rules([
                        fn (): Closure => function (string $attribute, $value, Closure $fail) use ($serverVariable) {
                            $validator = Validator::make(['validatorkey' => $value], [
                                'validatorkey' => $serverVariable->variable->rules,
                            ]);

                            if ($validator->fails()) {
                                $message = str($validator->errors()->first())->replace('validatorkey', $serverVariable->variable->name);

                                $fail($message);
                            }
                        },
                    ])
                    ->hintIcon(TablerIcon::Code, fn () => implode('|', $serverVariable->variable->rules))
                    ->label(fn () => $serverVariable->variable->name)
                    ->prefix(fn () => '{{' . $serverVariable->variable->env_variable . '}}')
                    ->helperText(fn () => empty($serverVariable->variable->description) ? '—' : $serverVariable->variable->description),
            ])
            ->action(function (Action $action, array $data, DaemonServerRepository $serverRepository) use ($serverVariable) {
                /** @var Server $server */
                $server = Filament::getTenant();

                // The field's rules are skipped for a blank value, so check it against the egg's rules here, as null like the client api does.
                $token = blank($data['gsltoken'] ?? null) ? null : $data['gsltoken'];
                $validator = Validator::make(['validatorkey' => $token], ['validatorkey' => $serverVariable->variable->rules]);

                if ($validator->fails()) {
                    Notification::make()
                        ->title(trans('server/feature.gsl_token.failed'))
                        ->body(str($validator->errors()->first())->replace('validatorkey', $serverVariable->variable->name))
                        ->danger()
                        ->send();

                    $action->halt();
                }

                try {
                    $new = $token ?? '';
                    $original = $serverVariable->variable_value;

                    $serverVariable->update([
                        'variable_value' => $new,
                    ]);

                    if ($original !== $new) {

                        Activity::event('server:startup.edit')
                            ->property([
                                'variable' => $serverVariable->variable->env_variable,
                                'old' => $original,
                                'new' => $new,
                            ])
                            ->log();
                    }

                    $serverRepository->setServer($server)->power('restart');

                    Notification::make()
                        ->title(trans('server/feature.gsl_token.updated'))
                        ->body(trans('server/feature.restart_now'))
                        ->success()
                        ->send();
                } catch (Exception $exception) {
                    Notification::make()
                        ->title(trans('server/feature.gsl_token.failed'))
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }
}

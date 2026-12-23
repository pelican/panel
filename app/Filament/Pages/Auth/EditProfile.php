<?php

namespace App\Filament\Pages\Auth;

use App\Enums\CustomizationKey;
use App\Enums\TablerIcon;
use App\Exceptions\DisplayException;
use App\Extensions\OAuth\OAuthService;
use App\Facades\Activity;
use App\Models\ActivityLog;
use App\Models\ApiKey;
use App\Models\User;
use App\Models\UserSession;
use App\Models\UserSSHKey;
use App\Rules\IpRange;
use App\Services\Helpers\LanguageService;
use App\Services\Helpers\ThemeService;
use App\Services\Ssh\KeyCreationService;
use App\Services\Users\UserSessionService;
use App\Services\Users\UserUpdateService;
use App\Traits\Filament\CanCustomizeHeaderActions;
use App\Traits\Filament\CanCustomizeHeaderWidgets;
use App\Traits\Filament\CanCustomizeTabs;
use DateTimeZone;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Socialite\Facades\Socialite;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use SocialiteProviders\Steam\Provider as SteamProvider;

/**
 * @method User getUser()
 */
class EditProfile extends BaseEditProfile
{
    use CanCustomizeHeaderActions;
    use CanCustomizeHeaderWidgets;
    use CanCustomizeTabs;

    protected OAuthService $oauthService;

    protected Request $request;

    protected ThemeService $themeService;

    protected bool $themeChanged = false;

    protected bool $passwordChanged = false;

    protected UserSessionService $sessionService;

    public function boot(OAuthService $oauthService, Request $request, ThemeService $themeService, UserSessionService $sessionService): void
    {
        $this->oauthService = $oauthService;
        $this->request = $request;
        $this->themeService = $themeService;
        $this->sessionService = $sessionService;
    }

    public function getMaxWidth(): Width|string
    {
        return config('panel.filament.display-width', 'screen-2xl');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getFormContentComponent(),
            ]);
    }

    /**
     * @throws Exception
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()
                    ->persistTabInQueryString()
                    ->tabs($this->getTabs()),
            ])
            ->operation('edit')
            ->model($this->getUser())
            ->statePath('data')
            ->inlineLabel(!static::isSimple())
            ->disabled(fn () => config('panel.demo'));
    }

    /** @return Tab[] */
    protected function getDefaultTabs(): array
    {
        $oauthSchemas = $this->oauthService->getEnabled();

        return [
            Tab::make('account')
                ->label(trans('profile.tabs.account'))
                ->icon(TablerIcon::UserCog)
                ->schema([
                    TextInput::make('username')
                        ->disabled(fn (User $user) => $user->is_managed_externally)
                        ->prefixIcon(TablerIcon::User)
                        ->label(trans('profile.username'))
                        ->required()
                        ->maxLength(255)
                        ->live(debounce: 500)
                        ->unique(),
                    TextInput::make('email')
                        ->disabled(fn (User $user) => $user->is_managed_externally)
                        ->prefixIcon(TablerIcon::Mail)
                        ->label(trans('profile.email'))
                        ->email()
                        ->required()
                        ->maxLength(255)
                        ->live(debounce: 500)
                        ->unique(),
                    TextInput::make('password')
                        ->hidden(fn (User $user) => $user->is_managed_externally)
                        ->label(trans('profile.password'))
                        ->password()
                        ->prefixIcon(TablerIcon::Password)
                        ->revealable(filament()->arePasswordsRevealable())
                        ->rule(Password::default())
                        ->autocomplete('new-password')
                        ->dehydrated(fn ($state) => filled($state))
                        ->dehydrateStateUsing(fn ($state) => Hash::make($state))
                        ->live(debounce: 500)
                        ->same('passwordConfirmation'),
                    TextInput::make('passwordConfirmation')
                        ->label(trans('profile.password_confirmation'))
                        ->validationAttribute(trans('profile.password_confirmation_attribute'))
                        ->password()
                        ->prefixIcon(TablerIcon::PasswordFingerprint)
                        ->revealable(filament()->arePasswordsRevealable())
                        ->required()
                        ->visible(fn (Get $get) => filled($get('password')))
                        ->dehydrated(false),
                    TextInput::make('currentPassword')
                        ->label(trans('profile.current_password'))
                        ->validationAttribute(trans('profile.current_password_attribute'))
                        // OAuth sign-ups get a random password they never saw, so point them to the reset flow.
                        ->helperText(fn (User $user) => filled($user->oauth) && !config('auth.disable_password_login', false) ? trans('profile.current_password_oauth_help') : null)
                        ->password()
                        ->prefixIcon(TablerIcon::Lock)
                        ->revealable(filament()->arePasswordsRevealable())
                        ->autocomplete('current-password')
                        ->currentPassword(guard: Filament::getAuthGuard())
                        ->required()
                        // Same as the client API: changing the username, email or password needs the current password.
                        ->visible(fn (Get $get, User $user) => !$user->is_managed_externally && (
                            filled($get('password'))
                            || $get('email') !== $user->email
                            || $get('username') !== $user->username
                        ))
                        ->dehydrated(false),
                    Select::make('timezone')
                        ->label(trans('profile.timezone'))
                        ->required()
                        ->prefixIcon(TablerIcon::ClockPin)
                        ->default(config('app.timezone', 'UTC'))
                        ->selectablePlaceholder(false)
                        ->options(fn () => collect(DateTimeZone::listIdentifiers())->mapWithKeys(fn ($tz) => [$tz => $tz]))
                        ->searchable(),
                    Select::make('language')
                        ->label(trans('profile.language'))
                        ->required()
                        ->prefixIcon(TablerIcon::Flag)
                        ->live()
                        ->default('en')
                        ->selectablePlaceholder(false)
                        ->helperText(fn ($state, LanguageService $languageService) => new HtmlString($languageService->isLanguageTranslated($state) ? ''
                            : trans('profile.language_help', ['state' => $state]) . ' <u><a href="https://crowdin.com/project/pelican-dev/">Update On Crowdin</a></u>'))
                        ->options(fn (LanguageService $languageService) => $languageService->getAvailableLanguages()),
                    FileUpload::make('avatar')
                        ->visible(fn () => config('panel.filament.uploadable-avatars'))
                        ->avatar()
                        ->imageEditor()
                        ->acceptedFileTypes(['image/png'])
                        ->directory('avatars')
                        ->disk('public')
                        ->getUploadedFileNameForStorageUsing(fn () => $this->getUser()->id . '.png')
                        ->preventFilePathTampering(allowFilePathUsing: fn (FileUpload $fileUpload, string $file) => $file === $fileUpload->getDirectory() . '/' . $this->getUser()->id . '.png')
                        ->formatStateUsing(function (FileUpload $fileUpload) {
                            $path = $fileUpload->getDirectory() . '/' . $this->getUser()->id . '.png';
                            if ($fileUpload->getDisk()->exists($path)) {
                                return $path;
                            }
                        })
                        ->deleteUploadedFileUsing(function (FileUpload $fileUpload, $file) {
                            if ($file instanceof TemporaryUploadedFile) {
                                return $file->delete();
                            }

                            $path = $fileUpload->getDirectory() . '/' . $this->getUser()->id . '.png';
                            if ($fileUpload->getDisk()->exists($path)) {
                                return $fileUpload->getDisk()->delete($path);
                            }
                        }),
                    $this->getSessionsSection(),
                ]),
            Tab::make('oauth')
                ->label(trans('profile.tabs.oauth'))
                ->icon(TablerIcon::BrandOauth)
                ->visible(count($oauthSchemas) > 0)
                ->schema(function () use ($oauthSchemas) {
                    $actions = [];

                    foreach ($oauthSchemas as $schema) {

                        $id = $schema->getId();
                        $name = $schema->getName();

                        $color = $schema->getHexColor();
                        $color = is_string($color) ? Color::hex($color) : null;

                        $unlink = array_key_exists($id, $this->getUser()->oauth ?? []);

                        $actions[] = Action::make("oauth_$id")
                            ->label(trans('profile.' . ($unlink ? 'unlink' : 'link'), ['name' => $name]))
                            ->icon($unlink ? TablerIcon::Unlink : TablerIcon::Link)
                            ->color($color)
                            ->action(function (UserUpdateService $updateService) use ($id, $name, $unlink) {
                                if ($unlink) {
                                    $oauth = user()?->oauth;
                                    unset($oauth[$id]);

                                    $updateService->handle(user(), ['oauth' => $oauth]);

                                    $this->fillForm();

                                    Notification::make()
                                        ->title(trans('profile.unlinked', ['name' => $name]))
                                        ->success()
                                        ->send();
                                } else {
                                    $nonce = Str::random(40);
                                    session()->put('oauth_link', ['id' => $id, 'at' => now()->timestamp, 'nonce' => $nonce]);

                                    $provider = Socialite::with($id);

                                    // Steam has no OAuth state, so carry a nonce through its return URL instead.
                                    if ($provider instanceof SteamProvider) {
                                        $provider->redirectUrl(url("/auth/oauth/callback/$id?link=$nonce"));
                                    }

                                    redirect($provider->redirect()->getTargetUrl());
                                }
                            });
                    }

                    return [Actions::make($actions)];
                }),
            Tab::make('2fa')
                ->label(trans('profile.tabs.2fa'))
                ->icon(TablerIcon::ShieldLock)
                ->visible(fn () => Filament::hasMultiFactorAuthentication() && !config('panel.demo'))
                ->schema(collect(Filament::getMultiFactorAuthenticationProviders())
                    ->sort(fn (MultiFactorAuthenticationProvider $multiFactorAuthenticationProvider) => $multiFactorAuthenticationProvider->isEnabled(Filament::auth()->user()) ? 0 : 1)
                    ->map(fn (MultiFactorAuthenticationProvider $multiFactorAuthenticationProvider) => Group::make($multiFactorAuthenticationProvider->getManagementSchemaComponents())
                        ->statePath($multiFactorAuthenticationProvider->getId()))
                    ->all()),
            Tab::make('passkeys')
                ->label(trans('profile.tabs.passkeys'))
                ->icon(TablerIcon::Fingerprint)
                ->hidden(fn () => !$this->request->isSecure() || config('panel.demo'))
                ->schema([
                    Section::make(trans('profile.tabs.passkeys'))
                        ->description(trans('passkeys.description'))
                        ->schema([
                            View::make('passkeys.livewire.passkeys-tab'),
                        ]),
                ]),
            Tab::make('api_keys')
                ->label(trans('profile.tabs.api_keys'))
                ->icon(TablerIcon::Key)
                ->hidden(fn () => config('panel.demo'))
                ->schema([
                    Grid::make(5)
                        ->schema([
                            Section::make(trans('profile.create_api_key'))->columnSpan(3)
                                ->schema([
                                    TextInput::make('description')
                                        ->label(trans('profile.description'))
                                        ->maxLength(500)
                                        ->live(),
                                    TagsInput::make('allowed_ips')
                                        ->label(trans('profile.allowed_ips'))
                                        ->live()
                                        ->splitKeys([',', ' ', 'Tab'])
                                        ->placeholder('127.0.0.1 or 192.168.1.1')
                                        ->helperText(trans('profile.allowed_ips_help'))
                                        ->rules(['max:50'])
                                        ->nestedRecursiveRules([new IpRange()])
                                        ->columnSpanFull(),
                                ])
                                ->headerActions([
                                    Action::make('exclude_create_api_key')
                                        ->label(trans('filament-actions::create.single.modal.actions.create.label'))
                                        ->disabled(fn (Get $get) => empty($get('description')))
                                        ->successRedirectUrl(self::getUrl(['tab' => 'api-keys::data::tab'], panel: 'app'))
                                        ->action(function (Get $get, Action $action, User $user, Section $component) {
                                            $component->getChildSchema()->validate();

                                            try {
                                                $token = $user->createToken(
                                                    $get('description'),
                                                    $get('allowed_ips'),
                                                );
                                            } catch (DisplayException $exception) {
                                                Notification::make()
                                                    ->title(trans('profile.could_not_create_api_key'))
                                                    ->body($exception->getMessage())
                                                    ->danger()
                                                    ->send();

                                                $action->failure();

                                                return;
                                            }

                                            Activity::event('user:api-key.create')
                                                ->actor($user)
                                                ->subject($user)
                                                ->subject($token->accessToken)
                                                ->property('identifier', $token->accessToken->identifier)
                                                ->log();

                                            Notification::make()
                                                ->title(trans('profile.api_key_created'))
                                                ->body($token->accessToken->identifier . $token->plainTextToken)
                                                ->persistent()
                                                ->success()
                                                ->send();

                                            $action->success();
                                        }),
                                ]),
                            Section::make(trans('profile.api_keys'))->columnSpan(2)
                                ->schema([
                                    Repeater::make('api_keys')
                                        ->hiddenLabel()
                                        ->inlineLabel(false)
                                        ->relationship('apiKeys')
                                        ->addable(false)
                                        ->itemLabel(fn ($state) => $state['identifier'])
                                        ->deleteAction(function (Action $action) {
                                            $action->requiresConfirmation()->action(function (array $arguments, Repeater $component, User $user) {
                                                $items = $component->getState();
                                                $key = $items[$arguments['item']];

                                                $apiKey = $user->apiKeys()->find($key['id'] ?? null);
                                                if ($apiKey) {
                                                    $apiKey->delete();

                                                    Activity::event('user:api-key.delete')
                                                        ->actor($user)
                                                        ->subject($user)
                                                        ->subject($apiKey)
                                                        ->property('identifier', $apiKey->identifier)
                                                        ->log();
                                                }

                                                unset($items[$arguments['item']]);

                                                $component->state($items);

                                                $component->callAfterStateUpdated();
                                            });
                                        })
                                        ->schema(fn () => [
                                            TextEntry::make('memo')
                                                ->hiddenLabel()
                                                ->state(fn (ApiKey $key) => $key->memo),
                                        ])
                                        ->visible(fn (User $user) => $user->apiKeys()->exists()),

                                    TextEntry::make('no_api_keys')
                                        ->state(trans('profile.no_api_keys'))
                                        ->hiddenLabel()
                                        ->visible(fn (User $user) => !$user->apiKeys()->exists()),
                                ]),
                        ]),
                ]),
            Tab::make('ssh_keys')
                ->label(trans('profile.tabs.ssh_keys'))
                ->icon(TablerIcon::LockCode)
                ->hidden(fn () => config('panel.demo'))
                ->schema([
                    Grid::make(5)->schema([
                        Section::make(trans('profile.create_ssh_key'))->columnSpan(3)
                            ->schema([
                                TextInput::make('name')
                                    ->label(trans('profile.name'))
                                    ->live(),
                                Textarea::make('public_key')
                                    ->label(trans('profile.public_key'))
                                    ->autosize()
                                    ->live(),
                            ])
                            ->headerActions([
                                Action::make('exclude_create_ssh_key')
                                    ->label(trans('filament-actions::create.single.modal.actions.create.label'))
                                    ->disabled(fn (Get $get) => empty($get('name')) || empty($get('public_key')))
                                    ->successRedirectUrl(self::getUrl(['tab' => 'ssh-keys::data::tab'], panel: 'app'))
                                    ->action(function (Get $get, Action $action, User $user, KeyCreationService $service) {
                                        try {
                                            $sshKey = $service->handle($user, $get('name'), $get('public_key'));

                                            Activity::event('user:ssh-key.create')
                                                ->actor($user)
                                                ->subject($user)
                                                ->subject($sshKey)
                                                ->property('fingerprint', $sshKey->fingerprint)
                                                ->log();

                                            Notification::make()
                                                ->title(trans('profile.ssh_key_created'))
                                                ->body("SHA256:{$sshKey->fingerprint}")
                                                ->success()
                                                ->send();

                                            $action->success();
                                        } catch (Exception $exception) {
                                            Notification::make()
                                                ->title(trans('profile.could_not_create_ssh_key'))
                                                ->body($exception->getMessage())
                                                ->danger()
                                                ->send();

                                            $action->failure();
                                        }
                                    }),
                            ]),
                        Section::make(trans('profile.ssh_keys'))->columnSpan(2)
                            ->schema([
                                Repeater::make('ssh_keys')
                                    ->hiddenLabel()
                                    ->inlineLabel(false)
                                    ->relationship('sshKeys')
                                    ->addable(false)
                                    ->itemLabel(fn ($state) => $state['name'])
                                    ->deleteAction(function (Action $action) {
                                        $action->requiresConfirmation()->action(function (array $arguments, Repeater $component, User $user) {
                                            $items = $component->getState();
                                            $key = $items[$arguments['item']];

                                            $sshKey = $user->sshKeys()->find($key['id'] ?? null);
                                            if ($sshKey) {
                                                $sshKey->delete();

                                                Activity::event('user:ssh-key.delete')
                                                    ->actor($user)
                                                    ->subject($user)
                                                    ->subject($sshKey)
                                                    ->property('fingerprint', $sshKey->fingerprint)
                                                    ->log();
                                            }

                                            unset($items[$arguments['item']]);

                                            $component->state($items);

                                            $component->callAfterStateUpdated();
                                        });
                                    })
                                    ->schema(fn () => [
                                        TextEntry::make('fingerprint')
                                            ->hiddenLabel()
                                            ->state(fn (UserSSHKey $key) => "SHA256:{$key->fingerprint}"),
                                    ])
                                    ->visible(fn (User $user) => $user->sshKeys()->exists()),

                                TextEntry::make('no_ssh_keys')
                                    ->state(trans('profile.no_ssh_keys'))
                                    ->hiddenLabel()
                                    ->visible(fn (User $user) => !$user->sshKeys()->exists()),
                            ]),
                    ]),
                ]),
            Tab::make('activity')
                ->label(trans('profile.tabs.activity'))
                ->icon(TablerIcon::History)
                ->schema([
                    Repeater::make('activity') // TODO: move to a table
                        ->label(trans('profile.activity_info'))
                        ->inlineLabel(false)
                        ->deletable(false)
                        ->addable(false)
                        ->relationship(null, function (Builder $query) {
                            /** @var Builder<ActivityLog> $query */
                            $query->with('actor')->visibleEvents()
                                ->when(config('activity.hide_admin_activity'), fn (Builder $builder) => $builder->hideAdminActivityOnServers())
                                ->orderByDesc('timestamp')->limit(50);

                        })
                        ->schema([
                            TextEntry::make('log')
                                ->hiddenLabel()
                                ->state(fn (ActivityLog $record) => new HtmlString($record->htmlable())),
                        ]),
                ]),
            Tab::make('customization')
                ->label(trans('profile.tabs.customization'))
                ->icon(TablerIcon::Adjustments)
                ->schema([
                    Section::make(trans('profile.dashboard'))
                        ->collapsible()
                        ->icon(TablerIcon::Dashboard)
                        ->schema([
                            ToggleButtons::make('dashboard_layout')
                                ->label(trans('profile.dashboard_layout'))
                                ->inline()
                                ->required()
                                ->options([
                                    'grid' => trans('profile.grid'),
                                    'table' => trans('profile.table'),
                                ]),
                            ToggleButtons::make('top_navigation')
                                ->label(trans('profile.navigation'))
                                ->inline()
                                ->required()
                                ->options([
                                    'sidebar' => trans('profile.sidebar'),
                                    'topbar' => trans('profile.topbar'),
                                    'mixed' => trans('profile.mixed'),
                                ]),
                            ToggleButtons::make('button_style')
                                ->label(trans('profile.button_style'))
                                ->inline()
                                ->required()
                                ->options([
                                    true => trans('profile.icon'),
                                    false => trans('profile.icon_button'),
                                ]),
                            Select::make('theme')
                                ->label(trans('profile.theme'))
                                ->options(fn (ThemeService $themeService) => $themeService->getUserThemeOptions())
                                ->selectablePlaceholder(false)
                                ->visible(fn (ThemeService $themeService) => $themeService->canChooseTheme()),
                        ]),
                    Section::make(trans('profile.admin'))
                        ->collapsible()
                        ->icon(TablerIcon::Shield)
                        ->visible(fn (User $user) => $user->isAdmin())
                        ->schema([
                            ToggleButtons::make('redirect_to_admin')
                                ->label(trans('profile.redirect_to_admin'))
                                ->helperText(trans('profile.redirect_to_admin_help'))
                                ->inline()
                                ->required()
                                ->boolean(),
                        ]),
                    Section::make(trans('profile.console'))
                        ->collapsible()
                        ->icon(TablerIcon::Terminal2)
                        ->columns(4)
                        ->schema([
                            TextInput::make('console_font_size')
                                ->label(trans('profile.font_size'))
                                ->columnSpan(1)
                                ->minValue(1)
                                ->numeric()
                                ->required()
                                ->live()
                                ->default(14),
                            Select::make('console_font')
                                ->label(trans('profile.font'))
                                ->required()
                                ->options(function () {
                                    $fonts = [
                                        'monospace' => 'monospace', //default
                                    ];

                                    if (!Storage::disk('public')->exists('fonts')) {
                                        Storage::disk('public')->makeDirectory('fonts');
                                        $this->fillForm();
                                    }

                                    foreach (Storage::disk('public')->allFiles('fonts') as $file) {
                                        $fileInfo = pathinfo($file);

                                        if ($fileInfo['extension'] === 'ttf') {
                                            $fonts[$fileInfo['filename']] = $fileInfo['filename'];
                                        }
                                    }

                                    return $fonts;
                                })
                                ->live()
                                ->default('monospace'),
                            TextEntry::make('font_preview')
                                ->label(trans('profile.font_preview'))
                                ->columnSpan(2)
                                ->state(function (Get $get) {
                                    $fontName = $get('console_font') ?? 'monospace';
                                    $fontSize = $get('console_font_size') . 'px';
                                    $style = <<<CSS
                                                            .preview-text {
                                                                font-family: $fontName;
                                                                font-size: $fontSize;
                                                                margin-top: 10px;
                                                                display: block;
                                                            }
                                                        CSS;
                                    if ($fontName !== 'monospace') {
                                        $fontUrl = asset("storage/fonts/$fontName.ttf");
                                        $style = <<<CSS
                                                                @font-face {
                                                                    font-family: $fontName;
                                                                    src: url("$fontUrl");
                                                                }
                                                                $style
                                                            CSS;
                                    }

                                    return new HtmlString(<<<HTML
                                                            <style>
                                                            {$style}
                                                            </style>
                                                            <span class="preview-text">The quick blue pelican jumps over the lazy pterodactyl. :)</span>
                                                        HTML);
                                }),
                            TextInput::make('console_graph_period')
                                ->label(trans('profile.graph_period'))
                                ->suffix(trans('profile.seconds'))
                                ->hintIcon(TablerIcon::QuestionMark, trans('profile.graph_period_helper'))
                                ->columnSpan(2)
                                ->numeric()
                                ->default(30)
                                ->minValue(10)
                                ->maxValue(120)
                                ->required(),
                            TextInput::make('console_rows')
                                ->label(trans('profile.rows'))
                                ->minValue(1)
                                ->numeric()
                                ->required()
                                ->columnSpan(2)
                                ->default(30),
                        ]),
                ]),
        ];
    }

    protected function getSessionsSection(): Section
    {
        $item = fn (array $arguments, Repeater $component): array => $component->getState()[$arguments['item']] ?? [];

        return Section::make(trans('profile.sessions.heading'))
            ->inlineLabel(false)
            ->collapsible()
            ->description(trans('profile.sessions.description'))
            ->icon(TablerIcon::DevicesPc)
            ->headerActions([
                Action::make('exclude_sign_out_other_sessions')
                    ->label(trans('profile.sessions.sign_out_others'))
                    ->icon(TablerIcon::Logout2)
                    ->color('danger')
                    ->visible(fn () => count($this->data['sessions'] ?? []) > 1)
                    ->requiresConfirmation()
                    ->modalHeading(trans('profile.sessions.sign_out_others'))
                    ->modalDescription(trans('profile.sessions.sign_out_others_description'))
                    ->modalSubmitActionLabel(trans('profile.sessions.sign_out'))
                    ->action(function (User $user, UserSessionService $service) {
                        $current = $service->current($this->request, $user);
                        // Without a known current device we'd sign this browser out as well.
                        $count = $current ? $service->revokeOthers($user, $current) : 0;

                        $this->data['sessions'] = $this->getSessionsState();

                        Notification::make()
                            ->title(trans_choice('profile.sessions.signed_out_others', $count, ['count' => $count]))
                            ->success()
                            ->send();
                    }),
            ])
            ->schema([
                Repeater::make('sessions')
                    ->hiddenLabel()
                    ->inlineLabel(false)
                    ->addable(false)
                    ->reorderable(false)
                    ->dehydrated(false)
                    ->grid(['default' => 1, 'md' => 2, '2xl' => 3])
                    ->itemLabel(fn (array $state) => $this->sessionItemLabel($state))
                    ->extraItemActions([
                        Action::make('rename')
                            ->iconButton()
                            ->icon(TablerIcon::Pencil)
                            ->color('gray')
                            ->tooltip(trans('profile.sessions.rename'))
                            ->modalHeading(trans('profile.sessions.rename_heading'))
                            ->modalIcon(TablerIcon::Pencil)
                            ->modalWidth(Width::Medium)
                            ->modalSubmitActionLabel(trans('profile.sessions.rename'))
                            ->fillForm(fn (array $arguments, Repeater $component) => ['name' => $item($arguments, $component)['name'] ?? null])
                            ->schema(fn (array $arguments, Repeater $component) => [
                                TextInput::make('name')
                                    ->label(trans('profile.sessions.name'))
                                    ->placeholder($item($arguments, $component)['detected'] ?? null)
                                    ->helperText(trans('profile.sessions.name_help', ['detected' => $item($arguments, $component)['detected'] ?? '']))
                                    ->maxLength(64)
                                    ->autofocus(),
                            ])
                            ->action(function (array $data, array $arguments, Repeater $component, User $user, UserSessionService $service) {
                                $items = $component->getState();
                                $session = $user->sessions()->find($items[$arguments['item']]['id'] ?? null);
                                if (!$session) {
                                    return;
                                }

                                $service->rename($user, $session, $data['name'] ?? null);

                                $items[$arguments['item']] = $this->sessionState($session, (bool) ($items[$arguments['item']]['is_current'] ?? false));
                                $component->state($items);

                                Notification::make()->title(trans('profile.sessions.renamed'))->success()->send();
                            }),
                    ])
                    ->deleteAction(fn (Action $action) => $action
                        ->icon(TablerIcon::Logout)
                        ->tooltip(trans('profile.sessions.sign_out'))
                        ->hidden(fn (array $arguments, Repeater $component) => (bool) ($item($arguments, $component)['is_current'] ?? false))
                        ->requiresConfirmation()
                        ->modalIcon(TablerIcon::Logout)
                        ->modalHeading(fn (array $arguments, Repeater $component) => trans('profile.sessions.sign_out_heading', ['device' => $item($arguments, $component)['display'] ?? '']))
                        ->modalDescription(trans('profile.sessions.sign_out_description'))
                        ->modalSubmitActionLabel(trans('profile.sessions.sign_out'))
                        ->action(function (array $arguments, Repeater $component, User $user, UserSessionService $service) {
                            $items = $component->getState();
                            $session = $user->sessions()->find($items[$arguments['item']]['id'] ?? null);

                            if ($session && !$service->revoke($user, $session, $service->current($this->request, $user))) {
                                Notification::make()->title(trans('profile.sessions.sign_out_failed'))->danger()->send();

                                return;
                            }

                            unset($items[$arguments['item']]);
                            $component->state($items);
                            $component->callAfterStateUpdated();

                            Notification::make()->title(trans('profile.sessions.signed_out'))->success()->send();
                        }))
                    ->schema([
                        TextEntry::make('meta')
                            ->hiddenLabel()
                            ->inlineLabel(false)
                            ->state(fn (Get $get) => $this->sessionMeta($get)),
                    ]),
                TextEntry::make('inactivity_notice')
                    ->hiddenLabel()
                    ->inlineLabel(false)
                    ->color('gray')
                    ->icon(TablerIcon::InfoCircle)
                    ->state(fn () => trans('profile.sessions.inactivity_notice', ['days' => UserSession::inactivityDays()]))
                    ->visible(fn () => UserSession::inactivityDays() !== null),
            ]);
    }

    /**
     * Repeater state for the signed-in devices, the current device first.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function getSessionsState(): array
    {
        $user = $this->getUser();
        $current = $this->sessionService->current($this->request, $user);

        return $user->sessions()
            ->active()
            ->orderByDesc('last_active_at')
            ->get()
            ->sortByDesc(fn (UserSession $session) => $current && $session->is($current))
            ->mapWithKeys(fn (UserSession $session) => [
                "session-$session->id" => $this->sessionState($session, $current && $session->is($current)),
            ])
            ->all();
    }

    /**
     * Card header: device icon, name and a "This device" badge.
     *
     * @param  array<string, mixed>  $state
     */
    protected function sessionItemLabel(array $state): HtmlString
    {
        $badge = ($state['is_current'] ?? false)
            ? Blade::render('<x-filament::badge color="success" size="sm" :icon="$icon">{{ $label }}</x-filament::badge>', [
                'icon' => TablerIcon::CircleCheck,
                'label' => trans('profile.sessions.this_device'),
            ])
            : '';

        return new HtmlString(
            '<span class="flex items-center gap-2 min-w-0">'
            . svg($state['icon'] ?? TablerIcon::QuestionMark->value, 'h-5 w-5 shrink-0 text-gray-500 dark:text-gray-400')->toHtml()
            . '<span class="truncate">' . e($state['display'] ?? '') . '</span>'
            . $badge
            . '</span>'
        );
    }

    /**
     * One compact, wrapping line of details: detected device (when renamed), last active, IP,
     * signed in, remembered.
     */
    protected function sessionMeta(Get $get): HtmlString
    {
        $parts = [
            filled($get('name')) ? [TablerIcon::DeviceDesktopAnalytics, $get('detected'), $get('user_agent')] : null,
            [TablerIcon::Clock, $get('last_active'), $get('last_active_at_full')],
            [TablerIcon::World, $get('ip_address') ?? '—', null],
            [TablerIcon::Login, $get('signed_in'), $get('created_at_full')],
            $get('remember') ? [TablerIcon::Lock, trans('profile.sessions.remembered'), null] : null,
        ];

        $html = collect($parts)->filter()->map(fn (array $part) => sprintf(
            '<span class="inline-flex items-center gap-1 min-w-0 break-all"%s>%s<span>%s</span></span>',
            $part[2] ? ' title="' . e($part[2]) . '"' : '',
            svg($part[0]->value, 'h-4 w-4 shrink-0')->toHtml(),
            e($part[1]),
        ))->implode('');

        return new HtmlString('<span class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-gray-500 dark:text-gray-400">' . $html . '</span>');
    }

    /** @return array<string, mixed> */
    protected function sessionState(UserSession $session, bool $isCurrent): array
    {
        $timezone = $this->getUser()->timezone ?? config('app.timezone');
        $lastActive = $session->last_active_at;
        $activeNow = $isCurrent || ($lastActive && $lastActive->gt(now()->subMinutes(5)));

        return [
            'id' => $session->id,
            'name' => $session->name,
            'detected' => $session->detectedLabel(),
            'display' => $session->displayName(),
            'icon' => $session->icon()->value,
            'user_agent' => $session->user_agent,
            'ip_address' => $session->ip_address,
            'remember' => $session->remember,
            'is_current' => $isCurrent,
            'last_active' => $activeNow
                ? trans('profile.sessions.active_now')
                : trans('profile.sessions.last_active', ['time' => $lastActive?->diffForHumans() ?? '—']),
            'last_active_at_full' => $lastActive?->timezone($timezone)->format('M j, Y g:ia'),
            'signed_in' => trans('profile.sessions.signed_in', ['time' => $session->created_at?->diffForHumans() ?? '—']),
            'created_at_full' => $session->created_at?->timezone($timezone)->format('M j, Y g:ia'),
        ];
    }

    protected function getFormActions(): array
    {
        return [];
    }

    /** @return array<Action|ActionGroup> */
    protected function getDefaultHeaderActions(): array
    {
        return [
            $this->getCancelFormAction()->formId('form')
                ->tooltip(trans('filament-panels::auth/pages/edit-profile.actions.cancel.label'))
                ->hiddenLabel()
                ->icon(TablerIcon::ArrowLeft),
            Action::make('delete_account')
                ->hiddenLabel()
                ->icon(TablerIcon::Trash)
                ->color('danger')
                ->hidden(fn () => $this->getUser()->is_managed_externally || config('panel.demo'))
                ->disabled(fn () => $this->accountDeletionBlockedReason() !== null)
                ->tooltip(fn () => $this->accountDeletionBlockedReason() ?? trans('profile.delete_account'))
                ->requiresConfirmation()
                ->modalHeading(trans('profile.delete_account'))
                ->modalDescription(trans('profile.delete_account_help'))
                ->schema(fn () => [
                    $this->getUser()->password === null
                        ? TextInput::make('username')
                            ->label(trans('profile.delete_account_username'))
                            ->required()
                            ->in([$this->getUser()->username])
                        : TextInput::make('current_password')
                            ->label(trans('profile.current_password'))
                            ->password()
                            ->required()
                            ->currentPassword(),
                ])
                ->action(function () {
                    $user = $this->getUser();

                    if ($reason = $this->accountDeletionBlockedReason()) {
                        Notification::make()->title($reason)->danger()->send();

                        return;
                    }

                    // Log out first so User::deleting doesn't treat this as an admin deleting themselves.
                    Filament::auth()->logout();
                    $user->delete();

                    session()->invalidate();
                    session()->regenerateToken();

                    $this->redirect(Filament::getLoginUrl());
                }),
            Action::make('save')
                ->hiddenLabel()
                ->action('save')
                ->keyBindings(['mod+s'])
                ->tooltip(trans('filament-panels::resources/pages/edit-record.form.actions.save.label'))
                ->icon(TablerIcon::DeviceFloppy),
        ];

    }

    private function accountDeletionBlockedReason(): ?string
    {
        $user = $this->getUser();

        return match (true) {
            $user->servers()->exists() => trans('exceptions.users.has_servers'),
            $user->isLastRootAdmin() => trans('profile.delete_account_last_admin'),
            default => null,
        };
    }

    protected function beforeSave(): void
    {
        throw_if(config('panel.demo'), new Halt('Disabled on demo'));
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $customization = [
            'console_font' => $data['console_font'],
            'console_font_size' => $data['console_font_size'],
            'console_rows' => $data['console_rows'],
            'console_graph_period' => $data['console_graph_period'],
            'dashboard_layout' => $data['dashboard_layout'],
            'theme' => $theme = $data['theme'] ?? $this->getUser()->getCustomization(CustomizationKey::Theme),
            'top_navigation' => $data['top_navigation'],
            'button_style' => $data['button_style'],
            'redirect_to_admin' => $data['redirect_to_admin'] ?? $this->getUser()->getCustomization(CustomizationKey::RedirectToAdmin),
        ];

        unset(
            $data['console_font'],
            $data['console_font_size'],
            $data['console_rows'],
            $data['dashboard_layout'],
            $data['theme'],
            $data['top_navigation'],
            $data['button_style'],
            $data['redirect_to_admin'],
        );

        $data['customization'] = json_encode($customization);

        $this->themeChanged = $theme !== $this->getUser()->getCustomization(CustomizationKey::Theme);
        $this->passwordChanged = filled($data['password'] ?? null);

        return $data;
    }

    protected function afterSave(): void
    {
        $this->data['currentPassword'] = null;

        $user = $this->getUser();

        // Log the same events as the client API account endpoints.
        foreach (['username', 'email'] as $field) {
            if ($user->wasChanged($field)) {
                Activity::event("user:account.$field-changed")
                    ->actor($user)
                    ->subject($user)
                    ->property(['old' => $user->getPrevious()[$field], 'new' => $user->{$field}])
                    ->log();
            }
        }

        if ($this->passwordChanged) {
            Activity::event('user:account.password-changed')->actor($user)->subject($user)->log();

            // Sign out every other device; they need the new password to get back in.

            if ($current = $this->sessionService->current($this->request, $user)) {
                $this->sessionService->revokeOthers($user, $current);
            }

            $this->data['sessions'] = $this->getSessionsState();
        }

        if ($this->themeChanged) {
            $this->js('window.location.reload()');
        }
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['console_font'] = $this->getUser()->getCustomization(CustomizationKey::ConsoleFont);
        $data['console_font_size'] = (int) $this->getUser()->getCustomization(CustomizationKey::ConsoleFontSize);
        $data['console_rows'] = (int) $this->getUser()->getCustomization(CustomizationKey::ConsoleRows);
        $data['console_graph_period'] = (int) $this->getUser()->getCustomization(CustomizationKey::ConsoleGraphPeriod);
        $data['dashboard_layout'] = $this->getUser()->getCustomization(CustomizationKey::DashboardLayout);
        $data['theme'] = $this->themeService->getSelectedOption();
        $data['button_style'] = $this->getUser()->getCustomization(CustomizationKey::ButtonStyle);
        $data['redirect_to_admin'] = $this->getUser()->getCustomization(CustomizationKey::RedirectToAdmin);
        $data['sessions'] = $this->getSessionsState();

        // Handle migration from boolean to string navigation types
        $topNavigation = $this->getUser()->getCustomization(CustomizationKey::TopNavigation);
        if (is_bool($topNavigation)) {
            $data['top_navigation'] = $topNavigation ? 'topbar' : 'sidebar';
        } else {
            $data['top_navigation'] = $topNavigation;
        }

        return $data;
    }
}

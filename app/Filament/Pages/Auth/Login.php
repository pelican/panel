<?php

namespace App\Filament\Pages\Auth;

use App\Enums\TablerIcon;
use App\Extensions\Captcha\CaptchaService;
use App\Extensions\OAuth\OAuthLoginService;
use App\Extensions\OAuth\OAuthService;
use BladeUI\Icons\Exceptions\SvgNotFound;
use BladeUI\Icons\Factory as IconFactory;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Alignment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class Login extends BaseLogin
{
    /** Whether the 2FA challenge finishes an OAuth login instead of a password login. */
    #[Locked]
    public bool $isOAuthChallenge = false;

    protected OAuthService $oauthService;

    protected OAuthLoginService $oauthLogin;

    protected CaptchaService $captchaService;

    protected IconFactory $iconFactory;

    protected Request $request;

    public function boot(OAuthService $oauthService, OAuthLoginService $oauthLogin, CaptchaService $captchaService, IconFactory $iconFactory, Request $request): void
    {
        $this->oauthService = $oauthService;
        $this->oauthLogin = $oauthLogin;
        $this->captchaService = $captchaService;
        $this->iconFactory = $iconFactory;
        $this->request = $request;
    }

    public function mount(): void
    {
        parent::mount();

        if ($message = session()->pull('authenticatePasskey::message')) {
            Notification::make()->title($message)->danger()->send();
        }

        if (config('panel.demo')) {
            $this->form->fill([
                'login' => 'admin',
                'password' => 'admin',
                'remember' => true,
            ]);
        }

        // Only when sent here by the OAuth callback, so the normal form stays reachable
        if ($this->request->boolean('oauth') && !Filament::auth()->check()) {
            $this->startOAuthChallenge();
        }
    }

    private function startOAuthChallenge(): void
    {
        $user = $this->oauthLogin->getHeld()['user'] ?? null;
        if (!$user) {
            return;
        }

        $this->isOAuthChallenge = true;
        $this->userUndertakingMultiFactorAuthentication = encrypt([
            'identifier' => $user->getAuthIdentifier(),
            'userKey' => Filament::getUserScopedAuthIdentifier($user),
            'passwordKey' => $this->getUserUndertakingMultiFactorAuthenticationPasswordKey($user),
        ]);

        $this->getMultiFactorChallenge()->beforeChallenge($user);

        $this->cacheSchema('multiFactorChallengeForm', null);
        $this->multiFactorChallengeForm->fill();
    }

    public function authenticate(): ?LoginResponse
    {
        return $this->isOAuthChallenge ? $this->completeOAuthChallenge() : parent::authenticate();
    }

    private function completeOAuthChallenge(): ?LoginResponse
    {
        $held = $this->oauthLogin->getHeld();
        $user = $this->getUserUndertakingMultiFactorAuthentication();

        // Another tab can have started an OAuth login for a different user
        if (!$held || !$user || $held['user']->getAuthIdentifier() !== $user->getAuthIdentifier()) {
            $this->isOAuthChallenge = false;
            $this->userUndertakingMultiFactorAuthentication = null;

            Notification::make()->title(trans('auth.oauth_challenge_expired'))->danger()->send();

            return null;
        }

        if ($this->isMultiFactorChallengeSubmissionRateLimited() || $this->isMultiFactorChallengeRateLimited($user)) {
            return null;
        }

        $this->cacheSchema('multiFactorChallengeForm', null);
        $this->multiFactorChallengeForm->validate();

        $this->oauthLogin->login(...$held);

        return App::make(LoginResponse::class);
    }

    public function form(Schema $schema): Schema
    {
        if (config('auth.disable_password_login', false)) {
            return $schema->components([
                $this->getOAuthFormComponent(),
                $this->getPasskeyFormComponent(),
            ]);
        }

        $components = [
            $this->getLoginFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getRememberFormComponent(),
            $this->getOAuthFormComponent(),
            $this->getPasskeyFormComponent(),
        ];

        if ($captchaComponent = $this->getCaptchaComponent()) {
            $components[] = $captchaComponent
                ->hidden(fn () => filled($this->userUndertakingMultiFactorAuthentication));
        }

        return $schema->components($components);
    }

    private function getCaptchaComponent(): ?Component
    {
        return $this->captchaService->getActiveSchema()?->getFormComponent();
    }

    protected function getPasskeyFormComponent(): Component
    {
        return Actions::make([
            Action::make('passkey')
                ->label(trans('passkeys.authenticate_using_passkey'))
                ->icon(TablerIcon::Key->value)
                ->color('gray')
                ->alpineClickHandler('window.authenticateWithPasskey()')
                ->extraAttributes(['type' => 'button']),
        ])->fullWidth()->hidden(fn (): bool => !$this->request->isSecure());
    }

    protected function throwFailureValidationException(): never
    {
        $this->dispatch('reset-captcha');

        throw ValidationException::withMessages([
            'data.login' => trans('filament-panels::auth/pages/login.messages.failed')]);
    }

    protected function getLoginFormComponent(): Component
    {
        return TextInput::make('login')
            ->label(trans('filament-panels::auth/pages/login.title'))
            ->required()
            ->autocomplete()
            ->autofocus()
            ->extraInputAttributes(['tabindex' => 1]);
    }

    protected function getPasswordFormComponent(): Component
    {
        /** @var TextInput $component */
        $component = parent::getPasswordFormComponent();

        return $component->extraInputAttributes(['tabindex' => 2]);
    }

    protected function getOAuthFormComponent(): Component
    {
        $actions = [];

        $oauthSchemas = $this->oauthService->getEnabled();

        foreach ($oauthSchemas as $schema) {

            $id = $schema->getId();

            $color = $schema->getHexColor();
            $color = is_string($color) ? Color::hex($color) : null;

            $icon = $schema->getIcon();
            if (is_string($icon)) {
                try {
                    $this->iconFactory->svg($icon);
                } catch (SvgNotFound) {
                    $icon = null;
                }
            }

            $actions[] = Action::make("oauth_$id")
                ->label($schema->getName())
                ->icon($icon)
                ->color($color)
                ->url(route('auth.oauth.redirect', ['driver' => $id], false));
        }

        return Actions::make($actions)->alignment(fn () => config('auth.disable_password_login', false) ? Alignment::Center : null);
    }

    protected function getFormActions(): array
    {
        return config('auth.disable_password_login', false) ? [] : parent::getFormActions();
    }

    protected function getCredentialsFromFormData(array $data): array
    {
        if (config('auth.disable_password_login', false)) {
            throw ValidationException::withMessages([
                'data.login' => trans('auth.password_login_disabled'),
            ]);
        }

        $loginType = filter_var($data['login'], FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

        return [
            $loginType => mb_strtolower($data['login']),
            'password' => $data['password'],
        ];
    }
}

<?php

namespace App\Http\Controllers\Auth;

use App\Extensions\OAuth\OAuthLoginService;
use App\Extensions\OAuth\OAuthSchemaInterface;
use App\Extensions\OAuth\OAuthService;
use App\Filament\Pages\Auth\EditProfile;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Users\UserCreationService;
use Exception;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Contracts\User as OAuthUser;
use Laravel\Socialite\Facades\Socialite;
use SocialiteProviders\Steam\Provider as SteamProvider;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Symfony\Component\HttpFoundation\Response;

class OAuthController extends Controller
{
    public function __construct(
        private readonly UserCreationService $userCreation,
        private readonly OAuthService $oauthService,
        private readonly OAuthLoginService $oauthLogin,
        private readonly LoginResponse $loginResponse,
    ) {}

    /**
     * Redirect user to the OAuth provider
     */
    public function redirect(string $driver): SymfonyRedirectResponse|RedirectResponse
    {
        if (!$this->oauthService->get($driver)?->isEnabled()) {
            return redirect()->route('auth.login');
        }

        return Socialite::driver($driver)->redirect();
    }

    /**
     * Callback from OAuth provider.
     */
    public function callback(Request $request, string $driver): Response
    {
        $driver = $this->oauthService->get($driver);

        if (!$driver || !$driver->isEnabled()) {
            return redirect()->route('auth.login');
        }

        // Check for errors (https://www.oauth.com/oauth2-servers/server-side-apps/possible-errors/)
        if ($request->input('error')) {
            report($request->input('error_description') ?? $request->input('error'));

            return $this->errorRedirect($request->input('error'));
        }

        $oauthUser = Socialite::driver($driver->getId())->user();

        if ($request->user()) {
            // The callback is a plain GET request and stateless providers (like Steam) have no state
            // check, so only link accounts when this session started linking the provider from the profile
            // in the last few minutes.
            $link = $request->session()->pull('oauth_link');
            $nonceMismatch = Socialite::driver($driver->getId()) instanceof SteamProvider
                && !hash_equals($link['nonce'] ?? '', (string) $request->query('link'));
            if (($link['id'] ?? null) !== $driver->getId() || now()->timestamp - ($link['at'] ?? 0) > 300 || $nonceMismatch) {
                Notification::make()
                    ->title(trans('profile.link_failed', ['name' => $driver->getName()]))
                    ->danger()
                    ->send();

                return redirect(EditProfile::getUrl(['tab' => 'oauth::data::tab'], panel: 'app'));
            }

            $this->oauthService->linkUser($request->user(), $driver, $oauthUser);

            return redirect(EditProfile::getUrl(['tab' => 'oauth::data::tab'], panel: 'app'));
        }

        $user = User::whereJsonContains('oauth->'. $driver->getId(), $oauthUser->getId())->first();
        if ($user) {
            return $this->loginUser($request, $user, $driver, $oauthUser);
        }

        return $this->handleMissingUser($request, $driver, $oauthUser);
    }

    private function handleMissingUser(Request $request, OAuthSchemaInterface $driver, OAuthUser $oauthUser): Response
    {
        $link = false;
        $email = $oauthUser->getEmail();

        if (!$email) {
            return $this->errorRedirect('No email was linked to your account on the OAuth provider.');
        }

        if (!$driver->isEmailVerified($oauthUser)) {
            return $this->errorRedirect('Email not verified on OAuth provider.');
        }

        $user = User::whereEmail($email)->first();
        if ($user) {
            if (!$driver->shouldLinkMissingUser($user, $oauthUser)) {
                return $this->errorRedirect();
            }

            $link = true;
        } else {
            if (!$driver->shouldCreateMissingUser($oauthUser)) {
                return $this->errorRedirect();
            }

            try {
                $user = $this->userCreation->handle([
                    'username' => $oauthUser->getNickname(),
                    'email' => $email,
                    'oauth' => [
                        $driver->getId() => $oauthUser->getId(),
                    ],
                ]);
            } catch (Exception $exception) {
                report($exception);

                return $this->errorRedirect();
            }
        }

        return $this->loginUser($request, $user, $driver, $oauthUser, $link);
    }

    /**
     * Users with 2FA have to complete the challenge on the login page first.
     *
     * Uses the same login response as the login page, so the intended URL and the
     * "redirect to admin" preference apply, and a custom binding changes both.
     */
    private function loginUser(Request $request, User $user, OAuthSchemaInterface $driver, OAuthUser $oauthUser, bool $link = false): Response
    {
        if ($this->oauthLogin->needsChallenge($user)) {
            $this->oauthLogin->hold($user, $driver, $oauthUser, $link);

            return redirect()->route('filament.app.auth.login', ['oauth' => 1]);
        }

        $this->oauthLogin->login($user, $driver, $oauthUser, $link);

        return $this->loginResponse->toResponse($request);
    }

    private function errorRedirect(?string $error = null): RedirectResponse
    {
        Notification::make()
            ->title($error ? 'Something went wrong' : 'No linked User found')
            ->body($error)
            ->danger()
            ->persistent()
            ->send();

        return redirect()->route('auth.login');
    }
}

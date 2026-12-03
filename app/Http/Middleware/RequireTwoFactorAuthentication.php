<?php

namespace App\Http\Middleware;

use App\Exceptions\Http\TwoFactorAuthRequiredException;
use App\Filament\Pages\Auth\EditProfile;
use App\Livewire\AlertBanner;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RequireTwoFactorAuthentication
{
    public const LEVEL_NONE = 0;

    public const LEVEL_ADMIN = 1;

    public const LEVEL_ALL = 2;

    /**
     * Check the user state on the incoming request to determine if they should be allowed to
     * proceed or not. This checks if the Panel is configured to require 2FA on an account in
     * order to perform actions. If so, we check the level at which it is required (all users
     * or just admins) and then check if the user has enabled it for their account.
     *
     * @throws TwoFactorAuthRequiredException
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        /** @var ?User $user */
        $user = $request->user();

        // Logging out and the app panel profile (where 2FA is set up) should always be available.
        // The profile pages of the other panels render their full layout (navigation, global search) and are not exempt.
        if (!$user || $request->routeIs('filament.app.auth.profile', 'filament.*.auth.logout')) {
            return $next($request);
        }

        $level = (int) config('panel.auth.2fa_required');

        $has2fa = $user->hasEmailAuthentication() || filled($user->getAppAuthenticationSecret());
        if ($level === self::LEVEL_NONE || $has2fa) {
            // If this setting is not configured, or the user is already using 2FA then we can just send them right through, nothing else needs to be checked.
            return $next($request);
        }

        if ($level === self::LEVEL_ADMIN && !$user->isAdmin()) {
            // If the level is set as admin and the user is not an admin, pass them through as well.
            return $next($request);
        }

        // For API calls return an exception which gets rendered nicely in the API response...
        throw_if($request->isJson() || Str::startsWith($request->path(), '/api'), new TwoFactorAuthRequiredException());

        // ... otherwise display banner and redirect to profile
        AlertBanner::make('2fa_must_be_enabled')
            ->body(trans('auth.2fa_must_be_enabled'))
            ->warning()
            ->send();

        return redirect(EditProfile::getUrl(['tab' => '2fa::data::tab'], panel: 'app'));
    }
}

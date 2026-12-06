<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

class RequireTwoFactorAuthentication
{
    public const LEVEL_NONE = 0;

    public const LEVEL_ADMIN = 1;

    /**
     * Determine whether the configured level requires this user to use 2FA.
     * Unknown values are treated like "everyone", so a typo never disables enforcement.
     */
    public static function isRequiredFor(User $user): bool
    {
        return match ((int) config('panel.auth.2fa_required')) {
            self::LEVEL_NONE => false,
            self::LEVEL_ADMIN => $user->isAdmin(),
            default => true,
        };
    }

    /**
     * Redirect users who are required to use 2FA, but have not set it up yet.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        /** @var User $user */
        $user = $request->user();

        if (!self::isRequiredFor($user) || MultiFactorChallenge::make()->hasEnabledProviders($user)) {
            return $next($request);
        }

        return redirect()->guest(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
    }
}

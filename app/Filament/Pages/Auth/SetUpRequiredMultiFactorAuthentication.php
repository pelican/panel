<?php

namespace App\Filament\Pages\Auth;

use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\User;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication as BaseSetUpRequiredMultiFactorAuthentication;
use Filament\Facades\Filament;

class SetUpRequiredMultiFactorAuthentication extends BaseSetUpRequiredMultiFactorAuthentication
{
    public function mount(): void
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        if (!Filament::hasMultiFactorAuthentication() || !RequireTwoFactorAuthentication::isRequiredFor($user) || $this->isEnabled()) {
            redirect()->intended(Filament::getUrl());
        }
    }

    public function getSubheading(): string
    {
        return trans('auth.2fa_must_be_enabled');
    }
}

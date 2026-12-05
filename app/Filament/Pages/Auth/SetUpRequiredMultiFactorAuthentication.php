<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication as BaseSetUpRequiredMultiFactorAuthentication;

class SetUpRequiredMultiFactorAuthentication extends BaseSetUpRequiredMultiFactorAuthentication
{
    public function getSubheading(): string
    {
        return trans('auth.2fa_must_be_enabled');
    }
}

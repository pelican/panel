<?php

namespace App\Listeners\Auth;

use App\Models\User;
use App\Services\Users\UserSessionService;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

class UserSessionListener
{
    public function __construct(
        private readonly UserSessionService $service,
        private readonly Request $request,
    ) {}

    public function handle(Login|Logout $event): void
    {
        if (!$event->user instanceof User || !$this->request->hasSession()) {
            return;
        }

        $guard = Auth::guard($event->guard);
        if (!$guard instanceof SessionGuard) {
            return;
        }

        if ($event instanceof Logout) {
            $this->service->forgetCurrent($this->request, $event->user);

            return;
        }

        // Remember-me logins happen on whichever route the browser hits first, also ones without
        // the TrackUserSession middleware, so a revoked device is turned away here. Otherwise its
        // next request would find a signed-in session and register the device again.
        if ($guard->viaRemember()) {
            if ($this->service->current($this->request, $event->user) !== null) {
                return;
            }

            // A browser remembered before device tracking has no device yet: add one.
            if ($this->service->isLegacyRememberLogin($this->request, $event->user)) {
                $this->service->register($this->request, $event->user, true);

                return;
            }

            $guard->logoutCurrentDevice();

            Cookie::queue(Cookie::forget(UserSessionService::cookieName()));

            $this->request->session()->invalidate();

            return;
        }

        // A password login: reuse this browser's device row if it has one, otherwise add one.
        $this->request->session()->forget(UserSessionService::SESSION_KEY);

        $session = $this->service->current($this->request, $event->user);
        if ($session && !$session->isInactive()) {
            $this->service->touch($this->request, $session, $event->remember);
            $session->forceFill(['remember' => $event->remember])->save();

            return;
        }

        $session?->delete();

        $this->service->register($this->request, $event->user, $event->remember);
    }
}

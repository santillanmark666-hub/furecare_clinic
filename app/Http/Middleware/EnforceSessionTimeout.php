<?php

namespace App\Http\Middleware;

use App\Support\CurrentClinic;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs staff out after the clinic's inactivity timeout (default 24 hours, set from the clinic owner's feedback; SPEC 6.8 suggested 15 minutes).
 */
class EnforceSessionTimeout
{
    public function __construct(private readonly CurrentClinic $clinic) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return $next($request);
        }

        $minutes = (int) ($this->clinic->settingsOrNull()->session_timeout_minutes
            ?? config('vet.auth.default_session_timeout_minutes', 1440));
        $last = (int) $request->session()->get('last_activity_at', now()->getTimestamp());

        if ($minutes > 0 && now()->getTimestamp() - $last > $minutes * 60) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
                abort(401, __('vet.auth.timed_out'));
            }

            return redirect()->route('login')->with('status', __('vet.auth.timed_out'));
        }

        $request->session()->put('last_activity_at', now()->getTimestamp());

        return $next($request);
    }
}

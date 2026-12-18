<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADMIN accounts must turn on two-step login before they can use anything
 * else (SPEC 2). Until then every page sends them to the security settings.
 */
class RequireAdminTwoFactor
{
    /** Routes an admin can still reach while setting up two-step login. */
    private const ALLOWED = [
        'security.edit', 'password.confirm', 'password.confirmation', 'logout',
        'two-factor.*', 'livewire.*', 'profile.edit', 'appearance.edit',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (config('vet.require_admin_two_factor') && $user instanceof User && $user->needsTwoFactorSetup() && ! $request->routeIs(...self::ALLOWED)) {
            return redirect()->route('security.edit')->with('status', __('vet.auth.admin_two_factor_required'));
        }

        return $next($request);
    }
}

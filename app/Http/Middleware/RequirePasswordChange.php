<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** After an admin creates or resets an account, the user must choose their own password. */
class RequirePasswordChange
{
    private const ALLOWED = ['security.edit', 'password.confirm', 'password.confirmation', 'logout', 'livewire.*'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->must_change_password && ! $request->routeIs(...self::ALLOWED)) {
            return redirect()->route('security.edit')->with('status', __('vet.auth.must_change_password'));
        }

        return $next($request);
    }
}

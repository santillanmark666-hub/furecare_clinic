<?php

namespace App\Http\Middleware;

use App\Models\Owner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Owner portal sign-in: a verified owner id in the session, 30 minutes idle timeout, access still enabled. */
class PortalSession
{
    public const IDLE_MINUTES = 30;

    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->session()->get('portal_owner_id');
        $seen = (int) $request->session()->get('portal_seen_at', 0);
        $owner = $id ? Owner::query()->find($id) : null;

        if (! $owner || $owner->portal_enabled_at === null || $owner->anonymised_at !== null || now()->timestamp - $seen > self::IDLE_MINUTES * 60) {
            $request->session()->forget(['portal_owner_id', 'portal_seen_at']);

            return redirect()->route('portal.login');
        }

        $request->session()->put('portal_seen_at', now()->timestamp);
        $request->attributes->set('portal_owner', $owner);

        return $next($request);
    }
}

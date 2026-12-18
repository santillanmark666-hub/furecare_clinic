<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The owner portal is optional (UAT feedback): while it is switched off its pages do not exist. */
final class OwnerPortalEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('vet.owner_portal'), 404);

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Enums\AccessAction;
use App\Services\AccessLogger;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware that writes an access log row after a successful response.
 *
 * Usage: ->middleware('access:VIEW,owner') logs a VIEW of the route's {owner} model.
 *        ->middleware('access:EXPORT,AccessLog') logs an action on a type with no model.
 */
class LogAccess
{
    public function __construct(private readonly AccessLogger $accessLog) {}

    public function handle(Request $request, Closure $next, string $action, ?string $subject = null): Response
    {
        $response = $next($request);

        if ($response->isSuccessful() || $response->isRedirection()) {
            $bound = $subject !== null ? $request->route($subject) : null;

            $this->accessLog->log(
                AccessAction::from(strtoupper($action)),
                $bound instanceof Model ? $bound : $subject,
                details: ['route' => $request->route()?->getName()],
            );
        }

        return $response;
    }
}

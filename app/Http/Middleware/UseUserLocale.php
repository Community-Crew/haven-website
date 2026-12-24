<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers the app in the language the user picked there (users.locale), so
 * messages the API sends back - why a vote can't be cast, say - read in it.
 */
class UseUserLocale
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        // Put back afterwards, so nothing after this request (a queued job in
        // the same worker, the next test) carries on in their language.
        $previous = app()->getLocale();
        app()->setLocale($user->preferredLocale());

        try {
            return $next($request);
        } finally {
            app()->setLocale($previous);
        }
    }
}

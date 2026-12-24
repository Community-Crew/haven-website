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
        if ($user = $request->user()) {
            app()->setLocale($user->preferredLocale());
        }

        return $next($request);
    }
}

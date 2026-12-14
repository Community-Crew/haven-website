<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActivated
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->activated_at) {
            return response()->json([
                'errors' => 'ACCOUNT_NOT_ACTIVATED',
                'message' => 'Your account is not activated.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Their unit is sublet: the subletter uses it until the sublet ends.
        if ($user && ($sublet = $user->pausingSublet())) {
            return response()->json([
                'errors' => 'ACCOUNT_PAUSED_FOR_SUBLET',
                'message' => 'Your unit is sublet, so your account is paused until '.$sublet->ends_on->format('d-m-Y').'.',
                'paused_until' => $sublet->ends_on->toDateString(),
            ], Response::HTTP_FORBIDDEN);
        }

        if ($user && ($sublet = $user->subletIn) && ! $sublet->hasStarted()) {
            return response()->json([
                'errors' => 'SUBLET_NOT_STARTED',
                'message' => 'Your sublet starts on '.$sublet->starts_on->format('d-m-Y').'.',
                'starts_on' => $sublet->starts_on->toDateString(),
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}

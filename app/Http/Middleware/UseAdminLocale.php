<?php

namespace App\Http\Middleware;

use App\Filament\Support\AdminLocale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the admin panel to the signed-in admin's language. Registered as
 * persistent panel middleware, so Livewire requests get it too.
 */
class UseAdminLocale
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(AdminLocale::for($request->user()));

        return $next($request);
    }
}

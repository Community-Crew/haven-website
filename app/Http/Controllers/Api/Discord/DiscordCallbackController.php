<?php

namespace App\Http\Controllers\Api\Discord;

use App\Http\Controllers\Controller;
use App\Services\DiscordService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where Discord sends the browser back after authorizing. No Haven token
 * arrives here; the OAuth state says whose link it is.
 */
class DiscordCallbackController extends Controller
{
    public function __invoke(Request $request, DiscordService $discord): RedirectResponse
    {
        return redirect()->away($discord->finishLink(
            $request->query('state'),
            $request->query('code'),
            $request->query('error'),
        ));
    }
}

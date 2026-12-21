<?php

namespace App\Http\Controllers\Api\Calendar;

use App\Http\Controllers\Controller;
use App\Services\Calendar\CalendarFeedService;
use Dedoc\Scramble\Attributes\ExcludeRouteFromDocs;
use Illuminate\Http\Response;

/**
 * The personal calendar link itself, fetched by calendar apps without a
 * login: the secret in the URL is the only key. An unknown or reset secret
 * gets a plain 404.
 */
class CalendarFeedController extends Controller
{
    #[ExcludeRouteFromDocs]
    public function __invoke(string $token, CalendarFeedService $feeds): Response
    {
        $user = $feeds->userFor($token);

        abort_if($user === null, 404);

        return response($feeds->render($user), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="haven.ics"',
            'Cache-Control' => 'private, max-age=900',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}

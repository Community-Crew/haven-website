<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Services\DiscordService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DiscordLinkStartController extends Controller
{
    /**
     * Link Discord
     *
     * Returns the Discord authorization URL to open. Once the user agrees,
     * Discord sends them back via the backend, which adds them to Haven's
     * server with their roles and then redirects to
     * `/dashboard/profile?discord=<outcome>` on the frontend, or with
     * `app: true` to `havenportal://discord?discord=<outcome>` (outcome:
     * linked, denied, expired, taken, not_eligible or failed). The
     * profile's `discord.linked` turns true. 403 for someone who is neither
     * a resident nor a member, 503 when Discord isn't set up.
     */
    #[Group('Users')]
    public function __invoke(Request $request, DiscordService $discord): JsonResponse
    {
        if (! $discord->enabled()) {
            return response()->json([
                'errors' => 'DISCORD_UNAVAILABLE',
                'message' => 'Discord is not available.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        if (! $discord->eligible($request->user())) {
            return response()->json([
                'errors' => 'DISCORD_NOT_ELIGIBLE',
                'message' => 'Only residents and members can join the Discord server.',
            ], Response::HTTP_FORBIDDEN);
        }

        $request->validate([
            /**
             * Started in the iOS/Android app: return there afterwards.
             */
            'app' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => ['url' => $discord->authorizeUrl($request->user(), $request->boolean('app'))]]);
    }
}

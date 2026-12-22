<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\UserProfileResource;
use App\Services\DiscordService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;

class DiscordUnlinkController extends Controller
{
    /**
     * Unlink Discord
     *
     * Forgets the linked Discord account and takes its Bewoner/Lid roles
     * away, so the server is closed to it again. It isn't removed from the
     * server.
     */
    #[Group('Users')]
    public function __invoke(Request $request, DiscordService $discord): UserProfileResource
    {
        $discord->unlink($request->user());

        return new UserProfileResource($request->user()->refresh()->load(['unit', 'roles']));
    }
}

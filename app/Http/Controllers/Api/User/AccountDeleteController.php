<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\UserProfileResource;
use App\Services\ResidentOffboardingService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;

class AccountDeleteController extends Controller
{
    /**
     * Delete your account
     *
     * Closes the current user's account straight away: access to the app
     * ends, any membership and sublet end, and they get an email confirming
     * it. Their account and personal data are permanently removed on
     * `anonymizes_at` (30 days later); until then the board can still undo
     * it if they reply to that email. Reservations stay only as anonymous
     * statistics.
     */
    #[Group('Users')]
    public function __invoke(Request $request, ResidentOffboardingService $offboarding): UserProfileResource
    {
        $request->validate([
            /**
             * Must be true: guards against deleting by accident.
             *
             * @example true
             */
            'confirm' => ['accepted'],
        ]);

        $offboarding->deleteAccountOnRequest($request->user());

        return new UserProfileResource($request->user()->refresh()->load(['unit', 'roles']));
    }
}

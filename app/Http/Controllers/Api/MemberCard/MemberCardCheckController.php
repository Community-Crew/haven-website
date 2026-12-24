<?php

namespace App\Http\Controllers\Api\MemberCard;

use App\Http\Controllers\Controller;
use App\Services\MemberCardService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemberCardCheckController extends Controller
{
    /**
     * Check a member card
     *
     * For people allowed to check cards (permission `View:CheckMemberCard`,
     * same as the admin scanner page). Send the scanned QR value; `result`
     * is valid, invalid, expired (old code or screenshot) or inactive.
     * `repeat` is true when this exact code was already scanned.
     * `member.photo_url` is a short-lived link to the holder's photo, only
     * for the board (permission `ViewPhoto:User`); null otherwise.
     */
    #[Group('Member card')]
    public function __invoke(Request $request, MemberCardService $cards): JsonResponse
    {
        abort_unless($request->user()->can('View:CheckMemberCard'), 403);

        $validated = $request->validate(['code' => ['required', 'string', 'max:64']]);

        return response()->json(['data' => $cards->check($validated['code'], viewer: $request->user())]);
    }
}

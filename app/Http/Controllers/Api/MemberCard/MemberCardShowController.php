<?php

namespace App\Http\Controllers\Api\MemberCard;

use App\Http\Controllers\Controller;
use App\Services\GoogleWalletService;
use App\Services\MemberCardService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemberCardShowController extends Controller
{
    /**
     * View member card
     *
     * The current user's member card, for active members only. `code` holds
     * the TOTP secret and settings, so the app renders the QR code itself
     * and the card also works offline: the QR value is `pattern` with
     * `{totp}` replaced by the current code.
     */
    #[Group('Member card')]
    public function __invoke(Request $request, MemberCardService $cards, GoogleWalletService $google): JsonResponse
    {
        $membership = $request->user()->currentMembership()->with(['user', 'memberType'])->first();

        if (! $cards->hasCard($membership)) {
            return response()->json(['errors' => 'NO_MEMBER_CARD', 'message' => 'Only active members have a member card.'], 404);
        }

        return response()->json(['data' => [
            ...$cards->card($membership),
            'wallets' => [
                'google' => $google->isConfigured(),
                'apple' => false,
            ],
        ]]);
    }
}

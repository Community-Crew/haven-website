<?php

namespace App\Http\Controllers\Api\MemberCard;

use App\Http\Controllers\Controller;
use App\Jobs\SyncGoogleWalletPass;
use App\Services\MemberCardService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemberCardResetController extends Controller
{
    /**
     * Reset member card
     *
     * A new secret for the card, after a lost phone or a shared pass: codes
     * from the old one stop working, and a wallet pass gets the new one.
     */
    #[Group('Member card')]
    public function __invoke(Request $request, MemberCardService $cards): JsonResponse
    {
        $membership = $request->user()->currentMembership()->with(['user', 'memberType'])->first();

        if (! $cards->hasCard($membership)) {
            return response()->json(['errors' => 'NO_MEMBER_CARD', 'message' => 'Only active members have a member card.'], 404);
        }

        $cards->resetSecret($membership);

        if ($membership->google_wallet_issued_at) {
            SyncGoogleWalletPass::dispatch($membership);
        }

        return response()->json(['data' => $cards->card($membership)]);
    }
}

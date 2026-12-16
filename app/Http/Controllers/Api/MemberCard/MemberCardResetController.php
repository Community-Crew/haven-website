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
        $user = $request->user();

        if (! $cards->hasCard($user)) {
            return response()->json(['errors' => 'NO_MEMBER_CARD', 'message' => 'Only residents and active members have a Haven pass.'], 404);
        }

        $cards->resetSecret($user);

        if ($user->google_wallet_issued_at) {
            SyncGoogleWalletPass::dispatch($user);
        }

        return response()->json(['data' => $cards->card($user)]);
    }
}

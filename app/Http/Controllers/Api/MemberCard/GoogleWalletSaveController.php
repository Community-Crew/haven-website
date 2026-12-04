<?php

namespace App\Http\Controllers\Api\MemberCard;

use App\Http\Controllers\Controller;
use App\Services\GoogleWalletService;
use App\Services\MemberCardService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoogleWalletSaveController extends Controller
{
    /**
     * Add member card to Google Wallet
     *
     * Creates or refreshes the pass and returns the "Add to Google Wallet"
     * link to open.
     */
    #[Group('Member card')]
    public function __invoke(Request $request, MemberCardService $cards, GoogleWalletService $google): JsonResponse
    {
        $membership = $request->user()->currentMembership()->with(['user', 'memberType'])->first();

        if (! $cards->hasCard($membership)) {
            return response()->json(['errors' => 'NO_MEMBER_CARD', 'message' => 'Only active members have a member card.'], 404);
        }

        if (! $google->isConfigured()) {
            return response()->json(['errors' => 'WALLET_NOT_CONFIGURED', 'message' => 'Google Wallet is not set up yet.'], 503);
        }

        return response()->json(['data' => ['url' => $google->saveUrl($membership)]]);
    }
}

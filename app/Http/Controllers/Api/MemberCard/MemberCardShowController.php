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
     * View Haven pass
     *
     * The current user's pass, for current residents and active members.
     * `kind` is member or resident (members win). `code` holds
     * the TOTP secret and settings, so the app renders the QR code itself
     * and the card also works offline: the QR value is `pattern` with
     * `{totp}` replaced by the current code.
     */
    #[Group('Member card')]
    public function __invoke(Request $request, MemberCardService $cards, GoogleWalletService $google): JsonResponse
    {
        $user = $request->user();

        if (! $cards->hasCard($user)) {
            return response()->json(['errors' => 'NO_MEMBER_CARD', 'message' => 'Only residents and active members have a Haven pass.'], 404);
        }

        return response()->json(['data' => [
            ...$cards->card($user),
            'wallets' => [
                'google' => $google->isConfigured(),
                'apple' => false,
            ],
        ]]);
    }
}

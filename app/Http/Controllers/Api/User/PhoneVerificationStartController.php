<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Services\PhoneVerificationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PhoneVerificationStartController extends Controller
{
    /**
     * Start phone verification
     *
     * Returns a one-time code and a wa.me link that opens WhatsApp with it
     * filled in. Once the resident sends it, the number it came from is
     * stored as their verified phone number; the profile's
     * `phone_verified` turns true. 503 when WhatsApp isn't set up.
     */
    #[Group('Users')]
    public function __invoke(Request $request, PhoneVerificationService $verification): JsonResponse
    {
        if (! $verification->enabled()) {
            return response()->json([
                'errors' => 'PHONE_VERIFICATION_UNAVAILABLE',
                'message' => 'Phone verification is not available.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return response()->json(['data' => $verification->start($request->user())]);
    }
}

<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Mail\AccountActivatedMail;
use App\Models\RegistrationCode;
use App\Models\Sublet;
use App\Services\SubletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Propaganistas\LaravelPhone\PhoneNumber;
use Symfony\Component\HttpFoundation\Response;

class ActivateAccountController extends Controller
{
    /**
     * Handle the incoming account validation request.
     */
    public function __invoke(Request $request, SubletService $subletService): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string'],
            // Someone re-activating on a new unit already gave theirs.
            'phone' => [$request->user()->phone ? 'nullable' : 'required', 'string', 'phone:INTERNATIONAL,NL'],
        ]);

        $code = strtoupper(trim($request->code));

        // A resident's sublet code activates the subletter for that unit. It
        // looks like a registration code (see ActivationCode), so check both.
        $sublet = Sublet::claimable()->where('code', $code)->first();

        $registrationCode = $sublet ? null : RegistrationCode::where('code', $code)
            ->where('is_used', false)
            ->first();

        if (! $sublet && ! $registrationCode) {
            return response()->json([
                'message' => 'The registration code provided is invalid or has already been redeemed.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user = $request->user();

        if ($user->activated_at) {
            return response()->json([
                'message' => 'Your account profile is already activated.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $phone = $request->filled('phone')
            ? (new PhoneNumber($request->input('phone'), 'NL'))->formatE164()
            : $user->phone;

        if ($sublet) {
            if ($sublet->resident_id === $user->id) {
                return response()->json([
                    'message' => 'This code is for the person you sublet your unit to.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if (! $subletService->claim($sublet, $user, ['phone' => $phone])) {
                return response()->json([
                    'message' => 'The registration code provided is invalid or has already been redeemed.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $user->endBeneficiaryMemberships();

            Mail::to($user)->send(new AccountActivatedMail($user));

            return response()->json([
                'message' => 'Account activated for your sublet!',
                'user' => [
                    'is_activated' => true,
                    'activated_at' => $user->activated_at->toIso8601String(),
                    'unit_id' => $user->unit_id,
                ],
            ], Response::HTTP_OK);
        }

        // Clearing moved_out_at covers someone who moved to another unit
        // within Haven: their old unit's Vestide import marked them moved
        // out, and activating with the new unit's code cancels that before
        // they're anonymized.
        $user->update([
            'unit_id' => $registrationCode->unit_id,
            'previous_unit_id' => null,
            'activated_at' => now(),
            'moved_out_at' => null,
            'phone' => $phone,
            'postal_address' => null,
        ]);

        $user->endBeneficiaryMemberships();

        $registrationCode->update([
            'is_used' => true,
        ]);

        Mail::to($user)->send(new AccountActivatedMail($user));

        return response()->json([
            'message' => 'Account successfully activated and linked to your unit!',
            'user' => [
                'is_activated' => true,
                'activated_at' => $user->activated_at->toIso8601String(),
                'unit_id' => $user->unit_id,
            ],
        ], Response::HTTP_OK);
    }
}

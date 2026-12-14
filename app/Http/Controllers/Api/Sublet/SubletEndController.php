<?php

namespace App\Http\Controllers\Api\Sublet;

use App\Enums\SubletEndReason;
use App\Http\Controllers\Controller;
use App\Services\ResidentOffboardingService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SubletEndController extends Controller
{
    /**
     * End your sublet
     *
     * Ends the current resident's sublet right away, or cancels its code if
     * nobody used it yet. The subletter loses access and the resident's
     * own access comes back.
     */
    #[Group('Sublets')]
    public function __invoke(Request $request, ResidentOffboardingService $offboarding): JsonResponse
    {
        $sublet = $request->user()->openSubletOut();

        abort_if($sublet === null, Response::HTTP_NOT_FOUND, 'You have no sublet to end.');

        $offboarding->endSublet($sublet, SubletEndReason::ENDED_BY_RESIDENT);

        return response()->json(['message' => 'Your sublet has ended.']);
    }
}

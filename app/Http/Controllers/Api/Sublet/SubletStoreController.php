<?php

namespace App\Http\Controllers\Api\Sublet;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\User\StoreSubletRequest;
use App\Http\Resources\Api\SubletResource;
use App\Services\SubletService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class SubletStoreController extends Controller
{
    /**
     * Sublet your unit
     *
     * Gives the current resident a one-time code for the person they sublet
     * their unit to - creating it is the resident's OK. The subletter
     * activates their account with it (POST /user/activate). Once claimed,
     * from starts_on the resident's own access is paused until the sublet
     * ends: automatically after ends_on, or earlier via DELETE /user/sublet.
     */
    #[Group('Sublets')]
    public function __invoke(StoreSubletRequest $request, SubletService $sublets): JsonResponse
    {
        $sublet = $sublets->create(
            $request->user(),
            Carbon::parse($request->validated('starts_on')),
            Carbon::parse($request->validated('ends_on')),
        );

        return (new SubletResource($sublet))->response()->setStatusCode(Response::HTTP_CREATED);
    }
}

<?php

namespace App\Http\Controllers\Api\User;

use App\Enums\MembershipStatus;
use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\MembershipDocument;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MembershipDocumentsController extends Controller
{
    /**
     * View membership documents
     *
     * The current statutes and house rules to accept when applying. Either
     * is null until the board has published it, and both are null while the
     * board has closed applications.
     */
    #[Group('Users')]
    public function __invoke(Request $request): JsonResponse
    {
        // While the board has applications closed, no documents means the
        // app shows "not possible yet" instead of the form - except to
        // someone completing a pending membership the board created.
        $open = AppSetting::membershipApplicationsOpen()
            || $request->user()->currentMembership()->where('status', MembershipStatus::PENDING)->exists();

        $present = fn (?MembershipDocument $document) => $open && $document
            ? ['id' => $document->id, 'content' => $document->content]
            : null;

        return response()->json([
            'data' => [
                'statutes' => $present(MembershipDocument::current(MembershipDocument::STATUTES)),
                'rules' => $present(MembershipDocument::current(MembershipDocument::RULES)),
                /**
                 * False while the board has closed applications.
                 */
                'applications_open' => $open,
            ],
        ]);
    }
}

<?php

namespace App\Http\Controllers\Api\Faq;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserFaqController extends FaqIndexController
{
    /**
     * FAQ for residents
     *
     * Same as the public FAQ, plus what is only for residents. Someone who
     * hasn't activated their account gets just the public part: anyone can
     * register a login.
     */
    #[Group('FAQ')]
    public function __invoke(Request $request): JsonResponse
    {
        return $this->faq(publicOnly: $request->user()?->activated_at === null);
    }
}

<?php

namespace App\Http\Controllers\Api\PublicPage;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\PublicPageResource;
use App\Models\PublicPage;
use Dedoc\Scramble\Attributes\Group;

class PublicPagePreviewController extends Controller
{
    /**
     * Preview a public page
     *
     * A page with its unpublished changes, for whoever has the signed link
     * from the admin (PublicPage::previewUrl()). A 403 once it expired.
     */
    #[Group('Public pages')]
    public function __invoke(PublicPage $publicPage): PublicPageResource
    {
        return new PublicPageResource($publicPage->withDraft());
    }
}

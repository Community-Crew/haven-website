<?php

namespace App\Http\Controllers\Api\PublicPage;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\PublicPageResource;
use App\Models\PublicPage;
use Dedoc\Scramble\Attributes\Group;

class PublicPageShowController extends Controller
{
    /**
     * View a public page
     *
     * A published page by its slug, as a list of blocks. An address the page
     * used to have works too: `slug` in the response is then the current
     * one, to redirect to. An unpublished page is a 404, like one that
     * doesn't exist.
     */
    #[Group('Public pages')]
    public function __invoke(string $slug): PublicPageResource
    {
        return new PublicPageResource(PublicPage::findPublished($slug) ?? abort(404));
    }
}

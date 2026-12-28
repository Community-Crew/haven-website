<?php

namespace App\Http\Controllers\Api\PublicSite;

use App\Http\Controllers\Controller;
use App\Models\PublicPage;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;

class PublicSharePreviewController extends Controller
{
    /**
     * A public page for link previews
     *
     * A bare HTML page with a title, description and image. WhatsApp,
     * Discord and the like don't run the website's JavaScript, so the web
     * server passes their requests on to this - see docs/public-pages.md.
     * Without a slug: the home page.
     */
    #[Group('Public pages')]
    public function __invoke(?string $slug = null): Response
    {
        // The website's own page, not one of the admins'.
        if ($slug === 'faq') {
            return response()->view('public.share-preview', ['page' => null, 'title' => 'Veelgestelde vragen', 'path' => '/faq']);
        }

        $page = $slug === null
            ? PublicPage::query()->published()->where('is_home', true)->first()
            : PublicPage::findPublished($slug);

        // Without a home page / still exists, just with nothing to say.
        abort_if($page === null && $slug !== null, 404);

        return response()->view('public.share-preview', ['page' => $page]);
    }
}

<?php

namespace App\Http\Controllers\Api\PublicSite;

use App\Http\Controllers\Controller;
use App\Models\PublicPage;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;

class PublicSitemapController extends Controller
{
    /**
     * Sitemap of the public website
     *
     * For search engines. The web server passes /sitemap.xml on to this -
     * see docs/public-pages.md.
     */
    #[Group('Public pages')]
    public function __invoke(): Response
    {
        $pages = PublicPage::query()->published()->orderBy('sort_order')->orderBy('id')->get(['id', 'slug', 'is_home', 'updated_at']);

        return response()
            ->view('public.sitemap', ['pages' => $pages])
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}

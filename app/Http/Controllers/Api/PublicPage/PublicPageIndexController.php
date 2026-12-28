<?php

namespace App\Http\Controllers\Api\PublicPage;

use App\Http\Controllers\Controller;
use App\Models\PublicPage;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

class PublicPageIndexController extends Controller
{
    /**
     * List public pages
     *
     * Every published page of the public website in display order, without
     * its content - for menus and sitemaps. Dutch text plus an optional
     * English translation (`*_en`, null when not translated - fall back to
     * the Dutch).
     */
    #[Group('Public pages')]
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'data' => PublicPage::query()
                ->published()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['slug', 'title', 'title_en', 'summary', 'summary_en', 'updated_at']),
        ]);
    }
}

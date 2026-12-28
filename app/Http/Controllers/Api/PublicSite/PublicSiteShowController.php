<?php

namespace App\Http\Controllers\Api\PublicSite;

use App\Http\Controllers\Controller;
use App\Models\PublicMenu;
use App\Models\PublicPage;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

class PublicSiteShowController extends Controller
{
    /**
     * The public website's menus and home page
     *
     * `home` is the slug of the page to show at /, or null when none is
     * chosen or published. Menu items are `{label, label_en, url, children}`;
     * `url` is null for an item that only opens its submenu.
     */
    #[Group('Public pages')]
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'data' => [
                'home' => PublicPage::query()->published()->where('is_home', true)->value('slug'),
                ...PublicMenu::current()->forApi(),
            ],
        ]);
    }
}

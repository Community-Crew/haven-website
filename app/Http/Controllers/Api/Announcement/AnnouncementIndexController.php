<?php

namespace App\Http\Controllers\Api\Announcement;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnouncementIndexController extends Controller
{
    /**
     * Current announcements
     *
     * The board's announcements running today, for the banner above the
     * agenda, in the user's language (Dutch when there's no English).
     */
    #[Group('Announcements')]
    public function __invoke(Request $request): JsonResponse
    {
        $locale = $request->user()?->preferredLocale() ?: 'nl';

        $announcements = Announcement::query()
            ->where('in_app', true)
            ->current()
            ->get()
            ->map(fn (Announcement $announcement) => [
                'id' => $announcement->id,
                ...$announcement->textFor($locale),
                'starts_on' => $announcement->starts_on->toDateString(),
                'ends_on' => $announcement->ends_on->toDateString(),
                // Changes when it's edited, so an edit shows again to whoever closed it.
                'version' => $announcement->updated_at?->getTimestamp(),
            ]);

        return response()->json(['data' => $announcements]);
    }
}

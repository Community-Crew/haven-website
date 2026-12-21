<?php

namespace App\Services\Calendar;

use App\Enums\RegistrationStatus;
use App\Models\AgendaItem;
use App\Models\AgendaItemRegistration;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;

/**
 * Someone's personal calendar link: every activity they'd see in the app
 * (non-public agendas too), with their own sign-ups marked. The link holds
 * a secret, so it's per person and can be reset; the secret is stored
 * encrypted (to show the link again) and looked up by its hash.
 */
class CalendarFeedService
{
    /** How far back and ahead the feed reaches. */
    public const DAYS_BACK = 30;

    public const DAYS_AHEAD = 365;

    public function url(User $user): string
    {
        return route('api.v1.calendar.feed', ['token' => $this->token($user)]);
    }

    /**
     * The same link with webcal://, which phones open as "subscribe".
     */
    public function webcalUrl(User $user): string
    {
        return preg_replace('#^https?://#', 'webcal://', $this->url($user));
    }

    public function token(User $user): string
    {
        if (! $user->calendar_token) {
            $this->reset($user);
        }

        return $user->calendar_token;
    }

    /**
     * A new secret: the old link stops working.
     */
    public function reset(User $user): void
    {
        $token = Str::random(40);

        $user->forceFill([
            'calendar_token' => $token,
            'calendar_token_hash' => hash('sha256', $token),
        ])->save();
    }

    public function userFor(string $token): ?User
    {
        return User::query()
            ->where('calendar_token_hash', hash('sha256', $token))
            ->whereNull('anonymized_at')
            ->first();
    }

    public function render(User $user): string
    {
        $previous = App::getLocale();
        App::setLocale($user->preferredLocale() ?: 'nl');

        try {
            $registrations = AgendaItemRegistration::query()
                ->where('user_id', $user->id)
                ->whereIn('status', [RegistrationStatus::REGISTERED, RegistrationStatus::WAITLISTED])
                ->pluck('status', 'agenda_item_id');

            $calendar = new ICalendar('Haven');
            $frontend = rtrim((string) config('services.frontend_url'), '/');

            AgendaItem::query()
                ->with('agenda:id,name,slug', 'organisation:id,name')
                ->where('end_date', '>=', now()->subDays(self::DAYS_BACK))
                ->where('start_date', '<=', now()->addDays(self::DAYS_AHEAD))
                ->orderBy('start_date')
                ->each(function (AgendaItem $item) use ($calendar, $frontend, $registrations) {
                    $status = $registrations->get($item->id);
                    $mark = match ($status) {
                        RegistrationStatus::REGISTERED => '✓ ',
                        RegistrationStatus::WAITLISTED => __('calendar_feed.waitlist').' ',
                        default => '',
                    };
                    $url = $item->agenda ? "{$frontend}/dashboard/agenda/{$item->agenda->slug}/items/{$item->id}" : null;

                    $calendar->event([
                        'uid' => "agenda-item-{$item->id}@havencommunity.nl",
                        // Stored in Haven's own time (Europe/Amsterdam).
                        'start' => Carbon::parse($item->start_date),
                        'end' => Carbon::parse($item->end_date),
                        'stamp' => $item->updated_at ?? now(),
                        'summary' => $mark.$item->title,
                        'description' => collect([
                            $status ? ($status === RegistrationStatus::REGISTERED ? __('calendar_feed.registered') : __('calendar_feed.waitlisted')) : null,
                            $item->short_description,
                            $item->organisation?->name,
                            $url,
                        ])->filter()->implode("\n\n"),
                        'url' => $url,
                        'categories' => $item->agenda?->name,
                        'status' => 'CONFIRMED',
                    ]);
                }, 200);

            return $calendar->render();
        } finally {
            App::setLocale($previous);
        }
    }
}

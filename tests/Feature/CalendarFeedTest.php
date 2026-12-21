<?php

use App\Enums\RegistrationStatus;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Models\Agenda;
use App\Models\AgendaItem;
use App\Models\AgendaItemRegistration;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Calendar\CalendarFeedService;
use App\Services\Calendar\ICalendar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-06 10:00'));
    // Keycloak's JWKS check is real; actingAs() stands in for it.
    $this->withoutMiddleware([ValidateKeycloakToken::class]);
    $this->user = User::factory()->create(['email' => Str::random(8).'@example.com', 'keycloak_id' => 'kc-'.Str::random(8), 'locale' => 'en', 'privacy_policy_accepted_at' => now()]);
    $this->private = Agenda::create(['name' => 'Maintenance', 'description' => 'x', 'public' => false]);
    $this->item = AgendaItem::create([
        'title' => 'Quiz, night; ½ price',
        'description' => '<p>x</p>',
        'start_date' => '2027-01-12 20:00:00',
        'end_date' => '2027-01-12 22:00:00',
        'agenda_id' => $this->private->id,
        'organisation_id' => Organisation::create(['name' => 'Crew', 'is_commission' => true])->id,
        'user_id' => $this->user->id,
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('gives a personal link and serves the agenda on it, sign-ups marked', function () {
    AgendaItemRegistration::create(['agenda_item_id' => $this->item->id, 'user_id' => $this->user->id, 'status' => RegistrationStatus::REGISTERED, 'queued_at' => now()]);
    $this->actingAs($this->user);

    $url = $this->getJson('/api/v1/user/calendar-feed')->assertOk()->json('data.url');
    expect($this->getJson('/api/v1/user/calendar-feed')->json('data.webcal_url'))->toStartWith('webcal://');

    auth()->logout();
    $response = $this->get(parse_url($url, PHP_URL_PATH))->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/calendar')
        ->and($response->getContent())
        ->toContain("BEGIN:VCALENDAR\r\n")
        ->toContain('DTSTART:20270112T190000Z')
        ->toContain('SUMMARY:✓ Quiz\, night\; ½ price')
        ->toContain('You are signed up.')
        ->toContain('CATEGORIES:Maintenance');
});

it('stops the old link on a reset', function () {
    $this->actingAs($this->user);
    $old = parse_url($this->getJson('/api/v1/user/calendar-feed')->json('data.url'), PHP_URL_PATH);
    $new = parse_url($this->postJson('/api/v1/user/calendar-feed/reset')->assertOk()->json('data.url'), PHP_URL_PATH);

    auth()->logout();
    expect($new)->not->toBe($old);
    $this->get($old)->assertNotFound();
    $this->get($new)->assertOk();
});

it('stores the secret only encrypted and hashed', function () {
    app(CalendarFeedService::class)->token($this->user);
    $row = DB::table('users')->where('id', $this->user->id)->first();

    expect($row->calendar_token)->not->toBe($this->user->calendar_token)
        ->and($row->calendar_token_hash)->toBe(hash('sha256', $this->user->calendar_token))
        ->and($this->user->toArray())->not->toHaveKeys(['calendar_token', 'calendar_token_hash']);
});

it('serves nothing for an unknown or anonymized user', function () {
    $this->get('/api/v1/calendar/'.Str::random(40).'.ics')->assertNotFound();

    $token = app(CalendarFeedService::class)->token($this->user);
    $this->user->forceFill(['anonymized_at' => now()])->save();
    $this->get("/api/v1/calendar/{$token}.ics")->assertNotFound();
});

it('folds long lines without splitting characters', function () {
    $calendar = (new ICalendar('Haven'))->event([
        'uid' => 'x', 'start' => now(), 'end' => now(), 'stamp' => now(),
        'summary' => str_repeat('é', 60),
    ])->render();

    foreach (explode("\r\n", $calendar) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75)
            ->and(mb_check_encoding($line, 'UTF-8'))->toBeTrue();
    }
    expect(str_replace("\r\n ", '', $calendar))->toContain('SUMMARY:'.str_repeat('é', 60));
});

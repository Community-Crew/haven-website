<?php

use App\Enums\MembershipStatus;
use App\Enums\RegistrationAudience;
use App\Enums\RegistrationStatus;
use App\Filament\Pages\CheckMemberCard;
use App\Filament\Resources\AgendaItems\Pages\ViewAgendaItem;
use App\Filament\Resources\AgendaItems\RelationManagers\RegistrationsRelationManager;
use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Mail\ActivityWaitlistPromotedMail;
use App\Models\Agenda;
use App\Models\AgendaItem;
use App\Models\AgendaItemRegistration;
use App\Models\Membership;
use App\Models\MemberType;
use App\Models\Organisation;
use App\Models\User;
use App\Services\ActivityRegistrationService;
use App\Services\MemberCardService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Mail::fake();
    $this->withoutMiddleware([ValidateKeycloakToken::class, EnsureUserAcceptedPrivacyPolicy::class]);
});

function activityUser(array $attributes = []): User
{
    $id = Str::random(8);

    return User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}", 'activated_at' => now(), ...$attributes]);
}

function makeActivity(array $attributes = []): AgendaItem
{
    $organiser = activityUser();

    return AgendaItem::create([
        'title' => 'Pubquiz',
        'description' => '<p>Quiz</p>',
        'short_description' => 'Quiz',
        'start_date' => now()->addDays(3)->setTime(20, 0),
        'end_date' => now()->addDays(3)->setTime(23, 0),
        'user_id' => $organiser->id,
        'organisation_id' => Organisation::firstOrCreate(['name' => 'Activiteitencommissie'], ['is_commission' => true])->id,
        'agenda_id' => Agenda::firstOrCreate(['name' => 'Activiteiten'], ['description' => 'Activiteiten'])->id,
        'registration_enabled' => true,
        'registration_audience' => RegistrationAudience::RESIDENTS,
        ...$attributes,
    ]);
}

function register(User $user, AgendaItem $item)
{
    return test()->actingAs($user)->postJson("/api/v1/agenda-items/{$item->id}/registration");
}

it('signs a resident up and shows the counts on the agenda', function () {
    $item = makeActivity(['capacity' => 10]);
    $user = activityUser();

    register($user, $item)
        ->assertOk()
        ->assertJsonPath('data.status', 'registered')
        ->assertJsonPath('data.can_cancel', true)
        ->assertJsonPath('data.spots_left', 9);

    $this->getJson("/api/v1/agendas/{$item->agenda->slug}")
        ->assertJsonPath('data.items.0.registration.registered_count', 1)
        ->assertJsonPath('data.items.0.registration.spots_left', 9)
        ->assertJsonPath('data.items.0.registration.is_open', true)
        ->assertJsonPath('data.items.0.registration.audience', 'residents');
});

it('shows no registration block on ordinary agenda items', function () {
    $item = makeActivity(['registration_enabled' => false]);

    $this->getJson("/api/v1/agendas/{$item->agenda->slug}")->assertJsonPath('data.items.0.registration', null);
    $this->actingAs(activityUser())->getJson("/api/v1/agenda-items/{$item->id}/registration")->assertNotFound();
});

it('puts people on a waiting list when full and moves the first up on a cancellation', function () {
    $item = makeActivity(['capacity' => 1]);
    [$first, $second, $third] = [activityUser(), activityUser(), activityUser()];

    register($first, $item)->assertJsonPath('data.status', 'registered');
    register($second, $item)->assertJsonPath('data.status', 'waitlisted')->assertJsonPath('data.waitlist_position', 1);
    register($third, $item)->assertJsonPath('data.waitlist_position', 2);

    $this->actingAs($first)->deleteJson("/api/v1/agenda-items/{$item->id}/registration")
        ->assertOk()
        ->assertJsonPath('data.status', null);

    $this->actingAs($second)->getJson("/api/v1/agenda-items/{$item->id}/registration")->assertJsonPath('data.status', 'registered');
    $this->actingAs($third)->getJson("/api/v1/agenda-items/{$item->id}/registration")->assertJsonPath('data.waitlist_position', 1);
    Mail::assertSent(ActivityWaitlistPromotedMail::class, fn ($mail) => $mail->hasTo($second->email));
    Mail::assertSentCount(1);

    // Signing up again after cancelling: back of the queue.
    register($first, $item)->assertJsonPath('data.status', 'waitlisted')->assertJsonPath('data.waitlist_position', 2);
});

it('moves the waiting list up when the board adds places', function () {
    $item = makeActivity(['capacity' => 1]);
    register(activityUser(), $item);
    $waiting = [activityUser(), activityUser(), activityUser()];
    foreach ($waiting as $user) {
        register($user, $item);
    }

    $item->update(['capacity' => 3]);

    expect($item->registrations()->registered()->count())->toBe(3)
        ->and($item->registrations()->waitlisted()->sole()->user_id)->toBe($waiting[2]->id);
    Mail::assertSentCount(2);
});

it('does not move anyone up once the activity has started', function () {
    $item = makeActivity(['capacity' => 1]);
    $first = activityUser();
    register($first, $item);
    register(activityUser(), $item);
    $this->travelTo($item->startsAt()->addMinute());

    app(ActivityRegistrationService::class)->cancel($item->registrations()->where('user_id', $first->id)->sole());

    expect($item->registrations()->waitlisted()->count())->toBe(1);
    Mail::assertNothingSent();
});

it('checks who may sign up per activity', function () {
    $resident = activityUser();
    $formerMember = activityUser(['activated_at' => null, 'moved_out_at' => now()]);
    Membership::create([
        'user_id' => $formerMember->id,
        'member_type_id' => MemberType::firstOrCreate(['name' => 'Begunstiger'], ['is_beneficiary' => true])->id,
        'status' => MembershipStatus::ACTIVE,
        'joined_at' => '2026-01-01',
    ]);

    $forResidents = makeActivity();
    $forMembers = makeActivity(['registration_audience' => RegistrationAudience::MEMBERS]);
    $forEveryone = makeActivity(['registration_audience' => RegistrationAudience::EVERYONE]);

    register($resident, $forResidents)->assertOk();
    register($resident, $forMembers)->assertUnprocessable()->assertJsonPath('errors', 'REGISTRATION_NOT_ELIGIBLE');
    register($formerMember, $forResidents)->assertUnprocessable()->assertJsonPath('errors', 'REGISTRATION_NOT_ELIGIBLE');
    register($formerMember, $forMembers)->assertOk();
    register($formerMember, $forEveryone)->assertOk();
    $this->actingAs($resident)->getJson("/api/v1/agenda-items/{$forMembers->id}/registration")
        ->assertJsonPath('data.refusal', 'REGISTRATION_NOT_ELIGIBLE');
});

it('closes sign-up at the deadline, and cancelling when it starts', function () {
    $item = makeActivity(['registration_deadline' => now()->addDay()]);
    $early = activityUser();
    register($early, $item)->assertOk();

    $this->travel(2)->days();
    register(activityUser(), $item)->assertUnprocessable()->assertJsonPath('errors', 'REGISTRATION_CLOSED');
    // Past the deadline you can still give up your spot...
    $this->actingAs($early)->deleteJson("/api/v1/agenda-items/{$item->id}/registration")->assertOk();

    // ...but not once it has started.
    $late = makeActivity(['registration_deadline' => null]);
    register($early, $late)->assertOk();
    $this->travelTo($late->startsAt()->addMinute());
    $this->actingAs($early)->deleteJson("/api/v1/agenda-items/{$late->id}/registration")
        ->assertUnprocessable()->assertJsonPath('errors', 'ACTIVITY_STARTED');
});

it('lists your upcoming activities', function () {
    $user = activityUser();
    $later = makeActivity(['title' => 'Later', 'start_date' => now()->addWeek(), 'end_date' => now()->addWeek()->addHour()]);
    $sooner = makeActivity(['title' => 'Sooner']);
    $cancelled = makeActivity(['title' => 'Cancelled']);
    register($user, $later);
    register($user, $sooner);
    register($user, $cancelled);
    $this->actingAs($user)->deleteJson("/api/v1/agenda-items/{$cancelled->id}/registration");

    $this->getJson('/api/v1/activities/me')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.activity.title', 'Sooner')
        ->assertJsonPath('data.1.activity.title', 'Later');
});

it('checks people in with their Haven pass', function () {
    $item = makeActivity(['capacity' => 1]);
    $passes = app(MemberCardService::class);
    [$coming, $waiting, $stranger] = [activityUser(), activityUser(), activityUser()];
    register($coming, $item);
    register($waiting, $item);

    $checker = activityUser();
    $this->actingAs(activityUser())
        ->postJson("/api/v1/agenda-items/{$item->id}/check-in", ['code' => $passes->payload($coming)])
        ->assertForbidden();

    $checker->givePermissionTo(Permission::findOrCreate('View:CheckMemberCard', 'web'));
    $checkIn = fn (string $code) => $this->actingAs($checker)->postJson("/api/v1/agenda-items/{$item->id}/check-in", ['code' => $code]);

    $checkIn($passes->payload($coming))->assertOk()->assertJsonPath('data.result', 'checked_in')->assertJsonPath('data.kind', 'resident');
    $checkIn($passes->payload($coming))->assertJsonPath('data.result', 'already_checked_in');
    $checkIn($passes->payload($waiting))->assertJsonPath('data.result', 'waitlisted');
    $checkIn($passes->payload($stranger))->assertJsonPath('data.result', 'not_registered');
    $checkIn('nonsense')->assertJsonPath('data.result', 'invalid');

    expect($item->registrations()->where('user_id', $coming->id)->sole()->checked_in_at)->not->toBeNull();
});

it('checks people in on the admin scanner and lists sign-ups', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $item = makeActivity();
    $user = activityUser(['name' => 'Noor Jansen']);
    register($user, $item);

    $admin = activityUser();
    foreach (['View:CheckMemberCard', 'View:AgendaItem', 'ViewAny:AgendaItem', 'Update:AgendaItem'] as $permission) {
        $admin->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $this->actingAs($admin);

    Livewire::test(CheckMemberCard::class)
        ->set('activityId', $item->id)
        ->set('code', app(MemberCardService::class)->payload($user))
        ->call('check')
        ->assertSet('checkIn.result', 'checked_in')
        ->assertSee('Checked in')
        ->assertSee('BEWONER');

    Livewire::test(RegistrationsRelationManager::class, ['ownerRecord' => $item, 'pageClass' => ViewAgendaItem::class])
        ->assertCanSeeTableRecords($item->registrations)
        ->assertSee('Noor Jansen');
});

it('lets two people not both take the last spot', function () {
    $item = makeActivity(['capacity' => 1]);
    $service = app(ActivityRegistrationService::class);

    $service->register(activityUser(), $item);
    $second = $service->register(activityUser(), $item);

    expect($second->status)->toBe(RegistrationStatus::WAITLISTED)
        ->and(AgendaItemRegistration::count())->toBe(2);
});

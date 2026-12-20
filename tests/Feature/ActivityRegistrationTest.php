<?php

use App\Enums\MembershipStatus;
use App\Enums\RegistrationAudience;
use App\Enums\RegistrationStatus;
use App\Filament\Pages\CheckMemberCard;
use App\Filament\Resources\AgendaItems\Pages\EditAgendaItem;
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
use App\Models\QuestionTemplate;
use App\Models\User;
use App\Services\ActivityRegistrationService;
use App\Services\MemberCardService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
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

it('says who organises each activity on the agenda', function () {
    $item = makeActivity(['registration_enabled' => false]);
    $organisation = ['id' => $item->organisation->id, 'name' => 'Activiteitencommissie', 'slug' => $item->organisation->slug];

    $this->getJson("/api/v1/agendas/{$item->agenda->slug}")->assertJsonPath('data.items.0.organisation', $organisation);
    $this->getJson('/api/v1/agendas')->assertJsonPath('data.0.items.0.organisation', $organisation);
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

function withQuestions(array $attributes = []): AgendaItem
{
    return makeActivity([
        'registration_questions' => [
            ['id' => 'diet', 'label' => 'Eten', 'type' => 'choice', 'options' => ['vlees', 'vega', 'vegan'], 'required' => true],
            ['id' => 'allergy', 'label' => 'Allergieën', 'type' => 'short', 'required' => false],
            ['id' => 'rules', 'label' => 'Ik ruim mee op', 'type' => 'boolean', 'required' => true],
            ['id' => 'plusone', 'label' => 'Ik neem iemand mee', 'type' => 'boolean', 'required' => false, 'show_at_check_in' => false],
        ],
        ...$attributes,
    ]);
}

it('asks the activity questions on signing up and checks the answers', function () {
    $item = withQuestions();
    $user = activityUser();

    $this->getJson("/api/v1/agendas/{$item->agenda->slug}")
        ->assertJsonPath('data.items.0.registration.questions.0.label', 'Eten')
        ->assertJsonPath('data.items.0.registration.questions.0.options', ['vlees', 'vega', 'vegan']);

    $this->actingAs($user)->postJson("/api/v1/agenda-items/{$item->id}/registration", ['answers' => ['diet' => 'pizza']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['answers.diet', 'answers.rules']);

    $this->postJson("/api/v1/agenda-items/{$item->id}/registration", ['answers' => [
        'diet' => 'vega', 'allergy' => ' noten ', 'rules' => true, 'unknown' => 'x',
    ]])
        ->assertOk()
        ->assertJsonPath('data.answers', ['diet' => 'vega', 'allergy' => 'noten', 'rules' => true]);

    $this->patchJson("/api/v1/agenda-items/{$item->id}/registration", ['answers' => ['diet' => 'vegan', 'rules' => true]])
        ->assertOk()
        ->assertJsonPath('data.status', 'registered')
        ->assertJsonPath('data.answers', ['diet' => 'vegan', 'rules' => true]);
});

it('keeps answers encrypted and out of the audit log', function () {
    $item = withQuestions();
    $user = activityUser();
    $this->actingAs($user)->postJson("/api/v1/agenda-items/{$item->id}/registration", ['answers' => ['diet' => 'vega', 'allergy' => 'pinda', 'rules' => true]])->assertOk();

    expect(DB::table('agenda_item_registrations')->value('answers'))->not->toContain('pinda')
        ->and(Activity::all()->pluck('properties')->toJson())->not->toContain('pinda');
});

it('shows organisers who is coming with answers and totals, and nobody else', function () {
    $organiser = activityUser();
    $commissionMember = activityUser();
    $item = withQuestions(['user_id' => $organiser->id, 'capacity' => 2]);
    $item->organisation->users()->attach($commissionMember);

    foreach ([['vega', true], ['vega', false], ['vlees', false]] as [$diet, $plusOne]) {
        $this->actingAs(activityUser())->postJson("/api/v1/agenda-items/{$item->id}/registration", ['answers' => ['diet' => $diet, 'rules' => true, 'plusone' => $plusOne]]);
    }

    $this->actingAs(activityUser())->getJson("/api/v1/agenda-items/{$item->id}/participants")->assertForbidden();

    $this->actingAs($commissionMember)->getJson("/api/v1/agenda-items/{$item->id}/registration")->assertJsonPath('data.can_manage', true);
    $this->actingAs($organiser)->getJson("/api/v1/agenda-items/{$item->id}/participants")
        ->assertOk()
        ->assertJsonCount(3, 'data.participants')
        ->assertJsonPath('data.participants.2.status', 'waitlisted')
        ->assertJsonPath('data.participants.2.waitlist_position', 1)
        ->assertJsonPath('data.participants.0.answers.diet', 'vega')
        // Totals only over who's signed up, not the waiting list.
        ->assertJsonPath('data.summary.0.counts', ['vlees' => 0, 'vega' => 2, 'vegan' => 0])
        ->assertJsonPath('data.summary.2.counts', ['yes' => 1, 'no' => 1]);
});

it('lets the organiser and commission check people in at their own activity only', function () {
    $organiser = activityUser();
    $commissionMember = activityUser();
    $item = makeActivity(['user_id' => $organiser->id]);
    $item->organisation->users()->attach($commissionMember);
    $other = makeActivity(['organisation_id' => Organisation::create(['name' => 'Tuincommissie', 'is_commission' => true])->id]);
    $guest = activityUser();
    register($guest, $item);
    $code = app(MemberCardService::class)->payload($guest);

    $this->actingAs($commissionMember)->getJson('/api/v1/user')->assertJsonPath('data.can_check_in_activities', true);
    $this->getJson('/api/v1/activities/check-in')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $item->id);
    $this->postJson("/api/v1/agenda-items/{$other->id}/check-in", ['code' => $code])->assertForbidden();
    // Checking passes in general stays with the board.
    $this->postJson('/api/v1/member-card/check', ['code' => $code])->assertForbidden();

    $this->actingAs($organiser)->postJson("/api/v1/agenda-items/{$item->id}/check-in", ['code' => $code])
        ->assertOk()
        ->assertJsonPath('data.result', 'checked_in')
        ->assertJsonPath('data.kind', 'resident')
        ->assertJsonPath('data.is_resident', true);

    $this->actingAs(activityUser())->getJson('/api/v1/user')->assertJsonPath('data.can_check_in_activities', false);
});

it('shows the answers when checking someone in', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $organiser = activityUser();
    $item = withQuestions(['user_id' => $organiser->id]);
    $guest = activityUser();
    $this->actingAs($guest)->postJson("/api/v1/agenda-items/{$item->id}/registration", ['answers' => ['diet' => 'vegan', 'allergy' => 'pinda', 'rules' => true, 'plusone' => true]])->assertOk();
    $passes = app(MemberCardService::class);

    $this->actingAs($organiser)->postJson("/api/v1/agenda-items/{$item->id}/check-in", ['code' => $passes->payload($guest)])
        ->assertJsonPath('data.result', 'checked_in')
        ->assertJsonPath('data.answers', [
            ['label' => 'Eten', 'value' => 'vegan'],
            ['label' => 'Allergieën', 'value' => 'pinda'],
            ['label' => 'Ik ruim mee op', 'value' => true],
            // "Ik neem iemand mee" is switched off for check-in.
        ]);

    // Someone who isn't signed up: nothing to show.
    $this->postJson("/api/v1/agenda-items/{$item->id}/check-in", ['code' => $passes->payload(activityUser())])
        ->assertJsonPath('data.result', 'not_registered')
        ->assertJsonPath('data.answers', []);

    $admin = activityUser();
    $admin->givePermissionTo(Permission::findOrCreate('View:CheckMemberCard', 'web'));
    $this->actingAs($admin);
    Livewire::test(CheckMemberCard::class)
        ->set('activityId', $item->id)
        ->set('code', $passes->payload($guest, time() + 30))
        ->call('check')
        ->assertSee('Al') // already checked in
        ->assertSee('Allergieën:')
        ->assertSee('pinda');
});

it('wipes answers 30 days after the activity, keeping the registration', function () {
    $item = withQuestions();
    $this->actingAs(activityUser())->postJson("/api/v1/agenda-items/{$item->id}/registration", ['answers' => ['diet' => 'vega', 'rules' => true]]);

    $this->travelTo($item->endsAt()->addDays(29));
    $this->artisan('app:purge-activity-answers')->assertSuccessful();
    expect(AgendaItemRegistration::sole()->answers)->not->toBeNull();

    $this->travelTo($item->endsAt()->addDays(31));
    $this->artisan('app:purge-activity-answers')->assertSuccessful();
    expect(AgendaItemRegistration::sole())->answers->toBeNull()->status->toBe(RegistrationStatus::REGISTERED);
});

it('lets the board set up questions in the admin and export the sign-ups', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = activityUser();
    foreach (['View:AgendaItem', 'ViewAny:AgendaItem', 'Update:AgendaItem', 'ManageAllOrganisations:AgendaItem'] as $permission) {
        $admin->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $item = makeActivity();
    $this->actingAs($admin);

    Livewire::test(EditAgendaItem::class, ['record' => $item->slug])
        ->set('data.registration_questions', [
            'a' => ['id' => 'diet', 'label' => 'Eten', 'type' => 'choice', 'options' => ['vlees', 'vega'], 'required' => true, 'show_at_check_in' => true],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($item->fresh()->questions())->toBe([
        ['id' => 'diet', 'label' => 'Eten', 'type' => 'choice', 'options' => ['vlees', 'vega'], 'required' => true, 'show_at_check_in' => true],
    ]);

    $this->actingAs(activityUser())->postJson("/api/v1/agenda-items/{$item->id}/registration", ['answers' => ['diet' => 'vega']])->assertOk();
    $this->actingAs($admin);

    Livewire::test(RegistrationsRelationManager::class, ['ownerRecord' => $item->fresh(), 'pageClass' => ViewAgendaItem::class])
        ->assertSee('Eten: vega')
        ->callTableAction('export')
        ->assertFileDownloaded(Str::slug($item->title).'-sign-ups.csv');
});

it('ships standard question templates and loads a copy into an activity', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = activityUser();
    foreach (['View:AgendaItem', 'ViewAny:AgendaItem', 'Update:AgendaItem', 'ManageAllOrganisations:AgendaItem'] as $permission) {
        $admin->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $item = makeActivity();
    $food = QuestionTemplate::where('name', 'Eten (BBQ, diner)')->sole();
    $this->actingAs($admin);

    expect(QuestionTemplate::pluck('name')->sort()->values()->all())->toBe(['Eten (BBQ, diner)', 'Helpen', 'Iemand meenemen']);

    Livewire::test(EditAgendaItem::class, ['record' => $item->slug])
        ->set('data.question_template', (string) $food->id)
        ->set('data.question_template', (string) $food->id)
        ->call('save')
        ->assertHasNoFormErrors();

    $questions = $item->fresh()->questions();
    expect(array_column($questions, 'label'))->toBe(['Wat eet je?', 'Allergieën of andere dieetwensen', 'Wat eet je?', 'Allergieën of andere dieetwensen'])
        ->and(array_column($questions, 'show_at_check_in'))->toBe([true, true, true, true])
        // Each copy gets its own ids, so answers never collide.
        ->and(array_unique(array_column($questions, 'id')))->toHaveCount(4)
        ->and(array_column($questions, 'id'))->not->toContain('diet');
});

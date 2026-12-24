<?php

use App\Enums\AttendanceCapacity;
use App\Enums\MembershipStatus;
use App\Filament\Pages\CheckMemberCard;
use App\Filament\Resources\GeneralMeetings\Pages\EditGeneralMeeting;
use App\Filament\Resources\GeneralMeetings\Pages\ViewGeneralMeeting;
use App\Filament\Resources\GeneralMeetings\RelationManagers\AdvanceVotesRelationManager;
use App\Filament\Resources\GeneralMeetings\RelationManagers\AttendancesRelationManager;
use App\Filament\Resources\GeneralMeetings\RelationManagers\ProxiesRelationManager;
use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Models\GeneralMeeting;
use App\Models\Membership;
use App\Models\MemberType;
use App\Models\User;
use App\Services\GeneralMeetingService;
use App\Services\MemberCardService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Mail::fake();
    Storage::fake('hetzner');
    Storage::disk('hetzner')->buildTemporaryUrlsUsing(fn (string $path) => "https://files.test/{$path}?signed");
    $this->withoutMiddleware([ValidateKeycloakToken::class, EnsureUserAcceptedPrivacyPolicy::class]);
    $this->type = MemberType::create(['name' => 'Gewoon lid', 'has_voting_rights' => true]);
    $this->meeting = GeneralMeeting::create(['title' => 'ALV december', 'starts_at' => now()->addHour()]);
});

function meetingUser(array $permissions = []): User
{
    $id = Str::random(8);
    $user = User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}", 'activated_at' => now()]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user;
}

function meetingMember(bool $votes = true): User
{
    $user = meetingUser();
    Membership::create([
        'user_id' => $user->id,
        'member_type_id' => MemberType::where('name', 'Gewoon lid')->value('id'),
        'status' => MembershipStatus::ACTIVE,
        'has_voting_rights' => $votes,
        'joined_at' => '2026-09-01',
    ]);

    return $user;
}

function boardUser(): User
{
    return meetingUser(['ViewAny:GeneralMeeting', 'View:GeneralMeeting', 'Create:GeneralMeeting', 'Update:GeneralMeeting', 'View:CheckMemberCard']);
}

function scanAt(GeneralMeeting $meeting, User $user): array
{
    return app(GeneralMeetingService::class)->scan($meeting, app(MemberCardService::class)->payload($user));
}

it('records arriving, leaving and coming back with the times', function () {
    $member = meetingMember();

    $this->travelTo(now()->setTime(19, 30));
    expect(scanAt($this->meeting, $member)['result'])->toBe('arrived');

    // The scanner reads the same pass again a few seconds later.
    $this->travel(5)->seconds();
    expect(scanAt($this->meeting, $member)['result'])->toBe('already_arrived');

    $this->travelTo(now()->setTime(21, 15));
    expect(scanAt($this->meeting, $member)['result'])->toBe('left');

    $this->travelTo(now()->setTime(21, 40));
    $back = scanAt($this->meeting, $member);

    expect($back['result'])->toBe('arrived')
        ->and($back['tally']['present'])->toBe(1);

    $stretches = $this->meeting->attendances()->orderBy('arrived_at')->get();

    expect($stretches)->toHaveCount(2)
        ->and($stretches[0]->arrived_at->format('H:i'))->toBe('19:30')
        ->and($stretches[0]->left_at->format('H:i'))->toBe('21:15')
        ->and($stretches[1]->left_at)->toBeNull()
        ->and($stretches[0]->has_voting_rights)->toBeTrue();
});

it('turns suspended members away (statutes art. 15.1)', function () {
    $member = meetingMember();
    $member->memberships()->update(['status' => MembershipStatus::SUSPENDED]);
    $member->forceFill(['pass_secret' => base64_encode(random_bytes(20))])->save();

    expect(scanAt($this->meeting, $member->fresh())['result'])->toBe('suspended')
        ->and($this->meeting->attendances()->count())->toBe(0);
});

it('allows two proxies per member by default (statutes art. 15.4)', function () {
    $service = app(GeneralMeetingService::class);
    $holder = meetingMember();
    $meeting = GeneralMeeting::create(['title' => 'ALV', 'starts_at' => now()]);

    expect($meeting->max_proxies_per_member)->toBe(2);

    $meeting->proxies()->create(['grantor_id' => meetingMember()->id, 'proxy_id' => $holder->id]);
    expect($service->proxyProblem($meeting, meetingMember(), $holder))->toBeNull();

    $meeting->proxies()->create(['grantor_id' => meetingMember()->id, 'proxy_id' => $holder->id]);
    expect($service->proxyProblem($meeting, meetingMember(), $holder))->toContain('the most allowed');
});

it('only records members', function () {
    $resident = meetingUser();
    $resident->forceFill(['pass_secret' => base64_encode(random_bytes(20))])->save();

    expect(scanAt($this->meeting, $resident)['result'])->toBe('not_member')
        ->and($this->meeting->attendances()->count())->toBe(0);
});

it('counts proxy votes only while the holder is in and the giver is not', function () {
    [$holder, $giver, $nonVoter] = [meetingMember(), meetingMember(), meetingMember(votes: false)];
    $this->meeting->proxies()->create(['grantor_id' => $giver->id, 'proxy_id' => $holder->id]);

    expect($this->meeting->tally()['votes'])->toBe(0);

    $scan = scanAt($this->meeting, $holder);
    scanAt($this->meeting, $nonVoter);

    expect($scan['proxies_for'])->toBe([$giver->name])
        ->and($this->meeting->tally())->toBe(['present' => 2, 'others' => 0, 'voters' => 1, 'proxy_votes' => 1, 'advance_votes' => 0, 'advance_present' => 0, 'votes' => 2]);

    // The giver turns up after all and votes themselves.
    scanAt($this->meeting, $giver);

    expect($this->meeting->tally())->toBe(['present' => 3, 'others' => 0, 'voters' => 2, 'proxy_votes' => 0, 'advance_votes' => 0, 'advance_present' => 0, 'votes' => 2]);
});

it('checks proxies against the rules', function () {
    $service = app(GeneralMeetingService::class);
    [$a, $b, $c] = [meetingMember(), meetingMember(), meetingMember()];
    $this->meeting->update(['max_proxies_per_member' => 1]);
    $this->meeting->proxies()->create(['grantor_id' => $a->id, 'proxy_id' => $b->id]);

    expect($service->proxyProblem($this->meeting, $c, $c))->toContain('own proxy')
        ->and($service->proxyProblem($this->meeting, $a, $c))->toContain('already gave')
        ->and($service->proxyProblem($this->meeting, $c, $b))->toContain('the most allowed')
        ->and($service->proxyProblem($this->meeting, $c, $a))->toContain('gave a proxy themselves')
        ->and($service->proxyProblem($this->meeting, $c, meetingMember(votes: false)))->toContain('no voting rights');

    $this->actingAs(boardUser());
    Livewire::test(ProxiesRelationManager::class, ['ownerRecord' => $this->meeting, 'pageClass' => ViewGeneralMeeting::class])
        ->callTableAction('create', data: ['grantor_id' => $c->id, 'proxy_id' => $b->id])
        ->assertHasTableActionErrors(['proxy_id']);
});

it('scans at the meeting from the scanner page, for the board only', function () {
    $member = meetingMember();
    $code = app(MemberCardService::class)->payload($member);

    $this->actingAs(meetingUser(['View:CheckMemberCard']));
    Livewire::withQueryParams(['meeting' => $this->meeting->id])
        ->test(CheckMemberCard::class)
        ->assertSet('meetingId', null)
        ->assertDontSee('ALV december');

    $this->actingAs(boardUser());
    Livewire::withQueryParams(['meeting' => $this->meeting->id])
        ->test(CheckMemberCard::class)
        ->assertSet('meetingId', $this->meeting->id)
        ->set('code', $code)
        ->call('check')
        ->assertSee('Arrived at')
        ->assertSee('In the room: 1');

    expect($this->meeting->attendances()->where('user_id', $member->id)->exists())->toBeTrue();
});

it('scans through the API for the board', function () {
    $member = meetingMember();
    $code = app(MemberCardService::class)->payload($member);

    $this->actingAs(meetingUser(['View:CheckMemberCard']))
        ->postJson("/api/v1/general-meetings/{$this->meeting->id}/scan", ['code' => $code])
        ->assertForbidden();

    $this->actingAs(boardUser())
        ->postJson("/api/v1/general-meetings/{$this->meeting->id}/scan", ['code' => $code])
        ->assertOk()
        ->assertJsonPath('data.result', 'arrived')
        ->assertJsonPath('data.tally.votes', 1);
});

it('gives members the minutes, and nobody else', function () {
    Storage::disk('hetzner')->put('general-meeting-minutes/x.pdf', '%PDF');
    $this->meeting->update(['minutes_path' => 'general-meeting-minutes/x.pdf', 'minutes_name' => 'notulen.pdf']);
    $member = meetingMember();
    scanAt($this->meeting, $member);

    $this->actingAs($member)
        ->getJson('/api/v1/general-meetings')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'ALV december')
        ->assertJsonPath('data.0.attended', true)
        ->assertJsonPath('data.0.minutes_url', 'https://files.test/general-meeting-minutes/x.pdf?signed');

    $this->actingAs(meetingUser())->getJson('/api/v1/general-meetings')->assertForbidden();
});

it('uploads minutes and removes the old file when replaced', function () {
    $this->actingAs(boardUser());

    Livewire::test(EditGeneralMeeting::class, ['record' => $this->meeting->getRouteKey()])
        ->fillForm(['minutes_path' => [UploadedFile::fake()->create('notulen.pdf', 100, 'application/pdf')]])
        ->call('save')
        ->assertHasNoFormErrors();

    $first = $this->meeting->fresh()->minutes_path;

    expect($first)->not->toBeNull()
        ->and($this->meeting->fresh()->minutes_name)->toBe('notulen.pdf');
    Storage::disk('hetzner')->assertExists($first);

    Livewire::test(EditGeneralMeeting::class, ['record' => $this->meeting->getRouteKey()])
        ->fillForm(['minutes_path' => [UploadedFile::fake()->create('notulen-v2.pdf', 100, 'application/pdf')]])
        ->call('save')
        ->assertHasNoFormErrors();

    Storage::disk('hetzner')->assertMissing($first);
});

it('ends the meeting for everyone still in', function () {
    scanAt($this->meeting, meetingMember());
    scanAt($this->meeting, meetingMember());

    $this->actingAs(boardUser());
    Livewire::test(ViewGeneralMeeting::class, ['record' => $this->meeting->getRouteKey()])
        ->callAction('close');

    expect($this->meeting->attendances()->whereNull('left_at')->count())->toBe(0);
});

it('lets a suspended member in for their appeal, without a vote (art. 6.8)', function () {
    $member = meetingMember();
    $member->memberships()->update(['status' => MembershipStatus::SUSPENDED]);
    $member->forceFill(['pass_secret' => base64_encode(random_bytes(20))])->save();
    $member = $member->fresh();

    expect(scanAt($this->meeting, $member)['result'])->toBe('suspended');

    $this->meeting->appeals()->attach($member);
    $scan = scanAt($this->meeting, $member);

    expect($scan['result'])->toBe('arrived')
        ->and($scan['capacity'])->toBe('appeal')
        ->and($scan['has_voting_rights'])->toBeFalse()
        ->and($this->meeting->tally())->toMatchArray(['present' => 0, 'others' => 1, 'votes' => 0])
        ->and($this->meeting->attendances()->first()->capacity)->toBe(AttendanceCapacity::APPEAL);

    // Nor can they hold or give a proxy.
    expect(app(GeneralMeetingService::class)->proxyProblem($this->meeting, meetingMember(), $member))->toContain('no voting rights');
});

it('adds non-members by hand, who never vote (art. 15.1/15.2)', function () {
    $this->actingAs(boardUser());
    $advisor = meetingUser();

    Livewire::test(AttendancesRelationManager::class, ['ownerRecord' => $this->meeting, 'pageClass' => ViewGeneralMeeting::class])
        ->callTableAction('addOther', data: ['capacity' => 'advisory_council', 'user_id' => $advisor->id])
        ->assertHasNoTableActionErrors()
        ->callTableAction('addOther', data: ['capacity' => 'guest', 'guest_name' => 'Notaris De Vries'])
        ->assertHasNoTableActionErrors()
        ->callTableAction('addOther', data: ['capacity' => 'guest'])
        ->assertHasTableActionErrors();

    expect($this->meeting->attendances()->where('capacity', AttendanceCapacity::GUEST)->value('guest_name'))->toBe('Notaris De Vries')
        ->and($this->meeting->tally())->toMatchArray(['present' => 0, 'others' => 2, 'votes' => 0]);
});

it('keeps the written proxy with it', function () {
    [$giver, $holder] = [meetingMember(), meetingMember()];
    $this->actingAs(boardUser());

    Livewire::test(ProxiesRelationManager::class, ['ownerRecord' => $this->meeting, 'pageClass' => ViewGeneralMeeting::class])
        ->callTableAction('create', data: [
            'grantor_id' => $giver->id,
            'proxy_id' => $holder->id,
            'document_path' => [UploadedFile::fake()->create('machtiging.pdf', 50, 'application/pdf')],
        ])
        ->assertHasNoTableActionErrors();

    $proxy = $this->meeting->proxies()->first();

    expect($proxy->document_name)->toBe('machtiging.pdf')
        ->and($proxy->documentUrl('document_path'))->toStartWith('https://files.test/general-meeting-documents/');

    $path = $proxy->document_path;
    $proxy->delete();
    Storage::disk('hetzner')->assertMissing($path);
});

it('counts votes sent in advance by mail, within the rules (art. 15.6)', function () {
    $service = app(GeneralMeetingService::class);
    $this->meeting->update(['starts_at' => now()->addDays(10)]);
    [$voter, $other] = [meetingMember(), meetingMember()];

    expect($service->advanceVoteProblem($this->meeting, $voter, now()))->toContain('isn\'t open');

    $this->meeting->update(['advance_voting_open' => true, 'advance_voting_email' => 'stemmen@example.com']);

    expect($service->advanceVoteProblem($this->meeting, $voter, now()->addDays(10)->subDays(31)))->toContain('too early')
        ->and($service->advanceVoteProblem($this->meeting, $voter, now()->addDays(11)))->toContain('after the meeting')
        ->and($service->advanceVoteProblem($this->meeting, $voter, now()))->toBeNull();

    $this->actingAs(boardUser());
    Livewire::test(AdvanceVotesRelationManager::class, ['ownerRecord' => $this->meeting, 'pageClass' => ViewGeneralMeeting::class])
        ->callTableAction('create', data: ['user_id' => $voter->id, 'received_at' => now()->format('Y-m-d H:i')])
        ->assertHasNoTableActionErrors()
        ->callTableAction('create', data: ['user_id' => $voter->id, 'received_at' => now()->format('Y-m-d H:i')])
        ->assertHasTableActionErrors(['user_id']);

    expect($this->meeting->tally())->toMatchArray(['advance_votes' => 1, 'votes' => 1])
        // No proxy on top of it, or the vote counts twice.
        ->and($service->proxyProblem($this->meeting, $voter, $other))->toContain('voted in advance');

    // They turn up after all: the mailed votes stand (art. 15.6), and
    // they're still one vote, not two.
    $scan = scanAt($this->meeting, $voter);

    expect($scan['voted_in_advance'])->toBeTrue()
        ->and($this->meeting->tally())->toMatchArray(['advance_votes' => 1, 'advance_present' => 1, 'voters' => 1, 'votes' => 1]);

    // Someone else in the room adds a vote of their own.
    scanAt($this->meeting, $other);

    expect($this->meeting->tally())->toMatchArray(['voters' => 2, 'advance_votes' => 1, 'votes' => 2]);
});

it('puts a suspended member\'s appeal on the agenda from the form', function () {
    $member = meetingMember();
    $member->memberships()->update(['status' => MembershipStatus::SUSPENDED]);
    $this->actingAs(boardUser());

    Livewire::test(EditGeneralMeeting::class, ['record' => $this->meeting->getRouteKey()])
        ->fillForm(['appeals' => [$member->id], 'advance_voting_open' => true, 'advance_voting_email' => 'stemmen@example.com'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->meeting->appeals()->pluck('users.id')->all())->toBe([$member->id])
        ->and($this->meeting->fresh()->advance_voting_open)->toBeTrue();

    Livewire::test(ViewGeneralMeeting::class, ['record' => $this->meeting->getRouteKey()])
        ->assertSee('stemmen@example.com')
        ->assertSee($member->name);
});

it('shows the overview and the lists as tabs at the top', function () {
    $this->meeting->update(['advance_voting_open' => true]);
    $this->actingAs(boardUser());

    Livewire::test(ViewGeneralMeeting::class, ['record' => $this->meeting->getRouteKey()])
        ->assertSeeInOrder(['Overview', 'Attendance', 'Proxies', 'Votes in advance']);
});

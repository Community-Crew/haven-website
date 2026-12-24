<?php

use App\Enums\AgendaItemType;
use App\Enums\AttendanceCapacity;
use App\Enums\BallotMethod;
use App\Enums\BallotOutcome;
use App\Enums\MembershipStatus;
use App\Enums\VoteChoice;
use App\Filament\Resources\GeneralMeetings\Pages\EditGeneralMeeting;
use App\Filament\Resources\GeneralMeetings\Pages\ViewGeneralMeeting;
use App\Filament\Resources\GeneralMeetings\RelationManagers\AdvanceVotesRelationManager;
use App\Filament\Resources\GeneralMeetings\RelationManagers\AgendaItemsRelationManager;
use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Models\GeneralMeeting;
use App\Models\GeneralMeetingAgendaItem;
use App\Models\Membership;
use App\Models\MemberType;
use App\Models\User;
use App\Services\GeneralMeetingService;
use App\Services\GeneralMeetingVotingService;
use App\Services\MemberCardService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Mail::fake();
    Storage::fake('hetzner');
    $this->withoutMiddleware([ValidateKeycloakToken::class, EnsureUserAcceptedPrivacyPolicy::class]);
    $this->type = MemberType::create(['name' => 'Gewoon lid', 'has_voting_rights' => true]);
    $this->meeting = GeneralMeeting::create(['title' => 'ALV', 'starts_at' => now()->addDays(10), 'advance_voting_open' => true, 'advance_voting_email' => 'alv@example.com']);
    $this->voting = app(GeneralMeetingVotingService::class);
});

function voter(bool $present = true): User
{
    $id = Str::random(8);
    $user = User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}", 'activated_at' => now()]);
    Membership::create([
        'user_id' => $user->id,
        'member_type_id' => MemberType::where('name', 'Gewoon lid')->value('id'),
        'status' => MembershipStatus::ACTIVE,
        'has_voting_rights' => true,
        'joined_at' => '2026-09-01',
    ]);

    if ($present) {
        test()->meeting->attendances()->create(['user_id' => $user->id, 'capacity' => AttendanceCapacity::MEMBER, 'arrived_at' => now(), 'has_voting_rights' => true]);
    }

    return $user;
}

function voters(int $count): array
{
    return array_map(fn () => voter(), range(1, $count));
}

function item(AgendaItemType $type = AgendaItemType::PROPOSAL, array $candidates = [], array $attributes = []): GeneralMeetingAgendaItem
{
    $item = test()->meeting->agendaItems()->create(['title' => Str::headline($type->value), 'type' => $type, ...$attributes]);

    foreach ($candidates as $position => $name) {
        $item->candidates()->create(['name' => $name, 'position' => $position]);
    }

    return $item;
}

/**
 * Votes by mail on $item: one member per choice ('for', 'against',
 * 'blank' or a candidate name).
 */
function mailVotes(GeneralMeetingAgendaItem $item, array $choices): void
{
    foreach ($choices as $choice) {
        $vote = test()->meeting->advanceVotes()->create(['user_id' => voter(present: false)->id, 'received_at' => now()]);
        $candidate = $item->candidates()->where('name', $choice)->first();
        $vote->choices()->create([
            'agenda_item_id' => $item->id,
            'choice' => $candidate ? null : VoteChoice::from($choice),
            'candidate_id' => $candidate?->id,
        ]);
    }
}

function candidateId(GeneralMeetingAgendaItem $item, string $name): int
{
    return $item->candidates()->where('name', $name)->value('id');
}

function votingBoard(): User
{
    $id = Str::random(8);
    $user = User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}", 'activated_at' => now()]);

    foreach (['ViewAny:GeneralMeeting', 'View:GeneralMeeting', 'Update:GeneralMeeting'] as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user;
}

it('decides a proposal by majority of the votes cast, mail included (art. 17.3, 17.4, 17.6)', function () {
    voters(6);
    $item = item();
    mailVotes($item, ['for', 'for', 'against']);

    $ballot = $this->voting->open($item, BallotMethod::ORAL);
    expect($ballot->eligible_votes)->toBe(9);

    // 3 + 2 for, 1 + 2 against: 5 of 8 cast; the blank doesn't count.
    $this->voting->record($ballot, ['for' => 3, 'against' => 2, 'blank' => 1]);

    expect($ballot->fresh()->outcome)->toBe(BallotOutcome::ADOPTED)
        ->and($this->voting->summary($ballot->fresh()))->toBe('Adopted: 5 for, 3 against, 1 blank, 3 by mail');

    // A revote (art. 17.2) counts the mail again; a tie rejects.
    $revote = $this->voting->open($item->fresh(), BallotMethod::PAPER);
    $this->voting->record($revote, ['for' => 2, 'against' => 3]);

    expect($revote->round)->toBe(2)
        ->and($revote->fresh()->outcome)->toBe(BallotOutcome::REJECTED);
});

it('refuses more votes in the room than people who can cast them there', function () {
    voters(3);
    $item = item();
    mailVotes($item, ['for']);
    $ballot = $this->voting->open($item, BallotMethod::ORAL);

    expect(fn () => $this->voting->record($ballot, ['for' => 3, 'against' => 1]))->toThrow(InvalidArgumentException::class, 'only 3 could be cast there');
});

it('needs two thirds, with two thirds present, for a statute change (art. 19.3)', function () {
    voters(5);
    voter(present: false);
    voter(present: false);
    voter(present: false);
    $item = item(AgendaItemType::STATUTE_AMENDMENT);

    // 5 of 8 members present: under two thirds.
    $ballot = $this->voting->open($item, BallotMethod::ORAL);
    $this->voting->record($ballot, ['for' => 5]);
    expect($ballot->fresh()->outcome)->toBe(BallotOutcome::NO_QUORUM);

    // The second meeting decides however many come; 3 of 5 isn't 2/3.
    $item->update(['is_second_meeting' => true]);
    $second = $this->voting->open($item->fresh(), BallotMethod::ORAL);
    $this->voting->record($second, ['for' => 3, 'against' => 2]);
    expect($second->fresh()->outcome)->toBe(BallotOutcome::REJECTED);

    $third = $this->voting->open($item->fresh(), BallotMethod::ORAL);
    $this->voting->record($third, ['for' => 4, 'against' => 1]);
    expect($third->fresh()->outcome)->toBe(BallotOutcome::ADOPTED);
});

it('runs an election to a majority, dropping the fewest after the second vote (art. 17.5)', function () {
    voters(10);
    $item = item(AgendaItemType::ELECTION, ['Ans', 'Bob', 'Cor', 'Dirk']);
    [$ans, $bob, $cor, $dirk] = array_map(fn ($name) => candidateId($item, $name), ['Ans', 'Bob', 'Cor', 'Dirk']);
    mailVotes($item, ['Dirk']);

    // First vote: nobody over half (11 cast).
    $first = $this->voting->open($item, BallotMethod::PAPER);
    $this->voting->record($first, ['candidates' => [$ans => 4, $bob => 3, $cor => 2, $dirk => 1]]);
    expect($first->fresh()->outcome)->toBe(BallotOutcome::NEXT_ROUND);

    // Second vote between all four again; then the fewest (Dirk) drops.
    $second = $this->voting->open($item->fresh(), BallotMethod::PAPER);
    expect($second->candidate_ids)->toBe([$ans, $bob, $cor, $dirk]);
    // Dirk: none in the room, one by mail - the fewest.
    $this->voting->record($second, ['candidates' => [$ans => 4, $bob => 3, $cor => 2, $dirk => 0]]);
    expect($second->fresh()->eliminated_candidate_id)->toBe($dirk);

    // Dirk's mailed vote no longer counts once he's out.
    $third = $this->voting->open($item->fresh(), BallotMethod::PAPER);
    expect($third->candidate_ids)->toBe([$ans, $bob, $cor]);
    $this->voting->record($third, ['candidates' => [$ans => 5, $bob => 3, $cor => 2]]);
    expect($third->fresh()->outcome)->toBe(BallotOutcome::NEXT_ROUND)
        ->and($third->fresh()->eliminated_candidate_id)->toBe($cor);

    $fourth = $this->voting->open($item->fresh(), BallotMethod::PAPER);
    $this->voting->record($fourth, ['candidates' => [$ans => 6, $bob => 4]]);

    expect($fourth->fresh()->outcome)->toBe(BallotOutcome::ELECTED)
        ->and($fourth->fresh()->electedCandidate->name)->toBe('Ans')
        ->and(fn () => $this->voting->open($item->fresh(), BallotMethod::PAPER))->toThrow(InvalidArgumentException::class, 'already elected');
});

it('lets lot settle ties in an election (art. 17.5)', function () {
    voters(6);
    $item = item(AgendaItemType::ELECTION, ['Ans', 'Bob', 'Cor']);
    [$ans, $bob, $cor] = array_map(fn ($name) => candidateId($item, $name), ['Ans', 'Bob', 'Cor']);

    $this->voting->record($this->voting->open($item, BallotMethod::PAPER), ['candidates' => [$ans => 2, $bob => 2, $cor => 2]]);

    // Second vote: Bob and Cor tie for the fewest - lot drops one.
    $second = $this->voting->open($item->fresh(), BallotMethod::PAPER);
    $this->voting->record($second, ['candidates' => [$ans => 2, $bob => 2, $cor => 2]]);
    expect($second->fresh()->outcome)->toBe(BallotOutcome::LOT_NEEDED)
        ->and(fn () => $this->voting->open($item->fresh(), BallotMethod::PAPER))->toThrow(InvalidArgumentException::class, 'lots first');

    $this->voting->recordLot($second->fresh(), $item->candidates()->find($cor));
    expect($second->fresh()->outcome)->toBe(BallotOutcome::NEXT_ROUND);

    // The last two tie: lot elects.
    $third = $this->voting->open($item->fresh(), BallotMethod::PAPER);
    $this->voting->record($third, ['candidates' => [$ans => 3, $bob => 3]]);
    expect($third->fresh()->outcome)->toBe(BallotOutcome::LOT_NEEDED);

    $this->voting->recordLot($third->fresh(), $item->candidates()->find($bob));
    expect($third->fresh()->electedCandidate->name)->toBe('Bob')
        ->and($third->fresh()->decided_by_lot)->toBeTrue();
});

it('records a roll call per member and per proxy, without the ones who mailed', function () {
    [$anna, $bram] = voters(2);
    $absent = voter(present: false);
    $this->meeting->proxies()->create(['grantor_id' => $absent->id, 'proxy_id' => $bram->id]);
    $item = item();
    mailVotes($item, ['against']);

    $ballot = $this->voting->open($item, BallotMethod::ROLL_CALL);
    $slots = collect($this->voting->rollCallSlots($ballot))->pluck('key')->sort()->values()->all();

    expect($slots)->toBe(collect([(string) $anna->id, (string) $bram->id, "{$bram->id}:{$absent->id}"])->sort()->values()->all());

    $this->voting->recordRollCall($ballot, [(string) $anna->id => 'for', (string) $bram->id => 'for', "{$bram->id}:{$absent->id}" => 'against']);

    // 2 for, 1 against by proxy and 1 by mail: a tie rejects.
    expect($ballot->fresh()->outcome)->toBe(BallotOutcome::REJECTED)
        ->and($this->voting->totals($ballot->fresh()))->toMatchArray(['for' => 2, 'against' => 2])
        ->and($ballot->votes()->where('on_behalf_of_id', $absent->id)->value('choice'))->toBe(VoteChoice::AGAINST)
        ->and(fn () => $this->voting->recordRollCall($this->voting->open($item->fresh(), BallotMethod::ROLL_CALL), ['999' => 'for']))->toThrow(InvalidArgumentException::class);
});

it('votes from the agenda tab: open, record, by the board', function () {
    voters(3);
    $item = item();
    $this->actingAs(votingBoard());

    Livewire::test(AgendaItemsRelationManager::class, ['ownerRecord' => $this->meeting, 'pageClass' => ViewGeneralMeeting::class])
        ->callTableAction('openVote', $item, data: ['method' => BallotMethod::ORAL->value])
        ->assertHasNoTableActionErrors()
        ->callTableAction('recordResult', $item, data: ['for' => 2, 'against' => 1, 'blank' => 0, 'invalid' => 0])
        ->assertHasNoTableActionErrors()
        ->assertSee('Adopted: 2 for, 1 against');

    expect($item->lastBallot()->outcome)->toBe(BallotOutcome::ADOPTED);
});

it('records what a mail says per agenda item', function () {
    $proposal = item();
    $election = item(AgendaItemType::ELECTION, ['Ans', 'Bob']);
    $member = voter(present: false);
    $this->actingAs(votingBoard());

    Livewire::test(AdvanceVotesRelationManager::class, ['ownerRecord' => $this->meeting, 'pageClass' => ViewGeneralMeeting::class])
        ->callTableAction('create', data: [
            'user_id' => $member->id,
            'received_at' => now()->format('Y-m-d H:i'),
            "choice_{$proposal->id}" => 'against',
            "choice_{$election->id}" => 'candidate:'.candidateId($election, 'Bob'),
        ])
        ->assertHasNoTableActionErrors();

    $vote = $this->meeting->advanceVotes()->first();

    expect($vote->choices()->where('agenda_item_id', $proposal->id)->value('choice'))->toBe(VoteChoice::AGAINST)
        ->and($vote->choices()->where('agenda_item_id', $election->id)->value('candidate_id'))->toBe(candidateId($election, 'Bob'));

    // At the door, the scanner says which items not to vote on again.
    $this->meeting->attendances()->delete();
    $scan = app(GeneralMeetingService::class)->scan($this->meeting, app(MemberCardService::class)->payload($member));

    expect($scan['advance_items'])->toBe([$proposal->title, $election->title]);
});

it('shows members the agenda in the app once published, with results', function () {
    voters(2);
    $member = voter();
    $item = item(attributes: ['title' => 'Begroting 2027']);
    $this->voting->record($this->voting->open($item, BallotMethod::ORAL), ['for' => 3]);

    $this->actingAs($member)
        ->getJson("/api/v1/general-meetings/{$this->meeting->id}")
        ->assertOk()
        ->assertJsonPath('data.agenda', [])
        ->assertJsonPath('data.advance_voting.email', 'alv@example.com');

    $this->meeting->update(['agenda_published_at' => now()]);

    $this->actingAs($member)
        ->getJson("/api/v1/general-meetings/{$this->meeting->id}")
        ->assertOk()
        ->assertJsonPath('data.agenda.0.title', 'Begroting 2027')
        ->assertJsonPath('data.agenda.0.result.outcome', 'adopted')
        ->assertJsonPath('data.agenda.0.result.for', 3);

    $this->actingAs($member)->getJson('/api/v1/general-meetings')->assertJsonPath('data.0.has_agenda', true);
});

it('warns before publishing an agenda that misses the notice periods', function () {
    $this->meeting->update(['starts_at' => now()->addDays(3)]);
    item(AgendaItemType::STATUTE_AMENDMENT, attributes: ['title' => 'Nieuwe statuten']);
    $this->actingAs(votingBoard());

    Livewire::test(ViewGeneralMeeting::class, ['record' => $this->meeting->getRouteKey()])
        ->mountAction('publishAgenda')
        ->assertMountedActionModalSee('at least 7 days before (art. 18)')
        ->assertMountedActionModalSee('"Nieuwe statuten" has no document')
        ->callMountedAction();

    expect($this->meeting->fresh()->agenda_published_at)->not->toBeNull();
});

it('adds an election with its candidates from the agenda tab', function () {
    $member = voter();
    $this->actingAs(votingBoard());

    Livewire::test(AgendaItemsRelationManager::class, ['ownerRecord' => $this->meeting, 'pageClass' => ViewGeneralMeeting::class])
        ->callTableAction('create', data: [
            'title' => 'Verkiezing penningmeester',
            'type' => AgendaItemType::ELECTION->value,
            'candidates' => [
                ['user_id' => $member->id, 'name' => $member->name],
                ['user_id' => null, 'name' => 'Externe kandidaat'],
            ],
        ])
        ->assertHasNoTableActionErrors();

    $item = $this->meeting->agendaItems()->first();

    expect($item->type)->toBe(AgendaItemType::ELECTION)
        ->and($item->candidates()->pluck('name')->all())->toBe([$member->name, 'Externe kandidaat']);
});

it('only holds a vote in the app when the meeting opened it (art. 15.5)', function () {
    voters(2);
    $item = item();

    expect(fn () => $this->voting->open($item, BallotMethod::ELECTRONIC))->toThrow(InvalidArgumentException::class, 'art. 15.5');

    $this->meeting->update(['electronic_voting_open' => true]);

    expect($this->voting->open($item->fresh(), BallotMethod::ELECTRONIC)->slots)->toHaveCount(2);
});

it('lets members vote in the app, once per vote and proxy, and adds paper votes', function () {
    $this->meeting->update(['electronic_voting_open' => true]);
    [$anna, $bram, $cees] = voters(3);
    $absent = voter(present: false);
    $this->meeting->proxies()->create(['grantor_id' => $absent->id, 'proxy_id' => $bram->id]);
    $item = item();
    $ballot = $this->voting->open($item, BallotMethod::ELECTRONIC);

    $this->actingAs($bram)
        ->getJson("/api/v1/general-meetings/{$this->meeting->id}")
        ->assertOk()
        ->assertJsonPath('data.open_ballots.0.id', $ballot->id)
        ->assertJsonCount(2, 'data.open_ballots.0.slots')
        ->assertJsonPath('data.open_ballots.0.slots.1.on_behalf_of', $absent->name);

    $this->actingAs($bram)->postJson("/api/v1/general-meeting-ballots/{$ballot->id}/votes", ['slot' => (string) $bram->id, 'choice' => 'for'])
        ->assertOk()
        ->assertJsonPath('data.slots.0.voted', true);
    $this->actingAs($bram)->postJson("/api/v1/general-meeting-ballots/{$ballot->id}/votes", ['slot' => "{$bram->id}:{$absent->id}", 'choice' => 'for'])->assertOk();
    $this->actingAs($anna)->postJson("/api/v1/general-meeting-ballots/{$ballot->id}/votes", ['slot' => (string) $anna->id, 'choice' => 'against'])->assertOk();

    // Not twice, not someone else's vote, not a made-up choice.
    $this->actingAs($anna)->postJson("/api/v1/general-meeting-ballots/{$ballot->id}/votes", ['slot' => (string) $anna->id, 'choice' => 'for'])->assertStatus(422);
    $this->actingAs($anna)->postJson("/api/v1/general-meeting-ballots/{$ballot->id}/votes", ['slot' => (string) $cees->id, 'choice' => 'for'])->assertStatus(422);
    $this->actingAs($cees)->postJson("/api/v1/general-meeting-ballots/{$ballot->id}/votes", ['slot' => (string) $cees->id, 'choice' => 'maybe'])->assertStatus(422);

    // Cees had no phone: one against on paper.
    $this->voting->closeElectronic($ballot, ['against' => 1]);

    expect($this->voting->totals($ballot->fresh()))->toMatchArray(['for' => 2, 'against' => 2])
        ->and($ballot->fresh()->outcome)->toBe(BallotOutcome::REJECTED)
        ->and(fn () => $this->voting->closeElectronic($ballot->fresh()))->toThrow(InvalidArgumentException::class);
});

it('keeps a secret vote in the app apart from who cast it', function () {
    $this->meeting->update(['electronic_voting_open' => true]);
    [$anna] = voters(2);
    $item = item(AgendaItemType::ELECTION, ['Ans', 'Bob']);
    $ballot = $this->voting->open($item, BallotMethod::ELECTRONIC, secret: true);

    $this->voting->cast($ballot, $anna, (string) $anna->id, 'candidate:'.candidateId($item, 'Bob'));

    expect($ballot->participations()->where('voter_id', $anna->id)->exists())->toBeTrue()
        ->and($ballot->votes()->first()->voter_id)->toBeNull()
        ->and($ballot->votes()->first()->candidate_id)->toBe(candidateId($item, 'Bob'));
});

it('lets members take part online and vote, and moves them into the room at the door', function () {
    $this->meeting->update(['electronic_voting_open' => true, 'remote_attendance_open' => true, 'starts_at' => now()->subMinutes(5), 'electronic_stream_url' => 'https://meet.example.com/alv']);
    $member = voter(present: false);

    $this->actingAs($member)
        ->getJson("/api/v1/general-meetings/{$this->meeting->id}")
        ->assertJsonPath('data.electronic_voting.join_online', true)
        ->assertJsonPath('data.electronic_voting.attending', false)
        ->assertJsonPath('data.electronic_voting.stream_url', 'https://meet.example.com/alv');

    $this->actingAs($member)->postJson("/api/v1/general-meetings/{$this->meeting->id}/remote")->assertOk()->assertJsonPath('data.remote', true);

    expect($this->meeting->tally()['present'])->toBe(1);

    $ballot = $this->voting->open(item(), BallotMethod::ELECTRONIC);
    $this->voting->cast($ballot, $member, (string) $member->id, 'for');

    // At the door: in the room from now.
    $scan = app(GeneralMeetingService::class)->scan($this->meeting, app(MemberCardService::class)->payload($member));

    expect($scan['result'])->toBe('arrived')
        ->and($this->meeting->attendances()->whereNull('left_at')->sole()->is_remote)->toBeFalse()
        ->and(app(GeneralMeetingService::class)->leaveRemotely($this->meeting, $member))->toBeFalse();
});

it('refuses taking part online when the meeting did not open it', function () {
    $this->meeting->update(['starts_at' => now()]);
    $member = voter(present: false);

    $this->actingAs($member)->postJson("/api/v1/general-meetings/{$this->meeting->id}/remote")->assertStatus(422);

    // Voting in the app, but in the room only.
    $this->meeting->update(['electronic_voting_open' => true, 'electronic_stream_url' => 'https://meet.example.com/alv']);

    $this->actingAs($member)
        ->getJson("/api/v1/general-meetings/{$this->meeting->id}")
        ->assertJsonPath('data.electronic_voting.online_allowed', false)
        ->assertJsonPath('data.electronic_voting.join_online', false)
        ->assertJsonPath('data.electronic_voting.stream_url', null);
    $this->actingAs($member)->postJson("/api/v1/general-meetings/{$this->meeting->id}/remote")->assertStatus(422);
});

it('adds the online conditions when the board turns taking part online on', function () {
    $this->actingAs(votingBoard());
    $this->meeting->update(['electronic_voting_open' => true, 'electronic_voting_conditions' => GeneralMeeting::DEFAULT_ELECTRONIC_CONDITIONS]);

    Livewire::test(EditGeneralMeeting::class, ['record' => $this->meeting->getRouteKey()])
        ->set('data.remote_attendance_open', true)
        ->assertSet('data.electronic_voting_conditions', GeneralMeeting::DEFAULT_ELECTRONIC_CONDITIONS."\n\n".GeneralMeeting::DEFAULT_REMOTE_CONDITIONS)
        ->set('data.electronic_stream_url', 'https://meet.example.com/alv')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->meeting->fresh()->remote_attendance_open)->toBeTrue();
});

it('opens and closes a vote in the app from the agenda tab', function () {
    $this->meeting->update(['electronic_voting_open' => true]);
    [$anna] = voters(2);
    $item = item();
    $this->actingAs(votingBoard());

    $page = Livewire::test(AgendaItemsRelationManager::class, ['ownerRecord' => $this->meeting, 'pageClass' => ViewGeneralMeeting::class])
        ->callTableAction('openVote', $item, data: ['method' => BallotMethod::ELECTRONIC->value, 'secret' => false])
        ->assertHasNoTableActionErrors();

    $this->voting->cast($item->openBallot(), $anna, (string) $anna->id, 'for');

    $page->callTableAction('closeAppVote', $item, data: ['for' => 0, 'against' => 0, 'blank' => 0, 'invalid' => 0])
        ->assertHasNoTableActionErrors();

    expect($item->lastBallot()->outcome)->toBe(BallotOutcome::ADOPTED)
        ->and($item->lastBallot()->method)->toBe(BallotMethod::ELECTRONIC);
});

it('answers members in their own language', function () {
    $this->meeting->update(['electronic_voting_open' => true]);
    [$anna] = voters(1);
    $ballot = $this->voting->open(item(), BallotMethod::ELECTRONIC);
    $this->voting->cast($ballot, $anna, (string) $anna->id, 'for');

    $anna->forceFill(['locale' => 'nl'])->save();
    $this->actingAs($anna)->postJson("/api/v1/general-meeting-ballots/{$ballot->id}/votes", ['slot' => (string) $anna->id, 'choice' => 'for'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Die stem is al uitgebracht.');

    $anna->forceFill(['locale' => 'en'])->save();
    $this->actingAs($anna->fresh())->postJson("/api/v1/general-meeting-ballots/{$ballot->id}/votes", ['slot' => (string) $anna->id, 'choice' => 'for'])
        ->assertJsonPath('message', 'That vote is in already.');
});

it('shows the general meeting admin in Dutch for an admin who switched to it', function () {
    $board = votingBoard();
    $board->forceFill(['admin_locale' => 'nl'])->save();
    item();

    $this->actingAs($board);
    app()->setLocale('nl');

    Livewire::test(AgendaItemsRelationManager::class, ['ownerRecord' => $this->meeting, 'pageClass' => ViewGeneralMeeting::class])
        ->assertSee('Punt toevoegen')
        ->assertSee('Voorstel (meerderheid)');

    expect($this->voting->summary($this->voting->record($this->voting->open(item(), BallotMethod::ACCLAMATION), [])))->toBe('Aangenomen bij acclamatie');
});

it('has a Dutch translation for every text of the general meetings', function () {
    $nl = json_decode(file_get_contents(lang_path('nl.json')), true);
    $files = [
        ...glob(app_path('Filament/Resources/GeneralMeetings/{,*/}*.php'), GLOB_BRACE),
        app_path('Services/GeneralMeetingService.php'),
        app_path('Services/GeneralMeetingVotingService.php'),
        app_path('Filament/Support/PhotoActions.php'),
        ...array_map(fn ($enum) => app_path("Enums/{$enum}.php"), ['AttendanceCapacity', 'AgendaItemType', 'BallotMethod', 'VoteChoice', 'BallotOutcome']),
        resource_path('views/filament/pages/check-member-card.blade.php'),
        resource_path('views/filament/forms/camera-photo.blade.php'),
    ];

    $missing = [];

    foreach ($files as $file) {
        preg_match_all('/(?:__|trans_choice)\((?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")/', file_get_contents($file), $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $key = stripslashes($match[2] ?? '' ?: $match[1]);
            if (! array_key_exists($key, $nl)) {
                $missing[] = basename($file).': '.$key;
            }
        }
    }

    expect($missing)->toBe([]);
});

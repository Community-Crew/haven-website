<?php

use App\Enums\MembershipStatus;
use App\Filament\Resources\Users\Pages\VerifyMembers;
use App\Filament\Resources\Users\UserResource;
use App\Mail\MembershipStatusChangedMail;
use App\Models\Membership;
use App\Models\MemberType;
use App\Models\User;
use App\Services\MembershipReviewService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Mail::fake();
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->board = verifyTestUser();
    $role = Role::firstOrCreate(['name' => 'Bestuur', 'guard_name' => 'web']);
    $role->givePermissionTo(collect(['ViewAny:User', 'View:User', 'Update:User', 'ViewAny:Membership', 'View:Membership', 'Update:Membership'])
        ->map(fn (string $name) => Permission::findOrCreate($name, 'web')));
    $this->board->assignRole($role);
    $this->actingAs($this->board);

    $this->type = MemberType::create(['name' => 'Gewoon lid', 'has_voting_rights' => true]);
});

function verifyTestUser(array $attributes = []): User
{
    $id = Str::random(8);

    return User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}", ...$attributes]);
}

function readyApplicant(string $name, ?string $acceptedAt = null, array $user = []): Membership
{
    $applicant = verifyTestUser([
        'name' => $name,
        'phone' => '+31612345678',
        'birth_date' => '1999-04-12',
        'activated_at' => now(),
        ...$user,
    ]);

    $membership = Membership::create(['user_id' => $applicant->id, 'status' => MembershipStatus::PENDING]);
    $membership->forceFill(['documents_accepted_at' => $acceptedAt ?? now()])->save();

    return $membership;
}

it('starts with the oldest finished application and approves it in one go', function () {
    $newer = readyApplicant('Newer', now()->toDateTimeString());
    $older = readyApplicant('Older', now()->subDay()->toDateTimeString());

    Livewire::test(VerifyMembers::class)
        ->assertSet('membershipId', $older->id)
        ->assertSee('Older')
        // Only one type fits, so it's preselected.
        ->assertSet('data.member_type_id', $this->type->id)
        ->set('data.id_checked', true)
        ->set('data.access_tag', '04:A1:B2:C3')
        ->callAction('approve')
        ->assertHasNoFormErrors()
        ->assertSet('membershipId', $newer->id)
        ->assertSet('verifiedCount', 1);

    expect($older->fresh())
        ->status->toBe(MembershipStatus::ACTIVE)
        ->member_type_id->toBe($this->type->id)
        ->has_voting_rights->toBeTrue()
        ->identity_verified_by->toBe($this->board->id);
    expect($older->user->fresh()->access_tag_hash)->toBe(User::hashAccessTag('04a1b2c3'));

    Mail::assertSent(MembershipStatusChangedMail::class);
});

it('needs the ID check before approving', function () {
    $membership = readyApplicant('Applicant');

    Livewire::test(VerifyMembers::class)
        ->callAction('approve')
        ->assertHasFormErrors(['id_checked']);

    expect($membership->fresh()->status)->toBe(MembershipStatus::PENDING);
});

it('refuses a tag that belongs to someone else', function () {
    verifyTestUser(['access_tag_hash' => User::hashAccessTag('DEADBEEF')]);
    $membership = readyApplicant('Applicant');

    Livewire::test(VerifyMembers::class)
        ->set('data.id_checked', true)
        ->set('data.access_tag', 'deadbeef')
        ->callAction('approve')
        ->assertHasFormErrors(['access_tag']);

    expect($membership->fresh()->status)->toBe(MembershipStatus::PENDING);
});

it('rejects, skips and lets you pick whoever is at the table', function () {
    $first = readyApplicant('First', now()->subDays(2)->toDateTimeString());
    $second = readyApplicant('Second', now()->subDay()->toDateTimeString());
    $third = readyApplicant('Third', now()->toDateTimeString());

    Livewire::test(VerifyMembers::class)
        ->assertSet('membershipId', $first->id)
        ->callAction('skip')
        ->assertSet('membershipId', $second->id)
        ->callAction('reject')
        ->assertSet('membershipId', $third->id)
        ->call('pick', $first->id)
        ->assertSet('membershipId', $first->id);

    expect($second->fresh()->status)->toBe(MembershipStatus::ENDED);
    expect($first->fresh()->status)->toBe(MembershipStatus::PENDING);
});

it('never puts your own application in front of you', function () {
    $own = Membership::create(['user_id' => $this->board->id, 'status' => MembershipStatus::PENDING]);
    $own->forceFill(['documents_accepted_at' => now()])->save();
    $this->board->update(['phone' => '+31612345678', 'birth_date' => '1990-01-01']);

    Livewire::test(VerifyMembers::class)
        ->assertSet('membershipId', null)
        ->call('pick', $own->id)
        ->assertActionHidden('approve')
        ->assertActionHidden('reject')
        ->assertSee('your own application');
});

it('lists applications still waiting on the applicant, with what is missing', function () {
    $applicant = verifyTestUser(['name' => 'Halfway', 'phone' => '+31612345678']);
    Membership::create(['user_id' => $applicant->id, 'status' => MembershipStatus::PENDING]);

    Livewire::test(VerifyMembers::class)
        ->assertSee('Halfway')
        ->assertSee('birth date, accept statutes &amp; house rules', false);
});

it('stops offering a decision once another board member made it', function () {
    $membership = readyApplicant('Contested');
    $other = verifyTestUser(['name' => 'Other Board']);

    $page = Livewire::test(VerifyMembers::class)->assertSet('membershipId', $membership->id);

    app(MembershipReviewService::class)->approve($membership, $this->type, $other);

    // The next render shows who got there first instead of the buttons.
    $page->set('data.id_checked', true)
        ->assertActionHidden('approve')
        ->assertSee('ID checked by Other Board');

    expect($membership->fresh()->identity_verified_by)->toBe($other->id);
});

it('is only for people who can update memberships', function () {
    $this->actingAs(verifyTestUser());

    $this->get(UserResource::getUrl('verify'))->assertForbidden();
});

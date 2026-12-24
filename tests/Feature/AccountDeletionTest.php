<?php

use App\Enums\MembershipStatus;
use App\Enums\SubletEndReason;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Mail\ResidentMovedOutMail;
use App\Models\Membership;
use App\Models\MemberType;
use App\Models\SentEmail;
use App\Models\Unit;
use App\Models\User;
use App\Services\ResidentOffboardingService;
use App\Services\SubletService;
use Illuminate\Support\Facades\Http;

// Real 'array' mailer, not Mail::fake(): the former-resident mail guard
// runs on MessageSending, which the fake skips.

beforeEach(function () {
    Http::fake([
        '*/protocol/openid-connect/token' => Http::response(['access_token' => 'fake-admin-token']),
        '*' => Http::response(),
    ]);
    $this->withoutMiddleware([ValidateKeycloakToken::class]);

    $this->unit = Unit::create(['building' => 'Castor', 'floor' => '6', 'unit' => '1', 'max_residents' => 1]);
    $this->user = User::factory()->create([
        'name' => 'Lotte Smit', 'email' => 'lotte@example.com', 'keycloak_id' => 'kc-lotte', 'locale' => 'nl',
        'unit_id' => $this->unit->id, 'activated_at' => now()->subYear(),
    ]);
});

function deletionMailsTo(string $email): array
{
    return SentEmail::where('to', $email)->pluck('mailable')->all();
}

it('needs an explicit confirmation', function () {
    $this->actingAs($this->user)->deleteJson('/api/v1/user')->assertUnprocessable();

    expect($this->user->fresh()->moved_out_at)->toBeNull();
});

it('closes the account now and schedules the data for removal', function () {
    // The response and the expectation must fall in the same second.
    $this->freezeTime();

    $this->actingAs($this->user)
        ->deleteJson('/api/v1/user', ['confirm' => true])
        ->assertOk()
        ->assertJsonPath('data.is_former_resident', true)
        ->assertJsonPath('data.anonymizes_at', now()->addDays(ResidentOffboardingService::RETENTION_DAYS)->startOfSecond()->toIso8601String());

    $user = $this->user->fresh();
    expect($user->moved_out_at)->not->toBeNull()
        ->and($user->activated_at)->toBeNull()
        ->and($user->unit_id)->toBeNull()
        ->and($user->anonymized_at)->toBeNull()
        ->and(deletionMailsTo('lotte@example.com'))->toBe([ResidentMovedOutMail::class]);

    $this->actingAs($user)->getJson('/api/v1/reservations/me')->assertForbidden();
});

it('tells them they asked for it, not that they moved out', function () {
    $this->user->update(['moved_out_at' => now()]);
    $mail = new ResidentMovedOutMail($this->user->fresh(), requestedByUser: true);

    // Sending picks the user's language; render() doesn't on its own.
    $html = $mail->locale('nl')->render();

    expect($html)->toContain('Je hebt gevraagd om je Haven-account te verwijderen')
        ->not->toContain('begunstiger')
        ->not->toContain('Volgens onze gegevens woon je niet meer');
});

it('ends memberships that would otherwise keep their data, beneficiary and honorary too', function () {
    foreach (['Erelid' => ['is_honorary' => true], 'Begunstiger' => ['is_beneficiary' => true]] as $name => $flags) {
        $type = MemberType::firstOrCreate(['name' => $name], $flags);
        $type->update($flags);
        $user = User::factory()->create(['email' => strtolower($name).'@example.com', 'keycloak_id' => 'kc-'.$name, 'locale' => 'en', 'activated_at' => now()->subYear()]);
        $membership = Membership::create(['user_id' => $user->id, 'member_type_id' => $type->id, 'status' => MembershipStatus::ACTIVE]);

        $this->actingAs($user)->deleteJson('/api/v1/user', ['confirm' => true])->assertOk();

        expect($membership->fresh()->status)->toBe(MembershipStatus::ENDED)
            ->and($user->fresh()->hasRetainedMembership())->toBeFalse()
            ->and(deletionMailsTo($user->email))->toBe([ResidentMovedOutMail::class]);
    }
});

it('anonymizes them once the retention period is over', function () {
    $this->actingAs($this->user)->deleteJson('/api/v1/user', ['confirm' => true])->assertOk();

    $this->travel(ResidentOffboardingService::RETENTION_DAYS + 1)->days();
    $this->artisan('app:anonymize-former-residents')->assertSuccessful();

    expect($this->user->fresh()->anonymized_at)->not->toBeNull();
});

it('works for someone whose access is paused for a sublet, ending the sublet', function () {
    $subletter = User::factory()->create(['email' => 'subletter-del@example.com', 'keycloak_id' => 'kc-subletter-del', 'locale' => 'en']);
    $sublet = app(SubletService::class)->create($this->user, now(), now()->addMonth());
    app(SubletService::class)->claim($sublet, $subletter);

    $this->actingAs($this->user->fresh())->deleteJson('/api/v1/user', ['confirm' => true])->assertOk();

    expect($sublet->fresh()->end_reason)->toBe(SubletEndReason::RESIDENT_MOVED_OUT)
        ->and($subletter->fresh()->isFormerResident())->toBeTrue();
});

it('ends the sublet when the subletter deletes their account, giving the resident access back', function () {
    $subletter = User::factory()->create(['email' => 'subletter-leaves@example.com', 'keycloak_id' => 'kc-subletter-leaves', 'locale' => 'en']);
    $sublet = app(SubletService::class)->create($this->user, now(), now()->addMonth());
    app(SubletService::class)->claim($sublet, $subletter);

    expect($this->user->fresh()->pausingSublet())->not->toBeNull();

    $this->actingAs($subletter->fresh())->deleteJson('/api/v1/user', ['confirm' => true])->assertOk();

    expect($sublet->fresh()->end_reason)->toBe(SubletEndReason::SUBLETTER_LEFT)
        ->and($this->user->fresh()->pausingSublet())->toBeNull()
        ->and($this->user->fresh()->isFormerResident())->toBeFalse()
        ->and(collect(deletionMailsTo('subletter-leaves@example.com'))->filter(fn ($m) => $m === ResidentMovedOutMail::class))->toHaveCount(1);
});

it('does nothing more for an account that is already anonymized', function () {
    $this->user->update(['moved_out_at' => now()->subMonths(2), 'anonymized_at' => now()->subMonth()]);

    $this->actingAs($this->user->fresh())->deleteJson('/api/v1/user', ['confirm' => true])->assertOk();

    expect(SentEmail::count())->toBe(0);
});

it('sends nothing more when they ask again', function () {
    $this->actingAs($this->user)->deleteJson('/api/v1/user', ['confirm' => true])->assertOk();
    $this->actingAs($this->user->fresh())->deleteJson('/api/v1/user', ['confirm' => true])->assertOk();

    expect(deletionMailsTo('lotte@example.com'))->toBe([ResidentMovedOutMail::class]);
});

it('can be undone by the board before the data is removed', function () {
    $this->actingAs($this->user)->deleteJson('/api/v1/user', ['confirm' => true])->assertOk();

    app(ResidentOffboardingService::class)->undoMoveOut($this->user->fresh());

    expect($this->user->fresh()->isFormerResident())->toBeFalse()
        ->and($this->user->fresh()->unit_id)->toBe($this->unit->id);
});

<?php

use App\Enums\SubletEndReason;
use App\Filament\Resources\Sublets\Pages\ListSublets;
use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Mail\AccountActivatedMail;
use App\Mail\ResidentMovedOutMail;
use App\Models\SentEmail;
use App\Models\Sublet;
use App\Models\Unit;
use App\Models\User;
use App\Services\ResidentOffboardingService;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

// Real 'array' mailer, not Mail::fake(): the former-resident mail guard
// runs on MessageSending, which the fake skips.

beforeEach(function () {
    Http::fake([
        '*/protocol/openid-connect/token' => Http::response(['access_token' => 'fake-admin-token']),
        '*' => Http::response(),
    ]);

    // EnsureUserIsActivated stays on: pausing access is what's tested.
    $this->withoutMiddleware([ValidateKeycloakToken::class, EnsureUserAcceptedPrivacyPolicy::class]);

    $this->unit = Unit::create(['building' => 'Pollux', 'floor' => '4', 'unit' => '2', 'max_residents' => 1]);

    $this->resident = User::factory()->create([
        'name' => 'Noor Bakker', 'email' => 'noor@example.com', 'keycloak_id' => 'kc-noor', 'locale' => 'en',
        'unit_id' => $this->unit->id, 'activated_at' => now()->subYear(), 'phone' => '+31612345678',
    ]);

    $this->subletter = User::factory()->create([
        'name' => 'Sam de Vries', 'email' => 'sam@example.com', 'keycloak_id' => 'kc-sam', 'locale' => 'en',
    ]);

    $this->createSublet = fn (array $dates = []) => $this->actingAs($this->resident)->postJson('/api/v1/user/sublet', [
        'starts_on' => now()->toDateString(),
        'ends_on' => now()->addMonths(3)->toDateString(),
        ...$dates,
    ]);

    $this->claim = fn (string $code, ?User $user = null) => $this->actingAs($user ?? $this->subletter)
        ->postJson('/api/v1/user/activate', ['code' => $code, 'phone' => '0687654321']);
});

function subletMailsTo(string $email): array
{
    return SentEmail::where('to', $email)->pluck('mailable')->all();
}

it('gives a resident a one-time sublet code', function () {
    $response = ($this->createSublet)()->assertCreated();

    expect($response->json('data.code'))->toMatch('/^[0-9A-F]{4}-[0-9A-F]{4}$/')
        ->and($response->json('data.claimed'))->toBeFalse()
        ->and(Sublet::first()->unit_id)->toBe($this->unit->id);
});

it('accepts a sublet code typed the way the app formats it', function () {
    $code = ($this->createSublet)()->json('data.code');

    // ActivateView strips everything but letters/digits, uppercases and
    // re-inserts the dash after four characters: max 9 characters.
    $asTheAppSendsIt = (function (string $value): string {
        $cleaned = substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value)), 0, 8);

        return strlen($cleaned) > 4 ? substr($cleaned, 0, 4).'-'.substr($cleaned, 4) : $cleaned;
    })(strtolower(str_replace('-', ' ', $code)));

    expect($asTheAppSendsIt)->toBe($code);
    ($this->claim)($asTheAppSendsIt)->assertOk();
});

it('only lets residents sublet, once at a time', function () {
    ($this->createSublet)()->assertCreated();
    ($this->createSublet)()->assertUnprocessable();

    $this->actingAs($this->subletter)
        ->postJson('/api/v1/user/sublet', ['starts_on' => now()->toDateString(), 'ends_on' => now()->addMonth()->toDateString()])
        ->assertUnprocessable();
});

it('rejects a sublet that starts in the past or ends before it starts', function () {
    ($this->createSublet)(['starts_on' => now()->subDay()->toDateString()])->assertUnprocessable();
    ($this->createSublet)(['ends_on' => now()->toDateString()])->assertUnprocessable();
});

it('activates the subletter for the unit with the code, and only once', function () {
    $code = ($this->createSublet)()->json('data.code');

    ($this->claim)(strtolower($code))->assertOk();

    $sublet = Sublet::first();
    expect($this->subletter->fresh()->unit_id)->toBe($this->unit->id)
        ->and($this->subletter->fresh()->activated_at)->not->toBeNull()
        ->and($sublet->subletter_id)->toBe($this->subletter->id);

    $other = User::factory()->create(['email' => 'other@example.com', 'keycloak_id' => 'kc-other']);
    ($this->claim)($code, $other)->assertUnprocessable();
});

it('does not let the resident use their own sublet code', function () {
    $code = ($this->createSublet)()->json('data.code');

    // They're activated already, so it's refused either way.
    ($this->claim)($code, $this->resident)->assertStatus(400);
    expect(Sublet::first()->subletter_id)->toBeNull();
});

it('pauses the resident while the sublet runs, and lets the subletter in', function () {
    $code = ($this->createSublet)()->json('data.code');

    // Not claimed yet: nothing changes for the resident.
    $this->actingAs($this->resident)->getJson('/api/v1/reservations/me')->assertOk();

    ($this->claim)($code)->assertOk();

    $this->actingAs($this->resident)->getJson('/api/v1/reservations/me')
        ->assertForbidden()
        ->assertJsonPath('errors', 'ACCOUNT_PAUSED_FOR_SUBLET')
        ->assertJsonPath('paused_until', now()->addMonths(3)->toDateString());

    $this->actingAs($this->subletter->fresh())->getJson('/api/v1/reservations/me')->assertOk();

    $this->actingAs($this->resident->fresh())->getJson('/api/v1/user')
        ->assertJsonPath('data.paused_until', now()->addMonths(3)->toDateString())
        ->assertJsonPath('data.sublet.role', 'resident')
        ->assertJsonPath('data.sublet.subletter_name', 'Sam de Vries');
});

it('keeps the subletter out until the sublet starts', function () {
    $code = ($this->createSublet)(['starts_on' => now()->addWeek()->toDateString()])->json('data.code');
    ($this->claim)($code)->assertOk();

    $this->actingAs($this->subletter->fresh())->getJson('/api/v1/reservations/me')
        ->assertForbidden()
        ->assertJsonPath('errors', 'SUBLET_NOT_STARTED');
    $this->actingAs($this->resident->fresh())->getJson('/api/v1/reservations/me')->assertOk();

    $this->travel(8)->days();

    $this->actingAs($this->subletter->fresh())->getJson('/api/v1/reservations/me')->assertOk();
    $this->actingAs($this->resident->fresh())->getJson('/api/v1/reservations/me')->assertForbidden();
});

it('only shows the code to the resident, until it is used', function () {
    $code = ($this->createSublet)()->json('data.code');

    $this->actingAs($this->resident)->getJson('/api/v1/user')->assertJsonPath('data.sublet.code', $code);

    ($this->claim)($code)->assertOk();

    $this->actingAs($this->resident->fresh())->getJson('/api/v1/user')->assertJsonMissingPath('data.sublet.code');
    $this->actingAs($this->subletter->fresh())->getJson('/api/v1/user')
        ->assertJsonPath('data.sublet.role', 'subletter')
        ->assertJsonMissingPath('data.sublet.code');
});

it('lets the resident end the sublet early, moving the subletter out', function () {
    $code = ($this->createSublet)()->json('data.code');
    ($this->claim)($code)->assertOk();

    // Paused, but ending the sublet must still work.
    $this->actingAs($this->resident->fresh())->deleteJson('/api/v1/user/sublet')->assertOk();

    expect(Sublet::first()->end_reason)->toBe(SubletEndReason::ENDED_BY_RESIDENT)
        ->and($this->subletter->fresh()->moved_out_at)->not->toBeNull()
        ->and($this->subletter->fresh()->unit_id)->toBeNull()
        ->and(subletMailsTo('sam@example.com'))->toContain(ResidentMovedOutMail::class);

    $this->actingAs($this->resident->fresh())->getJson('/api/v1/reservations/me')->assertOk();
    $this->actingAs($this->resident->fresh())->deleteJson('/api/v1/user/sublet')->assertNotFound();
});

it('cancels an unused code when the resident ends it', function () {
    $code = ($this->createSublet)()->json('data.code');

    $this->actingAs($this->resident)->deleteJson('/api/v1/user/sublet')->assertOk();

    ($this->claim)($code)->assertUnprocessable();
});

it('ends a sublet automatically the day after its last day', function () {
    $code = ($this->createSublet)(['ends_on' => now()->addDays(3)->toDateString()])->json('data.code');
    ($this->claim)($code)->assertOk();

    $this->travelTo(now()->addDays(3)->setTime(23, 0));
    $this->artisan('app:end-expired-sublets')->assertSuccessful();
    expect(Sublet::first()->isOpen())->toBeTrue();

    $this->travelTo(now()->addDay()->setTime(0, 5));
    $this->artisan('app:end-expired-sublets')->assertSuccessful();

    expect(Sublet::first()->end_reason)->toBe(SubletEndReason::EXPIRED)
        ->and($this->subletter->fresh()->isFormerResident())->toBeTrue()
        ->and(subletMailsTo('sam@example.com'))->toBe([
            AccountActivatedMail::class,
            ResidentMovedOutMail::class,
        ]);

    // Running again changes nothing and mails nobody.
    $this->artisan('app:end-expired-sublets')->assertSuccessful();
    expect(subletMailsTo('sam@example.com'))->toHaveCount(2);
});

it('ends the sublet when the resident moves out, mailing the subletter once', function () {
    $code = ($this->createSublet)()->json('data.code');
    ($this->claim)($code)->assertOk();

    // A Vestide handover moves out everyone linked to the unit.
    app(ResidentOffboardingService::class)->handOverUnit($this->unit);

    expect(Sublet::first()->end_reason)->toBe(SubletEndReason::RESIDENT_MOVED_OUT)
        ->and($this->subletter->fresh()->isFormerResident())->toBeTrue()
        ->and(collect(subletMailsTo('sam@example.com'))->filter(fn ($m) => $m === ResidentMovedOutMail::class))->toHaveCount(1)
        ->and(collect(subletMailsTo('noor@example.com'))->filter(fn ($m) => $m === ResidentMovedOutMail::class))->toHaveCount(1);
});

it('does not count the subletter against the unit\'s residents', function () {
    $code = ($this->createSublet)()->json('data.code');
    ($this->claim)($code)->assertOk();

    expect($this->unit->users()->count())->toBe(2)
        ->and($this->unit->tenants()->count())->toBe(1);
});

it('lets the board see and end sublets', function () {
    $code = ($this->createSublet)()->json('data.code');
    ($this->claim)($code)->assertOk();

    $admin = User::factory()->create(['email' => 'board@example.com', 'keycloak_id' => 'kc-board']);
    foreach (['ViewAny:User', 'View:User', 'Update:User'] as $name) {
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    }
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    $this->actingAs($admin);

    $sublet = Sublet::first();

    Livewire::test(ListSublets::class)
        ->assertCanSeeTableRecords([$sublet])
        ->callTableAction('end', $sublet);

    expect($sublet->fresh()->end_reason)->toBe(SubletEndReason::ENDED_BY_BOARD)
        ->and($this->subletter->fresh()->isFormerResident())->toBeTrue();
});

it('hides sublets from admins without user permissions', function () {
    $admin = User::factory()->create(['email' => 'nobody@example.com', 'keycloak_id' => 'kc-nobody']);
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    $this->actingAs($admin);

    Livewire::test(ListSublets::class)->assertForbidden();
});

function actingAsSubletBoard(): User
{
    $admin = User::factory()->create(['email' => 'board-'.uniqid().'@example.com', 'keycloak_id' => 'kc-board-'.uniqid()]);
    foreach (['ViewAny:User', 'View:User', 'Update:User'] as $name) {
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    }
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    test()->actingAs($admin);

    return $admin;
}

it('lets the board create a sublet for a resident who agreed', function () {
    $admin = actingAsSubletBoard();

    Livewire::test(ListSublets::class)
        ->callAction('create', [
            'resident_id' => $this->resident->id,
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addMonths(2)->toDateString(),
            'resident_agreed' => true,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $sublet = Sublet::sole();
    expect($sublet->resident_id)->toBe($this->resident->id)
        ->and($sublet->unit_id)->toBe($this->unit->id)
        ->and($sublet->created_by_id)->toBe($admin->id);

    // The subletter activates with it exactly like with a resident's code.
    ($this->claim)($sublet->code)->assertOk();
    expect($sublet->fresh()->subletter_id)->toBe($this->subletter->id);
});

it('makes the board confirm the resident agreed', function () {
    actingAsSubletBoard();

    Livewire::test(ListSublets::class)
        ->callAction('create', [
            'resident_id' => $this->resident->id,
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addMonth()->toDateString(),
            'resident_agreed' => false,
        ])
        ->assertHasActionErrors(['resident_agreed' => 'accepted']);

    expect(Sublet::count())->toBe(0);
});

it('does not let the board create a second sublet for the same resident', function () {
    ($this->createSublet)()->assertCreated();
    actingAsSubletBoard();

    Livewire::test(ListSublets::class)
        ->callAction('create', [
            'resident_id' => $this->resident->id,
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addMonth()->toDateString(),
            'resident_agreed' => true,
        ]);

    expect(Sublet::count())->toBe(1);
});

it('records sublets residents make in the app as their own', function () {
    ($this->createSublet)()->assertCreated();

    expect(Sublet::sole()->created_by_id)->toBeNull();
});

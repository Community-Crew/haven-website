<?php

use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\EnsureUserIsActivated;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Models\AppSetting;
use App\Models\Reservation;
use App\Models\ReservationPolicy;
use App\Models\ReservationPolicyEntry;
use App\Models\Room;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->withoutMiddleware([ValidateKeycloakToken::class, EnsureUserAcceptedPrivacyPolicy::class, EnsureUserIsActivated::class]);
    Carbon::setTestNow(Carbon::parse('2026-11-04 10:00'));

    $this->user = User::factory()->create(['email' => 'contact-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid(), 'activated_at' => now()]);
    $role = Role::create(['name' => 'resident-'.uniqid(), 'keycloak_group_id' => 'kc-'.uniqid()]);
    $this->user->assignRole($role);

    $this->room = Room::create([
        'name' => 'Werkplaats', 'slug' => 'werkplaats-contact', 'description' => 'A room',
        'location' => 'Ground floor', 'status' => 'available',
    ]);

    $policy = ReservationPolicy::create(['role_name' => $role->name, 'max_days_in_advance' => 14]);
    $policy->forceFill(['shield_role_id' => $role->id])->save();
    $policy->rooms()->attach($this->room);
    // Thursday 2026-11-05 (0 = Monday).
    ReservationPolicyEntry::create(['reservation_policy_id' => $policy->id, 'day_of_week' => 3, 'start_time' => '09:00', 'end_time' => '17:00']);

    RateLimiter::clear('reservation-writes:'.$this->user->id);
    $this->actingAs($this->user);
});

afterEach(fn () => Carbon::setTestNow());

function bookWithShareName(Room $room, bool $shareName): TestResponse
{
    return test()->postJson('/api/v1/reservations', [
        'room_id' => $room->id,
        'name' => 'Sessie',
        'start_at' => '2026-11-05 10:00:00',
        'end_at' => '2026-11-05 11:00:00',
        'share_name' => $shareName,
    ]);
}

it('stores the share name choice and shows the name to other residents', function () {
    bookWithShareName($this->room, true)->assertCreated();

    expect(Reservation::sole()->share_user)->toBeTrue();

    $this->getJson("/api/v1/rooms/{$this->room->id}/reservations?date=2026-11-05")
        ->assertOk()
        ->assertJsonPath('data.0.user_name', $this->user->name);
});

it('keeps the name hidden when the resident does not share it', function () {
    bookWithShareName($this->room, false)->assertCreated();

    expect(Reservation::sole()->share_user)->toBeFalse();

    $this->getJson("/api/v1/rooms/{$this->room->id}/reservations?date=2026-11-05")
        ->assertOk()
        ->assertJsonMissingPath('data.0.user_name');
});

it('refuses a reservation from someone without a phone number', function () {
    $this->user->update(['phone' => null]);

    bookWithShareName($this->room, false)
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'phone_required');

    expect(Reservation::count())->toBe(0);
});

it('refuses a reservation from someone whose stored number is made up', function () {
    $this->user->update(['phone' => '+31612345678']);

    bookWithShareName($this->room, false)
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'phone_required');
});

it('accepts real Dutch and international numbers', function (string $number, string $e164) {
    expect(Phone::isReal($number))->toBeTrue()
        ->and(Phone::normalize($number))->toBe($e164);
})->with([
    'Dutch mobile' => ['06 31415926', '+31631415926'],
    'Dutch landline' => ['020 5381947', '+31205381947'],
    'German mobile' => ['+49 151 27384910', '+4915127384910'],
    'British mobile' => ['+44 7911 123456', '+447911123456'],
    'Spanish mobile' => ['+34 612 938 471', '+34612938471'],
    'US number' => ['+1 415 555 2671', '+14155552671'],
    'Chinese mobile' => ['+86 138 0013 8000', '+8613800138000'],
]);

it('rejects numbers that are not a real personal number', function (string $number) {
    expect(Phone::isReal($number))->toBeFalse();
})->with([
    'too short' => ['123'],
    'letters' => ['abc'],
    'straight run' => ['06 12345678'],
    'one digit repeated' => ['06 00000000'],
    'premium rate' => ['0900 1234567'],
    'company VoIP' => ['085 2081947'],
    'foreign number without country code' => ['0151 27384910'],
]);

it('rejects a made-up number when saving contact details', function () {
    $this->patchJson('/api/v1/user/contact-details', ['phone' => '06 12345678'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'invalid_phone');
});

it('saves an international number from the contact details', function () {
    $this->patchJson('/api/v1/user/contact-details', ['phone' => '+49 151 27384910'])
        ->assertOk()
        ->assertJsonPath('data.phone', '+4915127384910');
});

it('asks for verification when it is required and the number is not verified', function () {
    AppSetting::set(AppSetting::PHONE_VERIFICATION_REQUIRED, true);

    bookWithShareName($this->room, false)
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'phone_unverified');

    $this->user->update(['phone_verified_at' => now()]);

    bookWithShareName($this->room, false)->assertCreated();
});

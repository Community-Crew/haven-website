<?php

use App\Console\Commands\AutoRejectMissedCheckouts;
use App\Enums\CheckVerificationStatus;
use App\Mail\ReservationCheckRejectedMail;
use App\Models\Reservation;
use App\Models\ReservationCheck;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    config(['reservations.checks_live_since' => '2026-10-30 12:00']);

    // Well after check-in/out went live, so "a few hours ago" is in scope.
    $this->travelTo(AutoRejectMissedCheckouts::liveSince()->addWeek());

    $this->user = User::factory()->create([
        'email' => 'missed-checkout@example.com',
        'keycloak_id' => 'kc-missed-checkout',
        'locale' => 'nl',
    ]);

    $this->room = Room::create([
        'name' => 'Werkplaats',
        'slug' => 'werkplaats-missed-checkout',
        'description' => 'A room',
        'location' => 'Ground floor',
        'status' => 'available',
    ]);
});

it('auto-rejects a check-out once the grace period has passed with nothing submitted', function () {
    Mail::fake();

    $reservation = Reservation::create([
        'name' => 'Werkplaats sessie',
        'start_at' => now()->subHours(4),
        'end_at' => now()->subHours(2),
        'status' => 'approved',
        'user_id' => $this->user->id,
        'room_id' => $this->room->id,
    ]);

    $this->artisan('app:auto-reject-missed-checkouts');

    $check = ReservationCheck::where('reservation_id', $reservation->id)
        ->where('type', 'check_out')
        ->sole();

    expect($check->verification_status)->toBe(CheckVerificationStatus::REJECTED)
        ->and($check->reviewed_by)->toBeNull()
        ->and($check->rejection_note)->not->toBeNull();

    Mail::assertSent(
        ReservationCheckRejectedMail::class,
        fn (ReservationCheckRejectedMail $mail) => $mail->hasTo($this->user->email)
    );
});

it('leaves a reservation alone while it is still within the grace period', function () {
    $reservation = Reservation::create([
        'name' => 'Werkplaats sessie',
        'start_at' => now()->subHours(2),
        'end_at' => now()->subMinutes(30),
        'status' => 'approved',
        'user_id' => $this->user->id,
        'room_id' => $this->room->id,
    ]);

    $this->artisan('app:auto-reject-missed-checkouts');

    expect(ReservationCheck::where('reservation_id', $reservation->id)->exists())->toBeFalse();
});

it('does not auto-reject a reservation that already has a check-out', function () {
    $reservation = Reservation::create([
        'name' => 'Werkplaats sessie',
        'start_at' => now()->subHours(4),
        'end_at' => now()->subHours(2),
        'status' => 'approved',
        'user_id' => $this->user->id,
        'room_id' => $this->room->id,
    ]);

    ReservationCheck::create([
        'reservation_id' => $reservation->id,
        'type' => 'check_out',
        'user_id' => $this->user->id,
        'occurred_at' => now()->subHours(2),
        'verification_status' => CheckVerificationStatus::PENDING,
    ]);

    $this->artisan('app:auto-reject-missed-checkouts');

    expect(ReservationCheck::where('reservation_id', $reservation->id)->count())->toBe(1);
});

it('ignores reservations that are not approved', function () {
    $reservation = Reservation::create([
        'name' => 'Werkplaats sessie',
        'start_at' => now()->subHours(4),
        'end_at' => now()->subHours(2),
        'status' => 'cancelled',
        'user_id' => $this->user->id,
        'room_id' => $this->room->id,
    ]);

    $this->artisan('app:auto-reject-missed-checkouts');

    expect(ReservationCheck::where('reservation_id', $reservation->id)->exists())->toBeFalse();
});

it('never touches reservations that ended before check-in/out went live', function () {
    Mail::fake();
    $this->travelTo(AutoRejectMissedCheckouts::liveSince()->addHours(3));

    $backlog = Reservation::create([
        'name' => 'Before launch',
        'start_at' => AutoRejectMissedCheckouts::liveSince()->subHours(3),
        'end_at' => AutoRejectMissedCheckouts::liveSince()->subMinute(),
        'status' => 'approved',
        'user_id' => $this->user->id,
        'room_id' => $this->room->id,
    ]);

    $this->artisan('app:auto-reject-missed-checkouts');

    expect(ReservationCheck::where('reservation_id', $backlog->id)->exists())->toBeFalse();
    Mail::assertNothingSent();
});

it('ignores reservations that ended more than a day before the deadline', function () {
    Mail::fake();

    $old = Reservation::create([
        'name' => 'Long ago',
        'start_at' => now()->subDays(3)->subHours(2),
        'end_at' => now()->subDays(3),
        'status' => 'approved',
        'user_id' => $this->user->id,
        'room_id' => $this->room->id,
    ]);

    $this->artisan('app:auto-reject-missed-checkouts');

    expect(ReservationCheck::where('reservation_id', $old->id)->exists())->toBeFalse();
    Mail::assertNothingSent();
});

it('does nothing until the go-live time is configured', function () {
    Mail::fake();
    config(['reservations.checks_live_since' => null]);

    Reservation::create([
        'name' => 'Werkplaats sessie',
        'start_at' => now()->subHours(4),
        'end_at' => now()->subHours(2),
        'status' => 'approved',
        'user_id' => $this->user->id,
        'room_id' => $this->room->id,
    ]);

    $this->artisan('app:auto-reject-missed-checkouts')
        ->expectsOutputToContain('RESERVATION_CHECKS_LIVE_SINCE is not set')
        ->assertSuccessful();

    expect(ReservationCheck::count())->toBe(0);
    Mail::assertNothingSent();
});

it('waits until 08:00 before auto-rejecting a reservation that ended at 24:00', function () {
    Mail::fake();

    $midnight = now()->startOfDay();
    $reservation = Reservation::create([
        'name' => 'Avondsessie',
        'start_at' => $midnight->copy()->subHours(3),
        'end_at' => $midnight,
        'status' => 'approved',
        'user_id' => $this->user->id,
        'room_id' => $this->room->id,
    ]);

    $this->travelTo($midnight->copy()->setTime(7, 30));
    $this->artisan('app:auto-reject-missed-checkouts');
    expect(ReservationCheck::where('reservation_id', $reservation->id)->exists())->toBeFalse();

    $this->travelTo($midnight->copy()->setTime(8, 5));
    $this->artisan('app:auto-reject-missed-checkouts');
    expect(ReservationCheck::where('reservation_id', $reservation->id)->where('type', 'check_out')->sole()->rejection_note)
        ->toContain('08:00');
});

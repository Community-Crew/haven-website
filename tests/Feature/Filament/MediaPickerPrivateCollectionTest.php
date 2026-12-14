<?php

use App\Filament\Resources\Rooms\Schemas\RoomForm;
use App\Filament\Support\MediaCoverPicker;
use App\Filament\Support\MediaGalleryPicker;
use App\Models\Media;
use App\Models\Reservation;
use App\Models\ReservationCheck;
use App\Models\Room;
use App\Models\User;

beforeEach(function () {
    $this->room = Room::create([
        'name' => 'Werkplaats',
        'slug' => 'werkplaats-picker-guard',
        'description' => 'A room',
        'location' => 'Ground floor',
        'status' => 'available',
    ]);

    $resident = User::factory()->create(['email' => 'picker-resident@example.com', 'keycloak_id' => 'kc-picker-resident']);

    $reservation = Reservation::create([
        'name' => 'Werkplaats sessie',
        'start_at' => now(),
        'end_at' => now()->addHours(2),
        'status' => 'approved',
        'user_id' => $resident->id,
        'room_id' => $this->room->id,
    ]);

    $this->check = ReservationCheck::create([
        'reservation_id' => $reservation->id,
        'type' => 'check_in',
        'user_id' => $resident->id,
        'occurred_at' => now(),
        'verification_status' => 'pending',
    ]);

    $this->checkPhoto = Media::create([
        'disk' => 'hetzner',
        'path' => 'media/'.ReservationCheck::PHOTO_COLLECTION.'/resident.webp',
        'collection' => ReservationCheck::PHOTO_COLLECTION,
    ]);
    $this->check->attachToMediaCollection(ReservationCheck::PHOTO_COLLECTION, [$this->checkPhoto->id]);
});

it('never links a resident check photo as a cover, even if its path is submitted', function () {
    MediaCoverPicker::sync($this->room, 'cover', RoomForm::COVER_COLLECTION, ['cover' => $this->checkPhoto->path]);

    expect($this->room->coverMedia(RoomForm::COVER_COLLECTION))->toBeNull()
        ->and($this->check->photos()->pluck('media.id')->all())->toBe([$this->checkPhoto->id]);
});

it('leaves resident check photos out of the cover library search', function () {
    $search = (new ReflectionMethod(MediaCoverPicker::class, 'searchResults'))->invoke(null, 'reservation-check');

    expect($search)->not->toHaveKey($this->checkPhoto->path);
});

it('never links a resident check photo into a gallery', function () {
    $fresh = Media::create([
        'disk' => 'hetzner',
        'path' => 'media/'.Room::CHECKIN_EXAMPLE_COLLECTION.'/fresh.webp',
        'collection' => Room::CHECKIN_EXAMPLE_COLLECTION,
    ]);

    MediaGalleryPicker::sync($this->room, 'photos', Room::CHECKIN_EXAMPLE_COLLECTION, [
        'photos' => [$fresh->path, $this->checkPhoto->path],
    ]);

    expect($this->room->checkinExamplePhotos()->pluck('media.id')->all())->toBe([$fresh->id])
        ->and($this->check->photos()->pluck('media.id')->all())->toBe([$this->checkPhoto->id]);
});

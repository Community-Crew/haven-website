<?php

use App\Filament\Resources\AgendaItems\Schemas\AgendaItemForm;
use App\Filament\Resources\Rooms\Schemas\RoomForm;
use App\Filament\Support\MediaCoverPicker;
use App\Filament\Support\MediaGalleryPicker;
use App\Models\Agenda;
use App\Models\AgendaItem;
use App\Models\Media;
use App\Models\Organisation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    $this->makeRoom = fn (string $slug) => Room::create([
        'name' => "Room {$slug}",
        'slug' => $slug,
        'description' => 'A room',
        'location' => 'Ground floor',
        'status' => 'available',
    ]);

    $this->makeAgendaItem = function (string $title, string $description) {
        $this->agendaUser ??= User::factory()->create(['email' => 'shared-media@example.com', 'keycloak_id' => 'kc-shared-media']);
        $this->organisation ??= Organisation::create(['name' => 'Activity Commission', 'is_commission' => false]);
        $this->agenda ??= Agenda::create(['name' => 'Events', 'description' => 'Events']);

        return AgendaItem::create([
            'title' => $title,
            'description' => $description,
            'short_description' => $title,
            'start_date' => now(),
            'end_date' => now()->addHours(2),
            'user_id' => $this->agendaUser->id,
            'organisation_id' => $this->organisation->id,
            'agenda_id' => $this->agenda->id,
        ]);
    };

    $this->roomA = ($this->makeRoom)('shared-media-a');
    $this->roomB = ($this->makeRoom)('shared-media-b');

    $this->image = Media::create([
        'disk' => 'hetzner',
        'path' => 'media/rooms-cover/shared.webp',
        'collection' => RoomForm::COVER_COLLECTION,
        'name' => 'shared.webp',
    ]);
});

it('lets one image be the cover of several records at once', function () {
    MediaCoverPicker::sync($this->roomA, 'cover', RoomForm::COVER_COLLECTION, ['cover' => $this->image->path]);
    MediaCoverPicker::sync($this->roomB, 'cover', RoomForm::COVER_COLLECTION, ['cover' => $this->image->path]);

    expect($this->roomA->coverMedia()?->id)->toBe($this->image->id)
        ->and($this->roomB->coverMedia()?->id)->toBe($this->image->id)
        ->and($this->image->links()->count())->toBe(2);
});

it('keeps an image linked to other records when one record drops it', function () {
    MediaCoverPicker::sync($this->roomA, 'cover', RoomForm::COVER_COLLECTION, ['cover' => $this->image->path]);
    MediaCoverPicker::sync($this->roomB, 'cover', RoomForm::COVER_COLLECTION, ['cover' => $this->image->path]);

    MediaCoverPicker::sync($this->roomA, 'cover', RoomForm::COVER_COLLECTION, ['cover' => null]);

    expect($this->roomA->coverMedia())->toBeNull()
        ->and($this->roomB->coverMedia()?->id)->toBe($this->image->id);
});

it('uses the same image as a cover and in a gallery', function () {
    MediaCoverPicker::sync($this->roomA, 'cover', RoomForm::COVER_COLLECTION, ['cover' => $this->image->path]);
    MediaGalleryPicker::sync($this->roomA, 'photos', Room::CHECKIN_EXAMPLE_COLLECTION, ['photos' => [$this->image->path]]);

    expect($this->roomA->coverMedia()?->id)->toBe($this->image->id)
        ->and($this->roomA->checkinExamplePhotos()->pluck('media.id')->all())->toBe([$this->image->id]);

    MediaGalleryPicker::sync($this->roomA, 'photos', Room::CHECKIN_EXAMPLE_COLLECTION, ['photos' => []]);

    expect($this->roomA->coverMedia()?->id)->toBe($this->image->id)
        ->and($this->roomA->checkinExamplePhotos()->count())->toBe(0);
});

it('keeps gallery photos in the order they were arranged', function () {
    $second = Media::create(['disk' => 'hetzner', 'path' => 'media/rooms-checkin-example/second.webp', 'collection' => Room::CHECKIN_EXAMPLE_COLLECTION]);
    $third = Media::create(['disk' => 'hetzner', 'path' => 'media/rooms-checkin-example/third.webp', 'collection' => Room::CHECKIN_EXAMPLE_COLLECTION]);

    MediaGalleryPicker::sync($this->roomA, 'photos', Room::CHECKIN_EXAMPLE_COLLECTION, [
        'photos' => [$third->path, $this->image->path, $second->path],
    ]);

    expect(MediaGalleryPicker::hydrate($this->roomA, 'photos', Room::CHECKIN_EXAMPLE_COLLECTION)['photos'])
        ->toBe([$third->path, $this->image->path, $second->path]);
});

it('does not drop an agenda item\'s cover when its rich text is re-synced', function () {
    $embedded = Media::create(['disk' => 'hetzner', 'path' => 'media/agenda-items/embedded.webp', 'collection' => 'agenda-items']);

    $item = ($this->makeAgendaItem)('Borrel', '<p><img src="/api/v1/media/'.$embedded->uuid.'"></p>');
    MediaCoverPicker::sync($item, 'cover', AgendaItemForm::COVER_COLLECTION, ['cover' => $this->image->path]);

    $item->update(['title' => 'Vrijdagborrel']);

    expect($item->coverMedia()?->id)->toBe($this->image->id)
        ->and($item->mediaCollection(AgendaItem::MEDIA_ATTACHMENTS_COLLECTION)->pluck('media.id')->all())->toBe([$embedded->id]);
});

it('lets the same embedded image appear in several agenda items', function () {
    $embedded = Media::create(['disk' => 'hetzner', 'path' => 'media/agenda-items/embedded.webp', 'collection' => 'agenda-items']);
    $description = '<p><img src="/api/v1/media/'.$embedded->uuid.'"></p>';

    $first = ($this->makeAgendaItem)('One', $description);
    $second = ($this->makeAgendaItem)('Two', $description);

    expect($embedded->links()->count())->toBe(2);

    $second->update(['description' => '<p>No image any more</p>']);

    expect($first->mediaCollection(AgendaItem::MEDIA_ATTACHMENTS_COLLECTION)->pluck('media.id')->all())->toBe([$embedded->id])
        ->and($embedded->links()->count())->toBe(1);
});

it('only cleans up images no record uses any more', function () {
    MediaCoverPicker::sync($this->roomA, 'cover', RoomForm::COVER_COLLECTION, ['cover' => $this->image->path]);
    $orphan = Media::create(['disk' => 'hetzner', 'path' => 'media/rooms-cover/orphan.webp', 'collection' => RoomForm::COVER_COLLECTION]);

    Media::query()->update(['updated_at' => now()->subDays(30)]);

    Artisan::call('app:cleanup-unused-media');

    expect(Media::find($this->image->id))->not->toBeNull()
        ->and(Media::find($orphan->id))->toBeNull();
});

it('gives a freshly-unlinked image the full cleanup grace period', function () {
    MediaCoverPicker::sync($this->roomA, 'cover', RoomForm::COVER_COLLECTION, ['cover' => $this->image->path]);
    Media::query()->update(['updated_at' => now()->subDays(30)]);

    $this->roomA->delete();

    Artisan::call('app:cleanup-unused-media');

    expect(Media::find($this->image->id))->not->toBeNull()
        ->and($this->image->links()->count())->toBe(0);
});

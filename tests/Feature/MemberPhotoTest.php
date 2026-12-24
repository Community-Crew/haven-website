<?php

use App\Enums\MembershipStatus;
use App\Filament\Pages\CheckMemberCard;
use App\Filament\Resources\Media\MediaResource;
use App\Filament\Resources\Media\Pages\ListMedia;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\UserResource;
use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\ValidateKeycloakToken;
use App\Models\Media;
use App\Models\Membership;
use App\Models\MemberType;
use App\Models\User;
use App\Services\MemberCardService;
use App\Services\ResidentOffboardingService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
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

    $id = Str::random(8);
    $this->member = User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}", 'activated_at' => now()]);
    Membership::create([
        'user_id' => $this->member->id,
        'member_type_id' => MemberType::create(['name' => 'Gewoon lid', 'has_voting_rights' => true])->id,
        'status' => MembershipStatus::ACTIVE,
        'has_voting_rights' => true,
        'joined_at' => '2026-09-01',
    ]);

    $this->photo = Media::create(['disk' => 'hetzner', 'path' => 'media/user-photo/a.webp', 'collection' => User::PHOTO_COLLECTION]);
    Storage::disk('hetzner')->put($this->photo->path, 'x');
    $this->member->setPhoto($this->photo);
});

function photoUser(array $permissions): User
{
    $id = Str::random(8);
    $user = User::factory()->create(['email' => "{$id}@example.com", 'keycloak_id' => "kc-{$id}", 'activated_at' => now()]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user;
}

it('shows the photo when the board scans a pass, and not to other scanners', function () {
    $cards = app(MemberCardService::class);

    $this->actingAs(photoUser(['View:CheckMemberCard', User::PHOTO_PERMISSION]))
        ->postJson('/api/v1/member-card/check', ['code' => $cards->payload($this->member)])
        ->assertOk()
        ->assertJsonPath('data.member.photo_url', 'https://files.test/media/user-photo/a.webp?signed');

    $this->actingAs(photoUser(['View:CheckMemberCard']))
        ->postJson('/api/v1/member-card/check', ['code' => $cards->payload($this->member, time() + 60)])
        ->assertOk()
        ->assertJsonPath('data.member.photo_url', null);
});

it('shows the photo on the admin scanner page for the board only', function () {
    $code = app(MemberCardService::class)->payload($this->member);

    $this->actingAs(photoUser(['View:CheckMemberCard', User::PHOTO_PERMISSION]));
    Livewire::test(CheckMemberCard::class)->set('code', $code)->call('check')->assertSeeHtml('class="mc__photo"');

    $this->actingAs(photoUser(['View:CheckMemberCard']));
    Livewire::test(CheckMemberCard::class)->set('code', $code)->call('check')->assertDontSeeHtml('class="mc__photo"');
});

it('never serves a member photo through the public media link', function () {
    $this->get("/api/v1/media/{$this->photo->uuid}")->assertNotFound();
});

it('lets only the board upload and replace a photo', function () {
    $this->actingAs(photoUser(['View:User', 'ViewAny:User']));
    Livewire::test(ViewUser::class, ['record' => $this->member->getRouteKey()])->assertActionHidden('memberPhoto');

    $this->actingAs(photoUser(['View:User', 'ViewAny:User', User::PHOTO_PERMISSION]));
    Livewire::test(ViewUser::class, ['record' => $this->member->getRouteKey()])
        ->assertActionVisible('memberPhoto')
        ->callAction('memberPhoto', data: ['photo' => [UploadedFile::fake()->image('face.jpg', 1200, 1600)]])
        ->assertHasNoActionErrors();

    $new = $this->member->fresh()->photo();

    expect($new)->not->toBeNull()
        ->and($new->is($this->photo))->toBeFalse()
        ->and(Media::find($this->photo->id))->toBeNull();
});

it('deletes the photo when someone is anonymized', function () {
    Http::fake(fn (Request $request) => str_contains($request->url(), '/protocol/openid-connect/token')
        ? Http::response(['access_token' => 'fake-admin-token'])
        : Http::response(null, 204));
    app(ResidentOffboardingService::class)->anonymize($this->member);

    expect(Media::find($this->photo->id))->toBeNull();
});

it('keeps member photos out of the media library', function () {
    $other = Media::create(['disk' => 'hetzner', 'path' => 'media/rooms/b.webp', 'collection' => 'rooms']);

    $this->actingAs(photoUser(['ViewAny:Media', 'View:Media', User::PHOTO_PERMISSION]));

    Livewire::test(ListMedia::class)
        ->assertCanSeeTableRecords([$other])
        ->assertCanNotSeeTableRecords([$this->photo]);

    $this->get(MediaResource::getUrl('view', ['record' => $this->photo]))->assertNotFound();
});

it('takes the photo with the camera in the admin', function () {
    $image = imagecreatetruecolor(600, 800);
    ob_start();
    imagejpeg($image);
    $jpeg = 'data:image/jpeg;base64,'.base64_encode(ob_get_clean());

    $this->actingAs(photoUser(['View:User', 'ViewAny:User']));
    Livewire::test(ViewUser::class, ['record' => $this->member->getRouteKey()])->assertActionHidden('memberPhotoCamera');

    $this->actingAs(photoUser(['View:User', 'ViewAny:User', User::PHOTO_PERMISSION]));
    Livewire::test(ViewUser::class, ['record' => $this->member->getRouteKey()])
        ->callAction('memberPhotoCamera', data: ['snapshot' => $jpeg])
        ->assertHasNoActionErrors();

    expect($this->member->fresh()->photo()->is($this->photo))->toBeFalse()
        ->and(Media::find($this->photo->id))->toBeNull();

    // Anything but an image from the camera is refused.
    $before = $this->member->fresh()->photo()->id;
    Livewire::test(ViewUser::class, ['record' => $this->member->getRouteKey()])
        ->callAction('memberPhotoCamera', data: ['snapshot' => 'data:image/jpeg;base64,'.base64_encode('not an image')]);
    Livewire::test(ViewUser::class, ['record' => $this->member->getRouteKey()])
        ->callAction('memberPhotoCamera', data: ['snapshot' => 'data:text/html;base64,'.base64_encode('<b>x</b>')]);

    expect($this->member->fresh()->photo()->id)->toBe($before);
});

it('opens the person in the admin straight from a pass scan', function () {
    $this->actingAs(photoUser(['View:User', 'ViewAny:User', 'View:CheckMemberCard']));
    $passes = app(MemberCardService::class);

    Livewire::withQueryParams(['open' => 1])
        ->test(CheckMemberCard::class)
        ->assertSet('target', 'open')
        ->set('code', $passes->payload($this->member))
        ->call('check')
        ->assertRedirect(UserResource::getUrl('view', ['record' => $this->member]));

    // Only checking: a button to the person instead.
    Livewire::withQueryParams([])
        ->test(CheckMemberCard::class)
        ->set('code', $passes->payload($this->member))
        ->call('check')
        ->assertNoRedirect()
        ->assertSee('Open '.$this->member->name);

    // A code that's gone stale (a screenshot) opens nobody.
    Livewire::withQueryParams(['open' => 1])
        ->test(CheckMemberCard::class)
        ->set('code', 'HAVEN2:'.$this->member->id.':00000000')
        ->call('check')
        ->assertNoRedirect()
        ->assertSet('holderId', null);
});

it('links from the members list to finding someone by their pass', function () {
    $this->actingAs(photoUser(['View:User', 'ViewAny:User', 'View:CheckMemberCard']));

    Livewire::test(ListUsers::class)->assertActionVisible('findByPass');
});

it('gives the scanner a QR reader for browsers without one of their own', function () {
    $this->actingAs(photoUser(['View:CheckMemberCard']));

    Livewire::test(CheckMemberCard::class)
        ->assertSeeHtml('jsqr.js')
        ->assertSeeHtml("'BarcodeDetector' in window");

    expect(file_exists(public_path('js/app/jsqr.js')))->toBeTrue();
});

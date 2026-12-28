<?php

use App\Filament\Resources\PublicPages\Pages\EditPublicPage;
use App\Filament\Resources\PublicPages\Pages\ListPublicPages;
use App\Models\Media;
use App\Models\PublicPage;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

function draftPage(array $attributes = []): PublicPage
{
    return PublicPage::create([
        'title' => 'Over ons',
        'blocks' => [['type' => 'quote', 'data' => ['text' => 'Eerst']]],
        'is_published' => true,
        ...$attributes,
    ]);
}

function draftAdmin(): User
{
    $admin = User::factory()->create(['name' => 'Redacteur', 'email' => 'drafts-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid()]);
    foreach (['ViewAny', 'View', 'Update'] as $ability) {
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => "{$ability}:PublicPage", 'guard_name' => 'web']));
    }
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    test()->actingAs($admin);

    return $admin;
}

function previewApiPath(PublicPage $page): string
{
    return "/api/v1/page-previews/{$page->id}?".parse_url($page->previewUrl(), PHP_URL_QUERY);
}

it('publishes a page at its set time', function () {
    draftPage(['publish_at' => now()->addHour(), 'is_home' => true]);

    $this->getJson('/api/v1/pages/over-ons')->assertNotFound();
    $this->getJson('/api/v1/pages')->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/site')->assertJsonPath('data.home', null);

    $this->travel(61)->minutes();

    $this->getJson('/api/v1/pages/over-ons')->assertOk();
    $this->getJson('/api/v1/site')->assertJsonPath('data.home', 'over-ons');
});

it('keeps a draft from visitors until the page is saved', function () {
    draftAdmin();
    $page = draftPage();

    Livewire::test(EditPublicPage::class, ['record' => $page->id])
        ->fillForm(['title' => 'Nieuwe titel', 'slug' => 'nieuw-adres'])
        ->call('saveDraft')
        ->assertHasNoFormErrors();

    $this->getJson('/api/v1/pages/over-ons')->assertJsonPath('data.title', 'Over ons')->assertJsonPath('data.slug', 'over-ons');
    expect($page->fresh()->versions)->toHaveCount(1);

    // Opening the page again continues with the draft.
    Livewire::test(EditPublicPage::class, ['record' => $page->id])
        ->assertFormSet(['title' => 'Nieuwe titel', 'slug' => 'nieuw-adres'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->draft)->toBeNull();
    $this->getJson('/api/v1/pages/nieuw-adres')->assertJsonPath('data.title', 'Nieuwe titel');
});

it('can throw a draft away', function () {
    draftAdmin();
    $page = draftPage(['draft' => ['title' => 'Nieuwe titel']]);

    Livewire::test(EditPublicPage::class, ['record' => $page->id])
        ->assertFormSet(['title' => 'Nieuwe titel'])
        ->callAction('discardDraft')
        ->assertFormSet(['title' => 'Over ons']);

    expect($page->fresh()->draft)->toBeNull();
});

it('shows a preview with the draft, only with a valid link', function () {
    $page = draftPage(['is_published' => false, 'draft' => ['title' => 'Nieuwe titel', 'slug' => 'nieuw-adres']]);
    $path = previewApiPath($page);

    expect($page->previewUrl())->toStartWith(rtrim(config('services.frontend_url'), '/')."/page-preview/{$page->id}?");
    $this->getJson($path)->assertOk()->assertJsonPath('data.title', 'Nieuwe titel')->assertJsonPath('data.blocks.0.text', 'Eerst');

    $this->getJson("/api/v1/page-previews/{$page->id}")->assertForbidden();
    $this->getJson(str_replace("/{$page->id}?", '/'.draftPage(['title' => 'Ander'])->id.'?', $path))->assertForbidden();

    $this->travel(25)->hours();
    $this->getJson($path)->assertForbidden();
});

it('goes back to an earlier version through a draft', function () {
    $admin = draftAdmin();
    $page = draftPage();
    $page->update(['blocks' => [['type' => 'quote', 'data' => ['text' => 'Daarna']]]]);
    $page->update(['is_home' => true]);

    // Only a change of content makes a version.
    expect($page->versions()->count())->toBe(2);
    $first = $page->versions()->get()->last();
    expect($first->user_id)->toBe($admin->id);

    Livewire::test(EditPublicPage::class, ['record' => $page->id])
        ->callAction('restoreVersion', ['version' => $first->id])
        ->assertHasNoFormErrors();

    $this->getJson('/api/v1/pages/over-ons')->assertJsonPath('data.blocks.0.text', 'Daarna');

    Livewire::test(EditPublicPage::class, ['record' => $page->id])->call('save')->assertHasNoFormErrors();

    $this->getJson('/api/v1/pages/over-ons')->assertJsonPath('data.blocks.0.text', 'Eerst');
    expect($page->fresh()->is_home)->toBeTrue();
});

it('only opens versions of the page itself', function () {
    draftAdmin();
    $page = draftPage();
    $other = draftPage(['title' => 'Ander']);

    Livewire::test(EditPublicPage::class, ['record' => $page->id])
        ->callAction('restoreVersion', ['version' => $other->versions()->sole()->id])
        ->assertHasActionErrors(['version']);

    expect($page->fresh()->draft)->toBeNull();
});

it('keeps the last twenty versions', function () {
    $page = draftPage();
    foreach (range(1, 25) as $number) {
        $page->update(['title' => "Titel {$number}"]);
    }

    expect($page->versions()->count())->toBe(PublicPage::KEEP_VERSIONS)
        ->and($page->versions()->first()->content['title'])->toBe('Titel 25');
});

it('keeps the images of drafts and earlier versions', function () {
    [$old, $new] = array_map(fn (string $name) => Media::create([
        'disk' => 'hetzner', 'path' => "media/public-pages/{$name}.webp", 'collection' => 'public-pages',
        'name' => $name, 'mime_type' => 'image/webp', 'size' => 1,
    ]), ['oud', 'nieuw']);
    $gallery = fn (Media $image) => [['type' => 'gallery', 'data' => ['images' => [$image->path]]]];

    $page = draftPage(['blocks' => $gallery($old)]);
    $page->update(['blocks' => [], 'draft' => ['blocks' => $gallery($new)]]);

    expect($page->media()->pluck('media.id')->sort()->values()->all())->toBe([$old->id, $new->id]);
});

it('shows the status of each page in the list', function () {
    draftAdmin();
    draftPage(['publish_at' => now()->addWeek()]);
    draftPage(['title' => 'Verborgen', 'is_published' => false]);

    Livewire::test(ListPublicPages::class)
        ->assertSee('From '.now()->addWeek()->format('d-m-Y'))
        ->assertSee('Not published');
});

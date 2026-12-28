<?php

use App\Filament\Resources\PublicPages\Pages\CreatePublicPage;
use App\Filament\Resources\PublicPages\Pages\EditPublicPage;
use App\Filament\Resources\PublicPages\Pages\ListPublicPages;
use App\Models\FaqCategory;
use App\Models\Media;
use App\Models\PublicPage;
use App\Models\User;
use Database\Seeders\PublicPageDemoSeeder;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

function publicPage(array $attributes = []): PublicPage
{
    return PublicPage::create(['title' => 'Over ons', 'blocks' => [], 'is_published' => true, ...$attributes]);
}

function publicPageAdmin(array $abilities = ['ViewAny', 'View', 'Create', 'Update']): User
{
    $admin = User::factory()->create(['email' => 'pages-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid()]);
    foreach ($abilities as $ability) {
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => "{$ability}:PublicPage", 'guard_name' => 'web']));
    }
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    test()->actingAs($admin);

    return $admin;
}

function publicPageImage(string $name, string $collection = 'public-pages'): Media
{
    return Media::create([
        'disk' => 'hetzner', 'path' => "media/{$collection}/{$name}.webp", 'collection' => $collection,
        'name' => $name, 'mime_type' => 'image/webp', 'size' => 1,
    ]);
}

it('lists published pages in order without their content, without logging in', function () {
    publicPage(['title' => 'Tweede', 'sort_order' => 2]);
    publicPage(['title' => 'Eerste', 'title_en' => 'First', 'sort_order' => 1]);
    publicPage(['title' => 'Concept', 'is_published' => false]);

    $this->getJson('/api/v1/pages')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.slug', 'eerste')
        ->assertJsonPath('data.0.title_en', 'First')
        ->assertJsonPath('data.1.slug', 'tweede')
        ->assertJsonMissingPath('data.0.blocks');
});

it('returns a published page with safe HTML and links', function () {
    publicPage(['blocks' => [
        ['type' => 'rich_text', 'data' => ['content' => '<p>Zie <a href="https://example.com">hier</a></p><script>alert(1)</script>']],
        ['type' => 'verdwenen', 'data' => []],
        ['type' => 'hero', 'data' => ['title' => 'Welkom', 'button_label' => 'Klik', 'button_url' => 'javascript:alert(1)']],
        ['type' => 'buttons', 'data' => ['items' => ['uuid-a' => ['label' => 'Ga', 'url' => '//evil.example'], 'uuid-b' => ['label' => 'Contact', 'url' => '/contact']]]],
    ]]);

    $response = $this->getJson('/api/v1/pages/over-ons')->assertOk()->assertJsonPath('data.title', 'Over ons');
    $blocks = $response->json('data.blocks');

    expect(array_column($blocks, 'type'))->toBe(['rich_text', 'hero', 'buttons'])
        ->and($blocks[0]['content'])->toContain('href="https://example.com"')->not->toContain('<script')
        ->and($blocks[0]['content_en'])->toBeNull()
        ->and($blocks[1]['button_url'])->toBeNull()
        ->and($blocks[2]['items'])->toHaveCount(1)
        ->and($blocks[2]['items'][0])->toMatchArray(['label' => 'Contact', 'url' => '/contact', 'style' => 'primary']);
});

it('treats an untouched English text as not translated', function () {
    publicPage(['blocks' => [
        ['type' => 'rich_text', 'data' => ['content' => '<p>Hallo</p>', 'content_en' => '<p></p>']],
        ['type' => 'rich_text', 'data' => ['content' => '<p>Foto</p>', 'content_en' => '<p><img src="https://example.com/a.webp"></p>']],
    ]]);

    $this->getJson('/api/v1/pages/over-ons')->assertJsonPath('data.blocks.0.content_en', null);
    expect($this->getJson('/api/v1/pages/over-ons')->json('data.blocks.1.content_en'))->toContain('<img');
});

it('recognises video links', function (string $url, ?string $provider, ?string $id) {
    publicPage(['blocks' => [['type' => 'video', 'data' => ['url' => $url]]]]);

    expect($this->getJson('/api/v1/pages/over-ons')->json('data.blocks.0.provider'))->toBe($provider)
        ->and($this->getJson('/api/v1/pages/over-ons')->json('data.blocks.0.video_id'))->toBe($id);
})->with([
    ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ'],
    ['https://www.youtube.com/watch?list=x&v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ'],
    ['https://youtu.be/dQw4w9WgXcQ?t=3', 'youtube', 'dQw4w9WgXcQ'],
    ['https://vimeo.com/76979871', 'vimeo', '76979871'],
    ['https://example.com/watch?v=dQw4w9WgXcQ', null, null],
]);

it('sends images as stable links, but never a private one', function () {
    $image = publicPageImage('foto');
    $private = publicPageImage('kamer', Media::PRIVATE_COLLECTIONS[0]);

    $page = publicPage(['blocks' => [['type' => 'gallery', 'data' => ['images' => [$image->path, $private->path, 'bestaat-niet.webp']]]]]);

    expect($this->getJson('/api/v1/pages/over-ons')->json('data.blocks.0.image_urls'))->toBe([route('api.v1.media.show', $image)])
        ->and($page->media()->pluck('media.id')->all())->toBe([$image->id]);
});

it('hides unpublished and unknown pages', function () {
    publicPage(['is_published' => false]);

    $this->getJson('/api/v1/pages/over-ons')->assertNotFound();
    $this->getJson('/api/v1/pages/bestaat-niet')->assertNotFound();
});

it('keeps the address when the title changes', function () {
    $page = publicPage();
    $page->update(['title' => 'Wie wij zijn']);

    expect($page->fresh()->slug)->toBe('over-ons');
});

it('sends an old address on to the new one', function () {
    $page = publicPage();
    $page->update(['slug' => 'wie-zijn-wij']);

    $this->getJson('/api/v1/pages/over-ons')->assertOk()->assertJsonPath('data.slug', 'wie-zijn-wij');

    // Another page may take the old address over.
    $other = publicPage(['title' => 'Nieuw', 'slug' => 'over-ons']);
    $this->getJson('/api/v1/pages/over-ons')->assertJsonPath('data.title', $other->title);

    // And moving back works.
    $other->delete();
    $page->fresh()->update(['slug' => 'over-ons']);
    $this->getJson('/api/v1/pages/over-ons')->assertJsonPath('data.slug', 'over-ons');
    $this->getJson('/api/v1/pages/wie-zijn-wij')->assertJsonPath('data.slug', 'over-ons');
});

it('never puts a page on an address the site uses itself', function () {
    expect(publicPage(['title' => 'Dashboard'])->slug)->toBe('dashboard-1');
});

it('links images in every kind of block, so cleanup keeps them', function () {
    [$hero, $card, $embedded, $english] = array_map(publicPageImage(...), ['hero', 'card', 'nl', 'en']);

    $page = publicPage(['blocks' => [
        ['type' => 'hero', 'data' => ['title' => 'Hoi', 'image' => $hero->path]],
        ['type' => 'cards', 'data' => ['items' => [['title' => 'Kaart', 'image' => $card->path]]]],
        ['type' => 'rich_text', 'data' => [
            'content' => "<img src=\"/api/v1/media/{$embedded->uuid}\">",
            'content_en' => "<img src=\"/api/v1/media/{$english->uuid}\">",
        ]],
    ]]);

    expect($page->media()->pluck('media.id')->sort()->values()->all())->toBe([$hero->id, $card->id, $embedded->id, $english->id]);

    $page->update(['blocks' => []]);
    expect($page->media()->count())->toBe(0);
});

it('lets an admin create a page, unpublished and with an address from its title', function () {
    publicPageAdmin();

    Livewire::test(CreatePublicPage::class)
        ->fillForm(['title' => 'Lid worden', 'blocks' => [['type' => 'rich_text', 'data' => ['content' => '<p>Welkom</p>']]]])
        ->call('create')
        ->assertHasNoFormErrors();

    $page = PublicPage::sole();
    expect($page->slug)->toBe('lid-worden')
        ->and($page->is_published)->toBeFalse()
        ->and($page->blocks[0]['type'])->toBe('rich_text')
        ->and($page->blocks[0]['data']['content'])->toContain('Welkom');
});

it('refuses an address that is taken or not a slug', function () {
    publicPageAdmin();
    publicPage(['title' => 'Contact']);
    $page = publicPage();

    foreach (['contact', 'Over Ons', 'a/b', 'dashboard', null] as $slug) {
        Livewire::test(EditPublicPage::class, ['record' => $page->getRouteKey()])
            ->fillForm(['slug' => $slug])
            ->call('save')
            ->assertHasFormErrors(['slug']);
    }

    Livewire::test(EditPublicPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['slug' => 'wie-zijn-wij'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->slug)->toBe('wie-zijn-wij');
});

it('shows the list only to admins with the permission', function () {
    publicPageAdmin();
    $page = publicPage();
    Livewire::test(ListPublicPages::class)->assertOk()->assertCanSeeTableRecords([$page]);

    publicPageAdmin([]);
    Livewire::test(ListPublicPages::class)->assertForbidden();
});

it('saves a page with every kind of block unchanged through the editor', function () {
    publicPageAdmin();
    Storage::fake('hetzner');
    $image = publicPageImage('foto');
    Storage::disk('hetzner')->put($image->path, 'x');

    $page = publicPage(['blocks' => [
        ['type' => 'rich_text', 'data' => ['content' => '<p>Tekst</p>', 'content_en' => '<p>Text</p>']],
        ['type' => 'hero', 'data' => ['title' => 'Welkom', 'image' => $image->path, 'button_label' => 'Meer', 'button_url' => '/meer']],
        ['type' => 'image_text', 'data' => ['content' => '<p>Tekst</p>', 'image' => $image->path, 'image_side' => 'right']],
        ['type' => 'gallery', 'data' => ['images' => [$image->path]]],
        ['type' => 'cards', 'data' => ['items' => [['title' => 'Kaart', 'url' => 'https://example.com']]]],
        ['type' => 'buttons', 'data' => ['items' => [['label' => 'Ga', 'url' => '/ga', 'style' => 'secondary']]]],
        ['type' => 'quote', 'data' => ['text' => 'Leuk', 'author' => 'Een bewoner']],
        ['type' => 'video', 'data' => ['url' => 'https://youtu.be/dQw4w9WgXcQ']],
        ['type' => 'rooms', 'data' => ['title' => 'Ruimtes']],
        ['type' => 'agenda', 'data' => ['limit' => 3]],
        ['type' => 'board', 'data' => ['show' => 'board']],
        ['type' => 'faq', 'data' => ['category_id' => FaqCategory::value('id')]],
    ]]);
    $before = $this->getJson('/api/v1/pages/over-ons')->json('data.blocks');

    Livewire::test(EditPublicPage::class, ['record' => $page->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($before)->toHaveCount(12)
        ->and($this->getJson('/api/v1/pages/over-ons')->json('data.blocks'))->toEqual($before);
});

it('seeds the demo pages, also when run twice', function () {
    Storage::fake('hetzner');

    $this->seed(PublicPageDemoSeeder::class);
    $this->seed(PublicPageDemoSeeder::class);

    expect(PublicPage::count())->toBe(3)
        ->and($this->getJson('/api/v1/pages/over-haven')->json('data.blocks'))->toHaveCount(12)
        ->and($this->getJson('/api/v1/pages')->json('data'))->toHaveCount(2);
});

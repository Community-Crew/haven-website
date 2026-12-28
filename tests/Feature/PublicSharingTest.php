<?php

use App\Models\Media;
use App\Models\PublicPage;

function sharedPage(array $attributes = []): PublicPage
{
    return PublicPage::create(['title' => 'Over ons', 'blocks' => [], 'is_published' => true, ...$attributes]);
}

function sharedImage(string $name): Media
{
    return Media::create([
        'disk' => 'hetzner', 'path' => "media/public-pages/{$name}.webp", 'collection' => 'public-pages',
        'name' => $name, 'mime_type' => 'image/webp', 'size' => 1,
    ]);
}

beforeEach(fn () => config(['services.frontend_url' => 'https://haven.test']));

it('lists the published pages in the sitemap', function () {
    sharedPage(['title' => 'Start', 'is_home' => true]);
    sharedPage();
    sharedPage(['title' => 'Concept', 'is_published' => false]);

    $response = $this->get('/api/v1/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

    $urls = simplexml_load_string($response->getContent())->url;
    expect(collect(iterator_to_array($urls, false))->map(fn ($url) => (string) $url->loc)->all())
        ->toBe(['https://haven.test/', 'https://haven.test/over-ons', 'https://haven.test/faq']);
});

it('describes a page for link previews', function () {
    $image = sharedImage('delen');
    sharedPage(['summary' => 'Wie "wij" zijn <script>', 'seo_title' => 'Haven in Eindhoven', 'share_image' => $image->path]);

    $this->get('/api/v1/share/over-ons')
        ->assertOk()
        ->assertSee('<meta property="og:title" content="Haven in Eindhoven">', false)
        ->assertSee('<meta property="og:url" content="https://haven.test/over-ons">', false)
        ->assertSee('content="Wie &quot;wij&quot; zijn &lt;script&gt;"', false)
        ->assertSee(route('api.v1.media.show', $image), false)
        ->assertDontSee('<script>', false);
});

it('falls back to the banner photo and the page title', function () {
    $image = sharedImage('banner');
    sharedPage(['is_home' => true, 'blocks' => [['type' => 'quote', 'data' => []], ['type' => 'hero', 'data' => ['title' => 'Hoi', 'image' => $image->path]]]]);

    $this->get('/api/v1/share')
        ->assertOk()
        ->assertSee('<meta property="og:title" content="Over ons">', false)
        ->assertSee(route('api.v1.media.show', $image), false);
});

it('has no preview for a hidden page, but always one for the home page', function () {
    sharedPage(['is_published' => false]);

    $this->get('/api/v1/share/over-ons')->assertNotFound();
    $this->get('/api/v1/share')->assertOk()->assertSee('Haven Community');
    $this->get('/api/v1/share/faq')->assertOk()->assertSee('content="https://haven.test/faq"', false);
});

it('keeps the photo for shared links', function () {
    $image = sharedImage('delen');
    $page = sharedPage(['share_image' => $image->path]);

    expect($page->media()->pluck('media.id')->all())->toBe([$image->id]);
});

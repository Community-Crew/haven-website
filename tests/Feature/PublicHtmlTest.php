<?php

use App\Http\Controllers\Api\Board\BoardIndexController;
use App\Models\Agenda;
use App\Models\BoardPosition;
use App\Models\BoardPositionAssignment;
use App\Models\FaqCategory;
use App\Models\Organisation;
use App\Models\PrivacyPolicy;
use App\Models\PublicMenu;
use App\Models\PublicPage;
use App\Models\User;
use Database\Seeders\PublicPageDemoSeeder;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => config(['services.frontend_url' => 'https://haven.test']));

function publicHtml(string $path, string $part = 'body', array $headers = []): string
{
    // Symfony's test requests ask for English unless told otherwise.
    return test()->get("/api/v1/html/{$part}", ['X-Page-Path' => $path, 'Accept-Language' => '', ...$headers])->assertOk()->getContent();
}

function htmlPage(array $attributes = []): PublicPage
{
    return PublicPage::create([
        'title' => 'Zonder script', 'title_en' => 'Without script', 'summary' => 'Kort <b>', 'is_published' => true,
        'blocks' => [['type' => 'rich_text', 'data' => ['content' => '<h2>Hallo</h2><script>alert(1)</script>', 'content_en' => '<h2>Hello</h2>']]],
        ...$attributes,
    ]);
}

it('has the text, menus and association details of a page', function () {
    htmlPage();
    PublicMenu::current()->update(['header' => [['label' => 'Vragen', 'label_en' => 'FAQ', 'url' => '/faq']], 'footer' => [['label' => 'Privacy', 'url' => '/privacy-policy']]]);

    expect(publicHtml('/zonder-script'))
        ->toContain('<h1>Zonder script</h1>', 'Kort &lt;b&gt;', '<h2>Hallo</h2>', '<a href="/faq">Vragen</a>', '<a href="/privacy-policy">Privacy</a>', 'KvK 42260714', 'lang="nl"')
        ->not->toContain('<script>', 'alert(1)</script>');
});

it('describes the page in the head', function () {
    htmlPage(['seo_title' => 'Zoektitel', 'seo_title_en' => 'Search title']);

    expect(publicHtml('/zonder-script', 'head'))
        ->toContain('<title>Zoektitel - Haven Community</title>', '<link rel="canonical" href="https://haven.test/zonder-script"', 'content="Kort &lt;b&gt;"', 'property="og:title"');
    expect(publicHtml('/zonder-script?lang=en', 'head'))
        ->toContain('<title>Search title - Haven Community</title>', 'href="https://haven.test/zonder-script?lang=en"');
});

it('chooses the language like the website does', function (string $path, array $headers, ?string $cookie, string $expected) {
    htmlPage();

    $html = $this->call('GET', '/api/v1/html/body', cookies: array_filter(['user-locale' => $cookie]), server: [
        'HTTP_X_PAGE_PATH' => $path, 'HTTP_ACCEPT_LANGUAGE' => $headers['Accept-Language'] ?? '',
    ])->getContent();

    expect($html)->toContain("<h2>{$expected}</h2>");
})->with([
    'nothing known' => ['/zonder-script', [], null, 'Hallo'],
    'browser' => ['/zonder-script', ['Accept-Language' => 'en-GB,nl;q=0.5'], null, 'Hello'],
    'another language' => ['/zonder-script', ['Accept-Language' => 'de-DE,en;q=0.5'], null, 'Hallo'],
    'earlier choice' => ['/zonder-script', ['Accept-Language' => 'en-GB'], 'nl', 'Hallo'],
    'address' => ['/zonder-script?lang=en', [], 'nl', 'Hello'],
    'unknown in the address' => ['/zonder-script?lang=xx', [], null, 'Hallo'],
]);

it('keeps a language from the address in links on this site', function () {
    htmlPage();
    PublicMenu::current()->update(['header' => [['label' => 'Vragen', 'url' => '/faq'], ['label' => 'Mail', 'url' => 'mailto:a@example.com']]]);

    expect(publicHtml('/zonder-script?lang=en'))->toContain('href="/faq?lang=en"', 'href="mailto:a@example.com"', 'href="/dashboard"');
});

it('has the home page at /', function () {
    expect(publicHtml('/'))->toBe('');

    htmlPage(['is_home' => true]);

    expect(publicHtml('/'))->toContain('<h2>Hallo</h2>')
        ->and(publicHtml('/zonder-script', 'head'))->toContain('<link rel="canonical" href="https://haven.test/"');
});

it('adds nothing for pages without a public text', function (string $path) {
    htmlPage(['title' => 'Verborgen', 'is_published' => false]);

    expect(publicHtml($path))->toBe('')->and(publicHtml($path, 'head'))->toBe('');
})->with(['/verborgen', '/bestaat-niet', '/dashboard/rooms', '/dashboard', '/page-preview/1?signature=x', '//evil.example', '/%3Cscript%3E']);

it('has the privacy policy in the right language', function () {
    PrivacyPolicy::current()->update(['content' => '<p>Nederlands</p>', 'content_en' => '<p>English</p>']);

    expect(publicHtml('/privacy-policy'))->toContain('<h1>Privacybeleid</h1>', '<p>Nederlands</p>')
        ->and(publicHtml('/privacy-policy?lang=en'))->toContain('<p>English</p>', 'The Dutch version is legally binding.');
});

it('has only the public part of the faq', function () {
    $category = FaqCategory::create(['title' => 'Wonen', 'is_public' => true, 'flowchart' => [['title' => 'Stap een', 'branches' => [['label' => 'Ja', 'steps' => [['title' => 'Stap twee']]]]]]]);
    $category->questions()->create(['question' => 'Openbaar?', 'answer' => '<p>Ja</p>', 'is_published' => true, 'is_public' => true]);
    $category->questions()->create(['question' => 'Geheim?', 'answer' => '<p>Nee</p>', 'is_published' => true, 'is_public' => false]);

    expect(publicHtml('/faq'))->toContain('<summary>Openbaar?</summary>', 'Stap een', 'Stap twee')->not->toContain('Geheim?');
});

it('shows the board once per person and only public activities still to come', function () {
    $user = User::factory()->create(['name' => 'Robin  Jansen', 'email' => 'robin@example.com', 'keycloak_id' => 'kc-robin']);
    foreach (['Voorzitter', 'Penningmeester'] as $name) {
        BoardPositionAssignment::create(['user_id' => $user->id, 'board_position_id' => BoardPosition::create(['name' => $name])->id, 'is_public' => true]);
    }
    $organisation = Organisation::create(['name' => 'Haven', 'about' => 'x']);
    foreach ([['Openbaar', true], ['Besloten', false]] as [$name, $public]) {
        $agenda = Agenda::create(['name' => $name, 'slug' => strtolower($name), 'description' => 'x', 'public' => $public]);
        foreach ([['straks', 1], ['voorbij', -3]] as [$when, $days]) {
            $agenda->items()->create(['title' => "{$name} {$when}", 'description' => '', 'user_id' => $user->id, 'organisation_id' => $organisation->id, 'start_date' => now()->addDays($days), 'end_date' => now()->addDays($days)->addHour()]);
        }
    }
    htmlPage(['blocks' => [['type' => 'board', 'data' => ['show' => 'board']], ['type' => 'agenda', 'data' => []]]]);

    $html = publicHtml('/zonder-script');

    expect(substr_count($html, 'Robin Jansen'))->toBe(1)
        ->and($html)->toContain('Voorzitter', 'Penningmeester', 'Openbaar straks')
        ->not->toContain('Openbaar voorbij', 'Besloten');
});

it('can show every kind of block', function () {
    Storage::fake('hetzner');
    $this->seed(PublicPageDemoSeeder::class);

    expect(publicHtml('/'))->toContain('<h1>Welkom bij Haven</h1>', 'Ons verhaal', 'De tuin', 'Spelletjesavond', 'Hier ken je je buren.', 'youtube.com/watch?v=aqz-KE-bpKQ', 'mailto:hello@example.com');
});

it('stays empty rather than showing an error in the website', function () {
    htmlPage(['blocks' => [['type' => 'board', 'data' => []]]]);
    $this->mock(BoardIndexController::class)->shouldReceive('__invoke')->andThrow(new RuntimeException('stuk'));

    expect(publicHtml('/zonder-script'))->toBe('');
});

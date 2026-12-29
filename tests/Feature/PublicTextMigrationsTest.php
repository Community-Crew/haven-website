<?php

use App\Models\BoardPosition;
use App\Models\PrivacyPolicy;
use App\Models\PublicPage;
use Illuminate\Support\Facades\DB;

it('fixes the typing errors without asking residents to accept the privacy policy again', function () {
    $position = BoardPosition::create(['name' => 'Comissioner of Digitital Affairs']);
    PrivacyPolicy::current();
    DB::table('privacy_policies')->update([
        'content_en' => '<p>Vereniging Haven Community is a association, registered in Eindhoven.</p>',
        'updated_at' => '2026-12-01 12:00:00',
    ]);

    (require database_path('migrations/2026_12_29_120000_fix_typos_in_public_texts.php'))->up();

    $policy = PrivacyPolicy::current();
    expect($position->refresh()->name)->toBe('Commissioner of Digital Affairs')
        ->and($policy->content_en)->toBe('<p>Vereniging Haven Community is an association, registered in Eindhoven.</p>')
        ->and($policy->updated_at->toDateTimeString())->toBe('2026-12-01 12:00:00');
});

it('adds an unpublished about us page that shows everything once published', function () {
    $page = PublicPage::query()->where('slug', 'about-us')->sole();

    expect($page->is_published)->toBeFalse()
        ->and($page->versions()->count())->toBe(1);
    $this->getJson('/api/v1/pages/about-us')->assertNotFound();

    $page->update(['is_published' => true]);

    $this->getJson('/api/v1/pages/about-us')
        ->assertOk()
        ->assertJsonPath('data.title_en', 'About us')
        ->assertJsonPath('data.blocks.*.type', ['rich_text', 'rich_text', 'agenda', 'board'])
        ->assertJsonPath('data.blocks.0.content', fn (string $html) => str_contains($html, '<h2>Ons doel</h2>'));
});

it('leaves an existing about us page alone', function () {
    PublicPage::query()->where('slug', 'about-us')->sole()->update(['title' => 'Eigen titel']);

    (require database_path('migrations/2026_12_29_130000_add_about_us_page.php'))->up();

    expect(PublicPage::query()->where('slug', 'about-us')->sole()->title)->toBe('Eigen titel');
});

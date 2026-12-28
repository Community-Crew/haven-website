<?php

use App\Filament\Pages\PublicMenus;
use App\Models\PublicMenu;
use App\Models\PublicPage;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

function menuPage(string $title, array $attributes = []): PublicPage
{
    return PublicPage::create(['title' => $title, 'blocks' => [], 'is_published' => true, ...$attributes]);
}

function menuAdmin(bool $allowed = true): void
{
    $admin = User::factory()->create(['email' => 'menus-'.uniqid().'@example.com', 'keycloak_id' => 'kc-'.uniqid()]);
    if ($allowed) {
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => 'View:PublicMenus', 'guard_name' => 'web']));
    }
    filament()->setCurrentPanel(filament()->getPanel('admin'));
    test()->actingAs($admin);
}

it('starts without a home page or menu items', function () {
    $this->getJson('/api/v1/site')
        ->assertOk()
        ->assertExactJson(['data' => ['home' => null, 'header' => [], 'footer' => []]]);
});

it('has one home page at a time, and only a published one', function () {
    $first = menuPage('Eerste', ['is_home' => true]);
    $second = menuPage('Tweede', ['is_home' => true]);

    expect($first->fresh()->is_home)->toBeFalse();
    $this->getJson('/api/v1/site')->assertJsonPath('data.home', 'tweede');

    $second->update(['is_published' => false]);
    $this->getJson('/api/v1/site')->assertJsonPath('data.home', null);
});

it('follows pages by their current address and title, and hides unpublished ones', function () {
    $home = menuPage('Start', ['is_home' => true]);
    $about = menuPage('Over ons', ['title_en' => 'About us']);
    $draft = menuPage('Concept', ['is_published' => false]);

    PublicMenu::current()->update([
        'header' => [
            ['page_id' => $home->id],
            ['page_id' => $about->id],
            ['page_id' => $draft->id],
            ['label' => 'Meer', 'children' => [['page_id' => $about->id, 'label' => 'Wij'], ['page_id' => $draft->id]]],
            ['label' => 'Leeg', 'children' => [['page_id' => $draft->id]]],
        ],
        'footer' => [['label' => 'Fout', 'url' => 'javascript:alert(1)'], ['label' => 'Privacy', 'url' => '/privacy-policy']],
    ]);
    $about->update(['slug' => 'wie-zijn-wij']);

    $about = ['label' => 'Over ons', 'label_en' => 'About us', 'url' => '/wie-zijn-wij', 'children' => []];

    expect($this->getJson('/api/v1/site')->json('data'))->toBe([
        'home' => 'start',
        'header' => [
            ['label' => 'Start', 'label_en' => null, 'url' => '/', 'children' => []],
            $about,
            ['label' => 'Meer', 'label_en' => null, 'url' => null, 'children' => [
                ['label' => 'Wij', 'label_en' => null, 'url' => '/wie-zijn-wij', 'children' => []],
            ]],
        ],
        'footer' => [['label' => 'Privacy', 'label_en' => null, 'url' => '/privacy-policy', 'children' => []]],
    ]);
});

it('lets an admin edit the menus', function () {
    menuAdmin();
    $page = menuPage('Over ons');
    PublicMenu::current()->update(['header' => [
        ['page_id' => $page->id, 'label' => null, 'label_en' => null, 'url' => null, 'children' => []],
        ['page_id' => null, 'label' => 'Meer', 'label_en' => 'More', 'url' => null, 'children' => [['page_id' => $page->id]]],
    ]]);
    $before = $this->getJson('/api/v1/site')->json('data');

    $component = Livewire::test(PublicMenus::class)->assertOk()->call('save')->assertHasNoFormErrors();
    expect($this->getJson('/api/v1/site')->json('data'))->toBe($before);

    $key = array_key_last($component->get('data.header'));
    $component->set("data.header.{$key}.url", 'javascript:alert(1)')->call('save')->assertHasFormErrors(["header.{$key}.url"]);
    $component->set("data.header.{$key}.url", '/dashboard')->call('save')->assertHasNoFormErrors();
    expect($this->getJson('/api/v1/site')->json('data.header.1.url'))->toBe('/dashboard');
});

it('keeps admins without the permission out', function () {
    menuAdmin(allowed: false);

    expect(PublicMenus::canAccess())->toBeFalse();
});

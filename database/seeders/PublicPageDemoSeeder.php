<?php

namespace Database\Seeders;

use App\Models\Agenda;
use App\Models\Media;
use App\Models\Organisation;
use App\Models\PublicMenu;
use App\Models\PublicPage;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Example public pages for local development: one with every kind of block,
 * one only in Dutch, one unpublished. Never run by DatabaseSeeder:
 * php artisan db:seed --class=PublicPageDemoSeeder
 */
class PublicPageDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Demo pages are for local development only.');
        }

        $photos = array_map($this->photo(...), [[9, 29, 75], [240, 87, 55], [48, 82, 72]]);

        $agenda = Agenda::query()->firstOrCreate(['slug' => 'demo-agenda'], ['name' => 'Demo-agenda', 'description' => 'Voorbeeld', 'public' => true]);

        if ($agenda->items()->doesntExist()) {
            $organiser = User::query()->where('email', 'demo@example.com')->first()
                ?? User::factory()->create(['name' => 'Demo organisator', 'email' => 'demo@example.com', 'keycloak_id' => 'demo-organiser']);

            $agenda->items()->create([
                'user_id' => $organiser->id,
                'organisation_id' => Organisation::query()->firstOrCreate(['name' => 'Demo-organisatie'], ['about' => 'Voorbeeld'])->id,
                'title' => 'Spelletjesavond',
                'description' => '<p>Neem je favoriete spel mee.</p>',
                'start_date' => now()->addDays(3)->setTime(20, 0),
                'end_date' => now()->addDays(3)->setTime(23, 0),
            ]);
        }

        PublicPage::query()->updateOrCreate(['slug' => 'over-haven'], [
            'title' => 'Over Haven',
            'title_en' => 'About Haven',
            'summary' => 'Wie we zijn en wat je hier kunt doen.',
            'summary_en' => 'Who we are and what you can do here.',
            'is_published' => true,
            'blocks' => [
                ['type' => 'hero', 'data' => ['title' => 'Welkom bij Haven', 'title_en' => 'Welcome to Haven', 'subtitle' => 'Samen wonen in Eindhoven.', 'subtitle_en' => 'Living together in Eindhoven.', 'image' => $photos[0], 'button_label' => 'Lid worden', 'button_label_en' => 'Become a member', 'button_url' => '/lid-worden']],
                ['type' => 'rich_text', 'data' => ['content' => '<h2>Ons verhaal</h2><p>Haven is van en voor bewoners. <a href="/lid-worden">Doe mee</a>.</p>', 'content_en' => '<h2>Our story</h2><p>Haven is by and for residents. <a href="/lid-worden">Join in</a>.</p>']],
                ['type' => 'image_text', 'data' => ['title' => 'De tuin', 'title_en' => 'The garden', 'content' => '<p>Een plek voor iedereen.</p>', 'content_en' => '<p>A place for everyone.</p>', 'image' => $photos[2], 'alt' => 'De tuin', 'alt_en' => 'The garden', 'image_side' => 'right']],
                ['type' => 'gallery', 'data' => ['title' => 'Foto\'s', 'title_en' => 'Photos', 'images' => $photos]],
                ['type' => 'cards', 'data' => ['title' => 'Wat we doen', 'title_en' => 'What we do', 'items' => [
                    ['icon' => '🎲', 'title' => 'Spelletjes', 'title_en' => 'Games', 'text' => 'Elke maand een avond.', 'text_en' => 'An evening every month.'],
                    ['icon' => '🌱', 'title' => 'Tuin', 'title_en' => 'Garden', 'text' => 'Help mee.', 'text_en' => 'Lend a hand.', 'url' => '/lid-worden'],
                ]]],
                ['type' => 'quote', 'data' => ['text' => 'Hier ken je je buren.', 'text_en' => 'Here you know your neighbours.', 'author' => 'Een bewoner']],
                ['type' => 'video', 'data' => ['title' => 'Video', 'url' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ']],
                ['type' => 'rooms', 'data' => ['title' => 'Onze ruimtes', 'title_en' => 'Our rooms']],
                ['type' => 'agenda', 'data' => ['title' => 'Binnenkort', 'title_en' => 'Coming up', 'agenda_id' => $agenda->id, 'limit' => 3]],
                ['type' => 'board', 'data' => ['title' => 'Het bestuur', 'title_en' => 'The board', 'show' => 'all']],
                ['type' => 'faq', 'data' => ['title' => 'Veelgestelde vragen', 'title_en' => 'Frequently asked questions', 'limit' => 5]],
                ['type' => 'buttons', 'data' => ['items' => [
                    ['label' => 'Lid worden', 'label_en' => 'Become a member', 'url' => '/lid-worden', 'style' => 'primary'],
                    ['label' => 'Mail ons', 'label_en' => 'Email us', 'url' => 'mailto:hello@example.com', 'style' => 'secondary'],
                ]]],
            ],
        ]);

        PublicPage::query()->updateOrCreate(['slug' => 'lid-worden'], [
            'title' => 'Lid worden',
            'is_published' => true,
            'sort_order' => 1,
            'blocks' => [['type' => 'rich_text', 'data' => ['content' => '<p>Deze pagina is alleen in het Nederlands.</p>']]],
        ]);

        PublicPage::query()->updateOrCreate(['slug' => 'concept'], [
            'title' => 'Concept',
            'is_published' => false,
            'sort_order' => 2,
            'blocks' => [['type' => 'rich_text', 'data' => ['content' => '<p>Nog niet zichtbaar.</p>']]],
        ]);

        PublicPage::query()->where('slug', 'over-haven')->sole()->update(['is_home' => true]);

        $page = fn (string $slug): int => PublicPage::query()->where('slug', $slug)->sole()->id;

        PublicMenu::current()->update([
            'header' => [
                ['page_id' => $page('over-haven')],
                ['label' => 'Vragen', 'label_en' => 'FAQ', 'url' => '/faq'],
                ['label' => 'Meedoen', 'label_en' => 'Join in', 'children' => [
                    ['page_id' => $page('lid-worden')],
                    ['page_id' => $page('concept')],
                    ['label' => 'Mail ons', 'label_en' => 'Email us', 'url' => 'mailto:hello@example.com'],
                ]],
            ],
            'footer' => [
                ['label' => 'Privacybeleid', 'label_en' => 'Privacy policy', 'url' => '/privacy-policy'],
            ],
        ]);
    }

    /**
     * A plain coloured picture, stored like an upload. Made once.
     *
     * @param  array{int, int, int}  $rgb
     */
    protected function photo(array $rgb): string
    {
        $name = 'demo-'.implode('-', $rgb).'.png';

        if ($existing = Media::query()->where('collection', 'public-pages')->where('name', $name)->value('path')) {
            return $existing;
        }

        $file = tempnam(sys_get_temp_dir(), 'demo');
        $image = imagecreatetruecolor(1200, 800);
        imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
        imagefilledellipse($image, 850, 300, 420, 420, imagecolorallocate($image, 255, 191, 56));
        imagepng($image, $file);

        try {
            return Media::createFromUploadedFile(new UploadedFile($file, $name, 'image/png', test: true), 'public-pages')->path;
        } finally {
            unlink($file);
        }
    }
}

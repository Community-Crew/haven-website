<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A first version of "Over ons", unpublished: admins change the text in
 * Filament and publish it when they agree with it. Skipped when there is
 * already a page at that address.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('public_pages')->where('slug', 'about-us')->exists()) {
            return;
        }

        $now = now();
        $content = [
            'title' => 'Over ons',
            'title_en' => 'About us',
            'summary' => 'Wie we zijn, wat we doen en wie er in het bestuur zitten.',
            'summary_en' => 'Who we are, what we do and who is on the board.',
            'seo_title' => null,
            'seo_title_en' => null,
            'share_image' => null,
            'blocks' => [
                ['type' => 'rich_text', 'data' => [
                    'content' => '<h2>Ons doel</h2><p>Haven Community is de vereniging van en voor studenten die in Haven wonen: Castor, Pollux en Terra, op de campus van de TU Eindhoven. We willen de sociale samenhang en het welzijn van bewoners versterken, eenzaamheid tegengaan en hun persoonlijke en professionele ontwikkeling ondersteunen.</p><p>We zijn een vereniging zonder winstoogmerk.</p>',
                    'content_en' => '<h2>Our purpose</h2><p>Haven Community is the association by and for students living in Haven: Castor, Pollux and Terra, on the TU Eindhoven campus. We want to strengthen social cohesion and well-being among residents, prevent loneliness and support their personal and professional development.</p><p>We are a non-profit association.</p>',
                ]],
                ['type' => 'rich_text', 'data' => [
                    'content' => '<h2>Wat we doen</h2><ul><li><p>We organiseren activiteiten voor bewoners.</p></li><li><p>We beheren de gedeelde ruimtes.</p></li><li><p>We zijn het aanspreekpunt als er iets speelt rond het wonen in Haven.</p></li></ul>',
                    'content_en' => '<h2>What we do</h2><ul><li><p>We organise activities for residents.</p></li><li><p>We look after the shared rooms.</p></li><li><p>We are the people to talk to about living in Haven.</p></li></ul>',
                ]],
                ['type' => 'agenda', 'data' => ['title' => 'Binnenkort', 'title_en' => 'Coming up', 'agenda_id' => null, 'limit' => 3]],
                ['type' => 'board', 'data' => ['title' => 'Het bestuur', 'title_en' => 'The board', 'show' => 'board']],
            ],
        ];

        $id = DB::table('public_pages')->insertGetId([
            ...$content,
            'blocks' => json_encode($content['blocks']),
            'slug' => 'about-us',
            'is_published' => false,
            'sort_order' => (int) DB::table('public_pages')->max('sort_order') + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // What PublicPage does itself on saving, to be able to go back to this.
        DB::table('public_page_versions')->insert([
            'public_page_id' => $id,
            'content' => json_encode($content),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        // Content only, and by now perhaps changed by an admin.
    }
};

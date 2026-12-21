<?php

/*
|--------------------------------------------------------------------------
| Agenda export theme
|--------------------------------------------------------------------------
|
| The look of the agenda exports (the poster PDF and the WhatsApp image),
| in one place so a new house style is a matter of swapping these. Fonts
| are TrueType files; the image draws with them directly, the poster
| registers them with dompdf under the family name "Haven". They must
| cover accented letters (é, ë); emoji are stripped before drawing.
|
*/

return [
    'colors' => [
        // Image background, poster header.
        'primary' => '#091d4b',
        // Poster background, image text.
        'paper' => '#f3e7d5',
        // Kicker, day headings on the image, announcement block.
        'accent' => '#ffbf38',
        // Times on the image, organiser lines.
        'soft' => '#ffada0',
        // Day headings on the poster.
        'highlight' => '#f05737',
        // Times and organisers on the poster.
        'muted' => '#305248',
    ],

    'fonts' => [
        'regular' => env('AGENDA_EXPORT_FONT_REGULAR', base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf')),
        'bold' => env('AGENDA_EXPORT_FONT_BOLD', base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf')),
    ],
];

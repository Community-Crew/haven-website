<?php

namespace App\Filament\Support;

use Filament\Support\Colors\Color;

/**
 * Haven's brand colours (the same tokens as the resident app and the mail
 * layout) as Filament palettes, for the compact admin layout. Used
 * sparingly there: navy for the sidebar and buttons, the rest for status.
 */
final class HavenColors
{
    public const NAVY = '#091d4b';

    public const YELLOW = '#ffbf38';

    public const RED = '#f05737';

    public const GREEN = '#305248';

    public const LIGHT_BLUE = '#95d3de';

    /**
     * Hand-tuned so 600 - what Filament paints buttons and links with - is
     * Haven navy itself rather than a generated mid-blue.
     *
     * @return array<int, string>
     */
    public static function navy(): array
    {
        return self::oklch([
            50 => '#edf0f7',
            100 => '#d6ddee',
            200 => '#aab7d9',
            300 => '#6b80b8',
            400 => '#3f5a9a',
            500 => '#1f3a78',
            600 => self::NAVY,
            700 => '#071638',
            800 => '#05112c',
            900 => '#040d24',
            950 => '#020817',
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function palettes(): array
    {
        return [
            'primary' => self::navy(),
            // Cool neutral greys: calm next to the navy, unlike the cream.
            'gray' => Color::Slate,
            'danger' => Color::hex(self::RED),
            'warning' => Color::hex(self::YELLOW),
            'success' => Color::hex(self::GREEN),
            'info' => Color::hex(self::LIGHT_BLUE),
        ];
    }

    /**
     * @param  array<int, string>  $hexes
     * @return array<int, string>
     */
    private static function oklch(array $hexes): array
    {
        return array_map(fn (string $hex): string => Color::convertToOklch($hex), $hexes);
    }
}

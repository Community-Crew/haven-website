<?php

namespace App\Filament\Support;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentAsset;

/**
 * The admin panel comes in two looks, picked per admin from the user menu:
 * the stock Filament one ("classic") and a denser one with a reworked
 * dashboard ("compact"). Only the admin panel has the choice - the Vestide
 * panel always stays classic.
 */
final class AdminUi
{
    public const CLASSIC = 'classic';

    public const COMPACT = 'compact';

    public static function isCompact(): bool
    {
        if (Filament::getCurrentPanel()?->getId() !== 'admin') {
            return false;
        }

        $user = auth()->user();

        return $user instanceof User && $user->admin_ui === self::COMPACT;
    }

    public static function toggle(User $user): void
    {
        $user->forceFill([
            'admin_ui' => $user->admin_ui === self::COMPACT ? self::CLASSIC : self::COMPACT,
        ])->save();
    }

    /**
     * Registered in AdminPanelProvider; `filament:assets` (run by composer's
     * filament:upgrade hook) copies it into public/css/app.
     */
    public static function stylesheetPath(): string
    {
        return resource_path('css/admin-compact.css');
    }

    public static function stylesheetUrl(): string
    {
        $path = self::stylesheetPath();

        // Filament's own ?v= is the app's composer version, which doesn't
        // change between our deploys; the file's hash does.
        return FilamentAsset::getStyleHref('admin-compact').'&h='.(is_file($path) ? substr(md5_file($path), 0, 8) : '0');
    }
}

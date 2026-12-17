<?php

namespace App\Observers;

use App\Enums\DriveRole;
use App\Models\BoardPosition;
use App\Models\Organisation;
use App\Services\CommissionDriveSync;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Seeds every new commission with its two starting board positions
 * (Voorzitter, Lid) so it isn't created empty - see BoardPositionObserver
 * for what happens next: each of these auto-provisions its own scoped
 * role/Keycloak group, since organisation_id is set on both.
 */
class OrganisationObserver
{
    /**
     * @var array<int, string>
     */
    private const DEFAULT_POSITIONS = [
        'Voorzitter' => DriveRole::ContentManager,
        'Lid' => DriveRole::Contributor,
    ];

    public function created(Organisation $organisation): void
    {
        // External orgs (the landlord Vestide, etc.) live in the same
        // table but aren't commissions - no default positions/roles for
        // them.
        if (! $organisation->is_commission) {
            return;
        }

        try {
            foreach (array_keys(self::DEFAULT_POSITIONS) as $index => $name) {
                BoardPosition::create([
                    'name' => $name,
                    'organisation_id' => $organisation->id,
                    'sort_order' => $index,
                    'drive_role' => self::DEFAULT_POSITIONS[$name],
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('Default board positions failed to seed for new commission', [
                'organisation' => $organisation->name,
                'error' => $e->getMessage(),
            ]);

            Notification::make()
                ->title('Commission created, but default positions failed')
                ->body("\"{$organisation->name}\" was saved, but seeding its default Voorzitter/Lid positions failed. Check the logs and add them manually if needed.")
                ->danger()
                ->send();
        }
    }

    /**
     * A different shared drive: the old drive's permissions mean nothing
     * on the new one, so every group is granted access afresh.
     */
    public function updated(Organisation $organisation): void
    {
        if (! $organisation->wasChanged('google_drive_id')) {
            return;
        }

        $organisation->boardPositions()->update(['google_drive_permission_id' => null]);

        CommissionDriveSync::queueForCommission($organisation);
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Organisation;
use App\Models\User;
use App\Services\CommissionDriveSync;
use App\Services\GoogleAccountSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Compares every commission drive's groups with who holds the positions,
 * and fixes any difference - catches changes made by hand in Google and
 * syncs that failed. Changes are normally pushed as they happen (see
 * SyncCommissionDriveAccess); this is the safety net. Sends no mail:
 * Google doesn't notify on group or drive changes made this way.
 */
class SyncCommissionDrives extends Command
{
    protected $signature = 'app:sync-commission-drives
        {--commission= : Only this commission (slug)}
        {--dry-run : Show what would change without changing anything}';

    protected $description = 'Bring commission shared drive access in line with who holds the positions';

    public function handle(CommissionDriveSync $sync, GoogleAccountSync $accounts): int
    {
        if (! CommissionDriveSync::enabled()) {
            $this->components->info('Google Workspace is not configured - nothing to do.');

            return self::SUCCESS;
        }

        $commissions = Organisation::query()
            ->whereNotNull('google_drive_id')
            ->when($this->option('commission'), fn ($query, $slug) => $query->where('slug', $slug))
            ->orderBy('name')
            ->get();

        $failed = false;

        foreach ($commissions as $commission) {
            try {
                $changes = $sync->syncCommission($commission, (bool) $this->option('dry-run'));
            } catch (Throwable $e) {
                $failed = true;
                $this->components->error("{$commission->name}: {$e->getMessage()}");
                Log::warning('Commission drive sync failed', ['commission' => $commission->slug, 'error' => $e->getMessage()]);

                continue;
            }

            foreach ($changes as $change) {
                $this->line(($this->option('dry-run') ? '[dry run] ' : '').$change);

                if (! $this->option('dry-run')) {
                    Log::info('Commission drive: '.$change);
                }
            }
        }

        if (GoogleAccountSync::enabled() && ! $this->option('commission')) {
            $failed = $this->syncAccounts($accounts) || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Accounts of people who no longer hold a commission position get
     * suspended here if the queued sync missed it. Returns whether any
     * failed.
     */
    private function syncAccounts(GoogleAccountSync $accounts): bool
    {
        $failed = false;

        $users = User::query()
            ->where(fn ($query) => $query
                ->where('google_account_managed', true)
                ->orWhereHas('boardPositionAssignments', fn ($query) => $query
                    ->whereNull('ended_at')
                    ->whereHas('boardPosition.organisation', fn ($query) => $query->where('is_commission', true))))
            ->get();

        foreach ($users as $user) {
            if ($this->option('dry-run')) {
                $needed = $accounts->needsAccount($user);

                if ($needed && blank($user->google_email)) {
                    $this->line("[dry run] account for {$user->name} would be created");
                } elseif (! $needed && $user->google_account_managed) {
                    $this->line("[dry run] {$user->google_email} would be suspended (if it isn't already)");
                }

                continue;
            }

            try {
                if ($change = $accounts->sync($user)) {
                    $this->line($change);
                    Log::info('Google account: '.$change);
                }
            } catch (Throwable $e) {
                $failed = true;
                $this->components->error("{$user->name}: {$e->getMessage()}");
                Log::warning('Google account sync failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        return $failed;
    }
}

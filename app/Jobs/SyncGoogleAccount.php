<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\CommissionDriveSync;
use App\Services\GoogleAccountSync;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Creates, reactivates or suspends someone's Workspace account, then puts
 * the right address in their drive groups.
 */
class SyncGoogleAccount implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(GoogleAccountSync $accounts): void
    {
        $user = User::find($this->userId);

        if ($user === null) {
            return;
        }

        if ($change = $accounts->sync($user)) {
            Log::info('Google account: '.$change);

            // A new or reactivated address belongs in their groups now.
            CommissionDriveSync::queueForUser($user);
        }
    }
}

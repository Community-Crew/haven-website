<?php

namespace App\Jobs;

use App\Models\BoardPosition;
use App\Services\CommissionDriveSync;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Brings one position's Google group and drive access in line with who
 * holds it. Queued so Google being slow doesn't hold up the admin; unique
 * so a burst of changes to one position becomes one sync.
 */
class SyncCommissionDriveAccess implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $positionId) {}

    public function uniqueId(): string
    {
        return (string) $this->positionId;
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(CommissionDriveSync $sync): void
    {
        $position = BoardPosition::with('organisation')->find($this->positionId);

        if ($position === null) {
            return;
        }

        foreach ($sync->syncPosition($position) as $change) {
            Log::info('Commission drive: '.$change);
        }
    }
}

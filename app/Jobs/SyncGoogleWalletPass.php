<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\GoogleWalletService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Pushes a change to someone's pass (moved out, membership ended or
 * started, new secret) to their Google Wallet pass. Queued: Google being slow must not hold up the admin.
 */
class SyncGoogleWalletPass implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public User $user) {}

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(GoogleWalletService $wallet): void
    {
        $wallet->sync($this->user);
    }
}

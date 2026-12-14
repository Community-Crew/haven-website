<?php

namespace App\Console\Commands;

use App\Enums\SubletEndReason;
use App\Models\Sublet;
use App\Services\ResidentOffboardingService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Ends every sublet whose last day has passed: the subletter is moved out
 * (one move-out notice) and the resident's access comes back. Sublets only
 * exist since this command does, so its first run has no history to mail
 * about - and an ended sublet is never touched again.
 */
class EndExpiredSublets extends Command
{
    protected $signature = 'app:end-expired-sublets';

    protected $description = 'End sublets whose end date has passed and move their subletters out';

    public function handle(ResidentOffboardingService $offboarding): int
    {
        $sublets = Sublet::query()->expired()->with('subletter')->get();

        $failed = 0;

        foreach ($sublets as $sublet) {
            try {
                $offboarding->endSublet($sublet, SubletEndReason::EXPIRED);
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $this->error("Could not end sublet #{$sublet->id}: {$e->getMessage()}");
            }
        }

        $this->info(sprintf('Ended %d sublet(s).', $sublets->count() - $failed));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\AgendaItemRegistration;
use Illuminate\Console\Command;

/**
 * Answers to sign-up questions can be health data (a diet, an allergy), so
 * they're only kept for a while after the activity. The registration itself
 * stays, for attendance numbers. Sends nothing.
 */
class PurgeActivityAnswers extends Command
{
    public const KEEP_DAYS = 30;

    protected $signature = 'app:purge-activity-answers';

    protected $description = 'Wipe answers to sign-up questions '.self::KEEP_DAYS.' days after the activity';

    public function handle(): int
    {
        $count = AgendaItemRegistration::query()
            ->whereNotNull('answers')
            ->whereHas('agendaItem', fn ($query) => $query->where('end_date', '<', now()->subDays(self::KEEP_DAYS)))
            ->update(['answers' => null]);

        $this->info("Wiped the answers of {$count} registrations.");

        return self::SUCCESS;
    }
}

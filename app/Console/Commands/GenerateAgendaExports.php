<?php

namespace App\Console\Commands;

use App\Models\AgendaExport;
use App\Models\AgendaExportRun;
use App\Services\AgendaExport\AgendaExportService;
use Illuminate\Console\Command;

/**
 * Makes each active export's next period (next week, or next month) and
 * mails it. Only ever the next period, once: a run that already exists is
 * left alone, so a first run, a rerun or a catch-up never sends a backlog.
 */
class GenerateAgendaExports extends Command
{
    protected $signature = 'app:generate-agenda-exports {period : week or month}';

    protected $description = 'Make and mail the agenda exports for the next week or month';

    public function handle(AgendaExportService $exports): int
    {
        $period = $this->argument('period');

        if (! in_array($period, [AgendaExport::WEEK, AgendaExport::MONTH], true)) {
            $this->error('The period is week or month.');

            return self::INVALID;
        }

        AgendaExport::query()
            ->where('is_active', true)
            ->where('period', $period)
            ->each(function (AgendaExport $export) use ($exports) {
                [$start] = $export->nextPeriod();

                $exists = AgendaExportRun::query()
                    ->where('agenda_export_id', $export->id)
                    ->whereDate('period_start', $start)
                    ->exists();

                if ($exists) {
                    return;
                }

                $run = $exports->generate($export, $start);
                $sent = $exports->mail($run);

                $this->info("{$export->name}: {$run->item_count} activities, mailed to {$sent}.");
            });

        return self::SUCCESS;
    }
}

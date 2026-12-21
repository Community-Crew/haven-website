<?php

namespace App\Services\AgendaExport;

use App\Mail\AgendaExportMail;
use App\Models\AgendaExport;
use App\Models\AgendaExportRun;
use App\Models\AgendaItem;
use App\Models\Announcement;
use App\Services\QrImageBuilder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Makes an export's poster (PDF), image (PNG, for the WhatsApp group) and
 * text (to paste in the WhatsApp group) for one period, and mails them.
 */
class AgendaExportService
{
    public function __construct(
        private readonly QrImageBuilder $qr,
        private readonly AgendaExportImage $image,
    ) {}

    /**
     * (Re)makes the run for the period starting at $start; any earlier
     * files for that period are replaced.
     */
    public function generate(AgendaExport $export, Carbon $start): AgendaExportRun
    {
        [$start, $end] = $export->periodStarting($start);
        $items = $export->items($start, $end)->get();

        return $this->inLocale($export, function () use ($export, $start, $end, $items) {
            $run = AgendaExportRun::firstOrNew(['agenda_export_id' => $export->id, 'period_start' => $start->toDateString()]);
            $run->exists && $run->deleteFiles();
            $run->setRelation('export', $export);

            $title = $this->periodLabel($export, $start, $end);
            $announcements = $this->announcements($export, $start, $end);
            // A week's title already says which week: "Maandag" is enough.
            $days = $this->days($items, $start, $end, weekdayOnly: $export->period === AgendaExport::WEEK);
            $stem = 'agenda-'.$export->period.'-'.$start->format('Y-m-d');
            $directory = "agenda-exports/{$export->id}";

            // dompdf caches a registered font's metrics here and won't make the folder.
            File::ensureDirectoryExists(storage_path('fonts'));
            $pdf = Pdf::loadView('pdf.agenda-export', [
                'title' => $title,
                'days' => $days,
                'announcements' => $announcements,
                'qr' => $this->qr->dataUri($this->agendaUrl(), 300),
                'url' => $this->agendaUrl(),
            ])->setPaper('a4')->setOption('isFontSubsettingEnabled', true)->output();

            $disk = Storage::disk(AgendaExportRun::DISK);
            $disk->put("{$directory}/{$stem}.pdf", $pdf);
            $disk->put("{$directory}/{$stem}.png", $this->image->render($title, $days, $announcements));

            $run->fill([
                'period_end' => $end->toDateString(),
                'item_count' => $items->count(),
                'pdf_path' => "{$directory}/{$stem}.pdf",
                'image_path' => "{$directory}/{$stem}.png",
                'text' => $this->text($title, $days, $announcements),
            ])->save();

            return $run;
        });
    }

    /**
     * Mails the run to the export's recipients, once. Returns how many
     * addresses it went to.
     */
    public function mail(AgendaExportRun $run, bool $again = false): int
    {
        $recipients = collect($run->export->recipients ?? [])->filter()->unique()->values();

        if ($recipients->isEmpty() || ($run->mailed_at && ! $again)) {
            return 0;
        }

        $this->inLocale($run->export, fn () => $recipients->each(
            fn (string $address) => Mail::to($address)->send(new AgendaExportMail($run, $this->periodLabel($run->export, $run->period_start, $run->period_end)))
        ));

        $run->forceFill(['mailed_at' => now()])->save();

        return $recipients->count();
    }

    /**
     * "Week 53 · 28 december - 3 januari" or "januari 2027".
     */
    public function periodLabel(AgendaExport $export, Carbon $start, Carbon $end): string
    {
        return $this->inLocale($export, fn () => $export->period === AgendaExport::MONTH
            ? $start->translatedFormat('F Y')
            : __('agenda_export.week', ['number' => $start->isoWeek()]).' · '.$start->translatedFormat('j F').' – '.$end->translatedFormat('j F'));
    }

    /**
     * The items per day, every day an item is on (an item running past
     * midnight shows on its start day only). $weekdayOnly labels the days
     * "Maandag" rather than "Maandag 28 december".
     *
     * @param  Collection<int, AgendaItem>  $items
     * @return list<array{label: string, items: list<array{time: string, title: string, where: ?string}>}>
     */
    public function days(Collection $items, Carbon $start, Carbon $end, bool $weekdayOnly = false): array
    {
        return $items
            ->groupBy(fn (AgendaItem $item) => Carbon::parse($item->start_date)->max($start)->toDateString())
            ->map(fn (Collection $day, string $date) => [
                'label' => ucfirst(Carbon::parse($date)->translatedFormat($weekdayOnly ? 'l' : 'l j F')),
                'items' => $day->map(fn (AgendaItem $item) => [
                    'time' => Carbon::parse($item->start_date)->format('H:i').'–'.Carbon::parse($item->end_date)->format('H:i'),
                    'title' => trim($item->title),
                    'where' => $item->organisation?->name ?? $item->agenda?->name,
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * The board's announcements running in the period, in the export's
     * language, unless the export leaves them out.
     *
     * @return list<array{title: string, body: ?string}>
     */
    public function announcements(AgendaExport $export, Carbon $start, Carbon $end): array
    {
        if (! $export->include_announcements) {
            return [];
        }

        return Announcement::query()
            ->where('in_exports', true)
            ->overlapping($start, $end)
            ->get()
            ->map(fn (Announcement $announcement) => $announcement->textFor($export->locale ?: 'nl'))
            ->values()
            ->all();
    }

    /**
     * WhatsApp formatting: *bold*, one line per activity, announcements
     * first.
     *
     * @param  list<array{label: string, items: list<array{time: string, title: string, where: ?string}>}>  $days
     * @param  list<array{title: string, body: ?string}>  $announcements
     */
    public function text(string $title, array $days, array $announcements = []): string
    {
        $lines = ['*'.__('agenda_export.title').' · '.$title.'*', ''];

        foreach ($announcements as $announcement) {
            $lines[] = '📣 *'.$announcement['title'].'*';
            if (filled($announcement['body'])) {
                $lines[] = $announcement['body'];
            }
            $lines[] = '';
        }

        if ($days === []) {
            $lines[] = __('agenda_export.nothing');
        }

        foreach ($days as $day) {
            $lines[] = '*'.$day['label'].'*';
            foreach ($day['items'] as $item) {
                $lines[] = '• '.$item['time'].' '.$item['title'].($item['where'] ? ' ('.$item['where'].')' : '');
            }
            $lines[] = '';
        }

        $lines[] = __('agenda_export.link').': '.$this->agendaUrl();

        return implode("\n", $lines);
    }

    public function agendaUrl(): string
    {
        return rtrim((string) config('services.frontend_url'), '/').'/dashboard/agenda';
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inLocale(AgendaExport $export, callable $callback): mixed
    {
        $previous = App::getLocale();
        $previousCarbon = Carbon::getLocale();
        App::setLocale($export->locale ?: 'nl');
        Carbon::setLocale($export->locale ?: 'nl');

        try {
            return $callback();
        } finally {
            App::setLocale($previous);
            Carbon::setLocale($previousCarbon);
        }
    }
}
